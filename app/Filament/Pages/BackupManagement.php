<?php

namespace App\Filament\Pages;

use App\Jobs\RestoreDatabaseJob;
use App\Jobs\RunBackupJob;
use App\Jobs\VerifyBackupJob;
use App\Models\User;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupSchedule;
use App\Services\Backup\OffsiteCopier;
use App\Services\Backup\RestoreService;
use App\Services\Backup\SiteBackupBuilder;
use App\Services\System\StorageReport;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * پشتیبان‌گیری و بازگردانی (فقط مدیر کل).
 * کامل هفتگی (دیتابیس + همه‌ی فایل‌ها)، فقط دیتابیس روزانه؛ «پشتیبان‌گیری همین حالا»، بررسی سلامت و «بازگردانی» همگی در صف اجرا می‌شوند (به worker صف نیاز است).
 * بازگردانی (پشتیبان جدید: دیتابیس + فایل‌ها؛ قدیمی: فقط دیتابیس) با تایپ کلمه‌ی «بازگردانی» تأیید می‌شود.
 * تب «زمان‌بندی»: روشن/خاموش، تکرار، ساعت و نگهداری هر نوع و کپی بیرونی؛ ذخیره با BackupSchedule (جدول settings).
 *
 * @property-read Schema $form
 */
class BackupManagement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = 'سیستم';

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'پشتیبان‌گیری';

    protected static ?string $title = 'پشتیبان‌گیری و بازگردانی';

    protected static ?string $slug = 'backups';

    protected string $view = 'filament.admin.pages.backup-management';

    /** نام پشتیبانی که کاربر برای بازگردانی انتخاب کرده (هنوز اجرا نشده) */
    public string $restoreTarget = '';

    /** کلمه‌ی تأییدی که کاربر تایپ می‌کند */
    public string $confirmWord = '';

    /** تب فعال: backups یا schedule */
    public string $tab = 'backups';

    /** @var array<string, mixed>|null وضعیت فرم زمان‌بندی */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(app(BackupSchedule::class)->all());
    }

    public function showTab(string $tab): void
    {
        $this->tab = $tab === 'schedule' ? 'schedule' : 'backups';
    }

    public function form(Schema $schema): Schema
    {
        $types = [SiteBackupBuilder::TYPE_FULL => 'پشتیبان کامل (دیتابیس + همه‌ی فایل‌ها)', SiteBackupBuilder::TYPE_DB => 'پشتیبان فقط دیتابیس'];
        $sections = [];

        foreach ($types as $key => $title) {
            $sections[] = Section::make($title)->columns(2)->schema([
                Toggle::make("{$key}.enabled")->label('روشن')->columnSpanFull(),
                Select::make("{$key}.frequency")->label('تکرار')->options([BackupSchedule::DAILY => 'روزانه', BackupSchedule::WEEKLY => 'هفتگی', BackupSchedule::MONTHLY => 'ماهانه'])->required()->native(false)->live(),
                TextInput::make("{$key}.time")->label('ساعت اجرا (به‌وقت سرور)')->type('time')->required(),
                CheckboxList::make("{$key}.weekdays")->label('روزهای هفته')->options(BackupSchedule::WEEKDAYS)->columns(4)->columnSpanFull()
                    ->visible(fn (Get $get): bool => $get("{$key}.frequency") === BackupSchedule::WEEKLY),
                Select::make("{$key}.day_of_month")->label('روز ماه')->options(array_combine(range(1, 31), array_map('strval', range(1, 31))))->native(false)
                    ->helperText('در ماهی که این روز را ندارد، آخرین روز همان ماه اجرا می‌شود.')
                    ->visible(fn (Get $get): bool => $get("{$key}.frequency") === BackupSchedule::MONTHLY),
                ...$this->keepFields($key),
            ]);
        }

        $sections[] = Section::make('کپی بیرونی (خارج از این سرور)')->columns(2)->schema([
            Text::make(fn (): string => collect(BackupSchedule::OFFSITE_DISKS)->map(fn (string $label, string $disk): string => $label.': '.(OffsiteCopier::driversInstalled()[$disk] ? 'پکیج نصب است' : 'پکیج نصب نیست (مدیر فنی باید نصب کند)'))->implode(' — '))->columnSpanFull(),
            Toggle::make('offsite.enabled')->label('کپی بیرونی روشن')->columnSpanFull(),
            Select::make('offsite.disk')->label('نوع مقصد')->options(BackupSchedule::OFFSITE_DISKS)->required()->native(false),
            TextInput::make('offsite.path')->label('پوشه در مقصد')->maxLength(100)->regex('/^[A-Za-z0-9_\-\/]+$/')->helperText('فقط حرف انگلیسی، عدد، - _ و /'),
            ...$this->keepFields('offsite', 'نگهداری روی مقصد'),
        ]);

        return $schema->components($sections)->statePath('data');
    }

    /** @return list<mixed> فیلدهای نگهداری (به تعداد یا به روز) */
    private function keepFields(string $key, string $label = 'مدت نگهداری'): array
    {
        return [
            Select::make("{$key}.keep_mode")->label($label)->options([BackupSchedule::KEEP_COUNT => 'بر اساس تعداد پشتیبان', BackupSchedule::KEEP_DAYS => 'بر اساس تعداد روز'])->required()->native(false)->live(),
            TextInput::make("{$key}.keep_count")->label('چند پشتیبان بماند')->numeric()->minValue(1)->maxValue(365)->required()
                ->visible(fn (Get $get): bool => $get("{$key}.keep_mode") !== BackupSchedule::KEEP_DAYS),
            TextInput::make("{$key}.keep_days")->label('چند روز بماند')->numeric()->minValue(1)->maxValue(3650)->required()
                ->visible(fn (Get $get): bool => $get("{$key}.keep_mode") === BackupSchedule::KEEP_DAYS)
                ->helperText('جدیدترین پشتیبان هر نوع همیشه می‌ماند.'),
        ];
    }

    public function saveSchedule(): void
    {
        abort_unless(self::canAccess(), 403);

        /** @var array<string, mixed> $state */
        $state = $this->form->getState();
        $saved = app(BackupSchedule::class)->save($state);
        $this->form->fill($saved);

        // مقدار تنظیم‌ها (مثل مسیر مقصد) در لاگ نمی‌آید؛ فقط خلاصه‌ی روشن/خاموش
        activity('backups')->causedBy(Filament::auth()->user())->event('schedule_updated')
            ->withProperties(['full' => $saved['full']['enabled'], 'db' => $saved['db']['enabled'], 'offsite' => $saved['offsite']['enabled']])->log('تغییر زمان‌بندی پشتیبان‌گیری');

        Notification::make()->success()->title('زمان‌بندی ذخیره شد')->send();
    }

    /**
     * «بکاپ بعدی کی اجرا می‌شود» و «آخرین بکاپ موفق» هر نوع.
     *
     * @return list<array{label: string, enabled: bool, next: string, last: string, overdue: bool}>
     */
    public function scheduleStatus(): array
    {
        $schedule = app(BackupSchedule::class);
        $rows = [];

        foreach ([SiteBackupBuilder::TYPE_FULL => 'کامل', SiteBackupBuilder::TYPE_DB => 'فقط دیتابیس'] as $type => $label) {
            $next = $schedule->nextRun($type);
            $last = $schedule->lastSuccess($type);
            $rows[] = [
                'label' => $label,
                'enabled' => $schedule->job($type)['enabled'],
                'next' => $next === null ? 'خاموش است' : PersianFormat::dateTime($next),
                'last' => $last === null ? 'هنوز ثبت نشده' : PersianFormat::dateTime($last).' ('.PersianFormat::ago($last).')',
                'overdue' => $schedule->isOverdue($type),
            ];
        }

        return $rows;
    }

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasRole('super_admin') && $user->can('system.manage');
    }

    /** برچسب فارسی نوع پشتیبان */
    private const TYPE_LABELS = ['full' => 'کامل', 'db' => 'فقط دیتابیس', 'safety' => 'ایمنی (پیش از بازگردانی)', 'legacy' => 'قدیمی (فقط دیتابیس)'];

    /** برچسب فارسی سلامت */
    private const HEALTH_LABELS = ['healthy' => 'سالم', 'damaged' => 'خراب', 'unchecked' => 'بررسی‌نشده'];

    /** @return list<array{name: string, size: string, date: string, type: string, type_label: string, legacy: bool, health: string, health_label: string, problems: list<string>, parts: list<string>, news: ?int, media: ?int, files: ?int}> */
    public function backups(): array
    {
        return array_map(fn (array $backup): array => [
            'name' => $backup['name'],
            'size' => StorageReport::humanSize($backup['size']),
            'date' => PersianFormat::dateTime($backup['created_at']),
            'type' => $backup['type'],
            'type_label' => self::TYPE_LABELS[$backup['type']] ?? $backup['type'],
            'legacy' => $backup['legacy'],
            'health' => $backup['health'],
            'health_label' => self::HEALTH_LABELS[$backup['health']] ?? $backup['health'],
            'problems' => array_slice($backup['problems'], 0, 3),
            'parts' => $backup['parts'],
            'news' => $backup['counts']['news'] ?? null,
            'media' => $backup['counts']['media'] ?? null,
            'files' => $backup['counts']['files'] ?? null,
        ], app(BackupCatalog::class)->all());
    }

    /**
     * گزارش آخرین بازگردانی (۳۰ روز در کش می‌ماند)
     *
     * @return array<string, mixed>|null
     */
    public function lastRestore(): ?array
    {
        $report = Cache::get('ava:backup:last-restore');

        return is_array($report) ? $report : null;
    }

    /** @param string $type full (پیش‌فرض) یا db */
    public function backupNow(string $type = SiteBackupBuilder::TYPE_FULL): void
    {
        abort_unless(self::canAccess(), 403);

        $type = $type === SiteBackupBuilder::TYPE_DB ? SiteBackupBuilder::TYPE_DB : SiteBackupBuilder::TYPE_FULL;

        RunBackupJob::dispatch($this->currentUserId(), $type);

        activity('backups')->causedBy(Filament::auth()->user())->event('backup_requested')->withProperties(['type' => $type])->log('درخواست پشتیبان‌گیری دستی');

        Notification::make()->success()->title('پشتیبان‌گیری در صف قرار گرفت')->body('چند دقیقه‌ی دیگر در فهرست دیده می‌شود.')->send();
    }

    /** بررسی دوباره‌ی سلامت (هش همه‌ی فایل‌ها) در صف */
    public function verify(string $name): void
    {
        abort_unless(self::canAccess(), 403);

        if (! app(BackupCatalog::class)->exists($name)) {
            Notification::make()->danger()->title('این پشتیبان پیدا نشد')->send();

            return;
        }

        VerifyBackupJob::dispatch($name);

        Notification::make()->success()->title('بررسی سلامت در صف قرار گرفت')->send();
    }

    /** @param string $part نام یک تکه از پشتیبان چندتکه‌ای؛ خالی = تکه‌ی اول */
    public function download(string $name, string $part = ''): ?StreamedResponse
    {
        abort_unless(self::canAccess(), 403);

        $catalog = app(BackupCatalog::class);
        $set = $catalog->find($name);

        // تکه فقط از فهرست واقعی همان پشتیبان پذیرفته می‌شود (مسیرنمای مرورگر اثری ندارد)
        if ($set === null || ($part !== '' && ! in_array($part, $set['parts'], true))) {
            Notification::make()->danger()->title('این پشتیبان پیدا نشد')->send();

            return null;
        }

        $file = $part !== '' ? $part : basename($catalog->diskPath($name));

        activity('backups')->causedBy(Filament::auth()->user())->event('backup_downloaded')->withProperties(['backup' => $name, 'part' => $file])->log('دانلود پشتیبان');

        return Storage::disk(BackupCatalog::DISK)->download(BackupCatalog::DIRECTORY.'/'.$file, $file);
    }

    public function startRestore(string $name): void
    {
        abort_unless(self::canAccess(), 403);

        if (! app(BackupCatalog::class)->exists($name)) {
            Notification::make()->danger()->title('این پشتیبان پیدا نشد')->send();

            return;
        }

        $this->restoreTarget = $name;
        $this->confirmWord = '';
    }

    public function cancelRestore(): void
    {
        $this->restoreTarget = '';
        $this->confirmWord = '';
    }

    public function confirmRestore(): void
    {
        abort_unless(self::canAccess(), 403);

        if (! RestoreService::isConfirmed($this->confirmWord)) {
            Notification::make()->danger()->title('کلمه‌ی تأیید درست نیست')->body('باید دقیقاً «'.RestoreService::CONFIRM_WORD.'» را تایپ کنید.')->send();

            return;
        }

        // نام دوباره با فهرست واقعی سنجیده می‌شود؛ مقدار Livewire از مرورگر قابل دستکاری است
        if (! app(BackupCatalog::class)->exists($this->restoreTarget)) {
            $this->cancelRestore();
            Notification::make()->danger()->title('این پشتیبان پیدا نشد')->send();

            return;
        }

        $name = $this->restoreTarget;

        activity('backups')->causedBy(Filament::auth()->user())->event('restore_requested')->withProperties(['backup' => $name])->log('درخواست بازگردانی دیتابیس');

        RestoreDatabaseJob::dispatch($name, $this->currentUserId());

        $this->cancelRestore();

        Notification::make()->warning()->title('بازگردانی در صف قرار گرفت')
            ->body('اول یک پشتیبان ایمنی ساخته می‌شود. بعد از پایان، ممکن است لازم باشد دوباره وارد پنل شوید.')->send();
    }

    private function currentUserId(): ?int
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user->id : null;
    }
}
