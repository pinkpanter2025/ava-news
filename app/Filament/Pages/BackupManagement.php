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
use App\Services\Backup\SftpDestination;
use App\Services\Backup\SftpSecrets;
use App\Services\Backup\SiteBackupBuilder;
use App\Services\System\StorageReport;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
        $this->form->fill($this->formState());
    }

    /** @return array<string, mixed> */
    private function formState(): array
    {
        // رمز و کلید SFTP هرگز در فرم پر نمی‌شود؛ فقط «تنظیم شده» نمایش داده می‌شود
        $all = app(BackupSchedule::class)->all();

        // «روز فول» در حالت تغییرات یک مقدار جداست (با CheckboxList روزهای هفته هم‌مسیر نباشد تا هنگام پنهان بودن آن حذف نشود)
        return $all + ['full_day' => $all['full']['weekdays'][0], 'sftp_secrets' => ['password' => null, 'private_key' => null, 'passphrase' => null]];
    }

    public function showTab(string $tab): void
    {
        $this->tab = $tab === 'schedule' ? 'schedule' : 'backups';
    }

    public function form(Schema $schema): Schema
    {
        $sections = [
            Section::make('حالت پشتیبان‌گیری')->schema([
                Select::make('mode')
                    ->label('حالت فعال')
                    ->options([BackupSchedule::MODE_SIMPLE => 'ساده: کامل و فقط دیتابیس، هر کدام با برنامه‌ی خودش', BackupSchedule::MODE_WEEKLY_DIFF => 'فول هفتگی + تغییرات روزانه'])
                    ->helperText('در حالت دوم، فول فقط هفته‌ای یک بار گرفته می‌شود و بقیه‌ی روزها فقط فایل‌ها و رسانه‌های تازه یا تغییرکرده (نسبت به آخرین فول) به‌همراه دیتابیس کامل فشرده ذخیره می‌شود؛ حجم و زمان بسیار کمتر است.')
                    ->required()
                    ->native(false)
                    ->live(),
            ]),
        ];

        $types = [
            SiteBackupBuilder::TYPE_FULL => 'پشتیبان کامل (دیتابیس + همه‌ی فایل‌ها)',
            SiteBackupBuilder::TYPE_DB => 'پشتیبان فقط دیتابیس',
            SiteBackupBuilder::TYPE_DIFF => 'تغییرات روزانه (دیتابیس کامل + فایل‌های تازه یا تغییرکرده)',
        ];

        foreach ($types as $key => $title) {
            $isDiff = $key === SiteBackupBuilder::TYPE_DIFF;
            $weeklyDiff = fn (Get $get): bool => $get('mode') === BackupSchedule::MODE_WEEKLY_DIFF;

            $sections[] = Section::make($title)->columns(2)
                ->visible($isDiff ? $weeklyDiff : true)
                ->schema([
                    Toggle::make("{$key}.enabled")->label('روشن')->columnSpanFull(),
                    // تغییرات: هر روز غیر از روز فول؛ تکرار و روزش جدا انتخاب نمی‌شود
                    ...($isDiff ? [] : [
                        Select::make("{$key}.frequency")->label('تکرار')->options([BackupSchedule::DAILY => 'روزانه', BackupSchedule::WEEKLY => 'هفتگی', BackupSchedule::MONTHLY => 'ماهانه'])->required()->native(false)->live()
                            ->visible(fn (Get $get): bool => $key !== SiteBackupBuilder::TYPE_FULL || $get('mode') !== BackupSchedule::MODE_WEEKLY_DIFF),
                    ]),
                    TextInput::make("{$key}.time")->label('ساعت اجرا (به‌وقت سرور)')->type('time')->required(),
                    // فول هفتگی در حالت تغییرات: یک روز مشخص
                    ...($key === SiteBackupBuilder::TYPE_FULL ? [
                        Select::make('full_day')->label('روز هفته‌ی فول')->options(BackupSchedule::WEEKDAYS)->native(false)->required()->visible($weeklyDiff),
                    ] : []),
                    CheckboxList::make("{$key}.weekdays")->label('روزهای هفته')->options(BackupSchedule::WEEKDAYS)->columns(4)->columnSpanFull()
                        ->visible(fn (Get $get): bool => ! $isDiff && $get("{$key}.frequency") === BackupSchedule::WEEKLY && ($key !== SiteBackupBuilder::TYPE_FULL || $get('mode') !== BackupSchedule::MODE_WEEKLY_DIFF)),
                    Select::make("{$key}.day_of_month")->label('روز ماه')->options(array_combine(range(1, 31), array_map('strval', range(1, 31))))->native(false)
                        ->helperText('در ماهی که این روز را ندارد، آخرین روز همان ماه اجرا می‌شود.')
                        ->visible(fn (Get $get): bool => ! $isDiff && $get("{$key}.frequency") === BackupSchedule::MONTHLY && ($key !== SiteBackupBuilder::TYPE_FULL || $get('mode') !== BackupSchedule::MODE_WEEKLY_DIFF)),
                    ...($isDiff ? [] : $this->keepFields($key)),
                    // «کپی به این مقصد» برای همین نوع پشتیبان؛ فقط روی مقصدِ روشن اثر دارد
                    Toggle::make("{$key}.offsite.s3")->label('کپی به S3'),
                    Toggle::make("{$key}.offsite.ftp")->label('کپی به FTP'),
                    Toggle::make("{$key}.offsite.sftp")->label('کپی به SFTP'),
                ]);
        }

        $sections[] = Section::make('مقصدهای بیرونی (خارج از این سرور)')
            ->description('هر مقصد جدا روشن/خاموش می‌شود و نگهداری جدا دارد. این‌که کدام نوع پشتیبان به کدام مقصد برود را تیک «کپی به …» در هر نوع تعیین می‌کند.')
            ->schema([
                Text::make(fn (): string => collect(BackupSchedule::DESTINATIONS)->map(fn (string $label, string $name): string => $label.': '.(OffsiteCopier::driversInstalled()[$name] ? 'پکیج نصب است' : 'پکیج نصب نیست'))->implode(' — '))->columnSpanFull(),
                $this->destinationSection('s3', 'S3 (اتصال از AWS_* در env سرور)'),
                $this->destinationSection('ftp', 'FTP (اتصال از FTP_* در env سرور)'),
                $this->destinationSection('sftp', 'SFTP (سرور دیگر با SSH)', sftp: true),
            ]);

        return $schema->components($sections)->statePath('data');
    }

    /** @return Section بخش یک مقصد بیرونی */
    private function destinationSection(string $key, string $title, bool $sftp = false): Section
    {
        $statePath = "destinations.{$key}";
        $secrets = app(SftpSecrets::class);

        return Section::make($title)->columns(2)->collapsible()->schema([
            Toggle::make("{$statePath}.enabled")->label('روشن')->columnSpanFull(),
            ...($sftp ? [
                TextInput::make("{$statePath}.host")->label('میزبان (نام یا IP)')->maxLength(253)->extraInputAttributes(['dir' => 'ltr']),
                TextInput::make("{$statePath}.port")->label('پورت')->numeric()->integer()->minValue(1)->maxValue(65535)->default(22),
                TextInput::make("{$statePath}.username")->label('نام کاربری')->maxLength(64)->extraInputAttributes(['dir' => 'ltr', 'autocomplete' => 'off']),
                Select::make("{$statePath}.auth_type")->label('ورود با')->options(['password' => 'رمز', 'key' => 'کلید خصوصی'])->native(false)->live(),
                TextInput::make('sftp_secrets.password')->label('رمز')->password()->revealable()->maxLength(400)->dehydrated()
                    ->placeholder(fn (): string => $secrets->get('password') !== null ? 'تنظیم شده؛ برای تغییر مقدار تازه بنویسید' : '')
                    ->extraInputAttributes(['autocomplete' => 'new-password', 'dir' => 'ltr'])
                    ->visible(fn (Get $get): bool => $get("{$statePath}.auth_type") !== 'key'),
                Textarea::make('sftp_secrets.private_key')->label('کلید خصوصی (OpenSSH یا PEM)')->rows(4)->maxLength(10000)->dehydrated()
                    ->placeholder(fn (): string => $secrets->get('private_key') !== null ? 'تنظیم شده؛ برای تغییر کلید تازه را بچسبانید' : '')
                    ->extraInputAttributes(['autocomplete' => 'off', 'dir' => 'ltr'])
                    ->visible(fn (Get $get): bool => $get("{$statePath}.auth_type") === 'key'),
                TextInput::make('sftp_secrets.passphrase')->label('رمز کلید خصوصی (اگر دارد)')->password()->revealable()->maxLength(400)->dehydrated()
                    ->placeholder(fn (): string => $secrets->get('passphrase') !== null ? 'تنظیم شده' : '')
                    ->extraInputAttributes(['autocomplete' => 'new-password', 'dir' => 'ltr'])
                    ->visible(fn (Get $get): bool => $get("{$statePath}.auth_type") === 'key'),
                Text::make(fn (): string => 'اثرانگشت کلید سرور: '.(app(BackupSchedule::class)->destination('sftp')['host_fingerprint'] ?: 'هنوز ذخیره نشده (با «تست اتصال» بار اول ذخیره می‌شود)'))->columnSpanFull(),
            ] : []),
            TextInput::make("{$statePath}.path")->label($sftp ? 'مسیر روی سرور' : 'پوشه در مقصد')->maxLength(200)->extraInputAttributes(['dir' => 'ltr'])->helperText('فقط حرف انگلیسی، عدد و - _ . /'),
            ...$this->keepFields($statePath, 'نگهداری روی این مقصد'),
        ]);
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

        // رمز و کلید SFTP جدا و رمزنگاری‌شده ذخیره می‌شود؛ مقدار خالی یعنی بدون تغییر
        $secrets = app(SftpSecrets::class);
        foreach (SftpSecrets::FIELDS as $field) {
            $secrets->set($field, is_string($state['sftp_secrets'][$field] ?? null) ? $state['sftp_secrets'][$field] : null);
        }
        unset($state['sftp_secrets']);

        if (($state['mode'] ?? null) === BackupSchedule::MODE_WEEKLY_DIFF && isset($state['full_day'])) {
            $state['full']['weekdays'] = [(int) $state['full_day']];
        }
        unset($state['full_day']);

        $saved = app(BackupSchedule::class)->save($state);
        $this->form->fill($this->formState());

        // مقدار تنظیم‌ها (مسیر، میزبان، رمز) در لاگ نمی‌آید؛ فقط خلاصه‌ی روشن/خاموش
        activity('backups')->causedBy(Filament::auth()->user())->event('schedule_updated')
            ->withProperties(['mode' => $saved['mode'], 'full' => $saved['full']['enabled'], 'db' => $saved['db']['enabled'], 'diff' => $saved['diff']['enabled'], 'destinations' => array_map(fn (array $d): bool => $d['enabled'], $saved['destinations'])])
            ->log('تغییر زمان‌بندی پشتیبان‌گیری');

        Notification::make()->success()->title('زمان‌بندی ذخیره شد')->send();
    }

    /** «تست اتصال» یک مقصد (S3، FTP یا SFTP): فایل کوچک می‌نویسد و پاک می‌کند */
    public function testDestination(string $destination): void
    {
        abort_unless(self::canAccess() && array_key_exists($destination, BackupSchedule::DESTINATIONS), 403);

        if ($destination === 'sftp') {
            $result = app(SftpDestination::class)->test();

            if ($result['ok']) {
                Notification::make()->success()->title('اتصال SFTP برقرار است')
                    ->body($result['learned'] ? 'اثرانگشت کلید سرور ذخیره شد: '.$result['fingerprint'].' — اگر با اثرانگشت سرورتان نمی‌خواند، «پذیرفتن اثرانگشت جدید» و تنظیمات را اصلاح کنید.' : 'اثرانگشت کلید سرور با مقدار ذخیره‌شده یکی است.')->send();
            } else {
                Notification::make()->danger()->title('اتصال SFTP ناموفق بود')->body((string) $result['error'])->send();
            }

            $this->form->fill($this->formState());

            return;
        }

        $result = app(OffsiteCopier::class)->test($destination);
        $result['ok']
            ? Notification::make()->success()->title('اتصال '.BackupSchedule::DESTINATIONS[$destination].' برقرار است')->send()
            : Notification::make()->danger()->title('اتصال '.BackupSchedule::DESTINATIONS[$destination].' ناموفق بود')->body((string) $result['error'])->send();
    }

    /** مدیر کل اثرانگشت جدید سرور SFTP را (بعد از اطمینان از تغییر سرور) می‌پذیرد */
    public function acceptSftpFingerprint(): void
    {
        abort_unless(self::canAccess(), 403);

        app(SftpDestination::class)->acceptNewFingerprint();
        activity('backups')->causedBy(Filament::auth()->user())->event('sftp_fingerprint_reset')->log('پذیرفتن اثرانگشت جدید سرور SFTP');
        Notification::make()->warning()->title('اثرانگشت قبلی پاک شد')->body('«تست اتصال SFTP» را بزنید تا اثرانگشت تازه ذخیره شود.')->send();
        $this->form->fill($this->formState());
    }

    /** حذف رمز و کلید ذخیره‌شده‌ی SFTP */
    public function clearSftpSecrets(): void
    {
        abort_unless(self::canAccess(), 403);

        foreach (SftpSecrets::FIELDS as $field) {
            app(SftpSecrets::class)->forget($field);
        }
        activity('backups')->causedBy(Filament::auth()->user())->event('sftp_secrets_cleared')->log('حذف رمز و کلید SFTP');
        Notification::make()->success()->title('رمز و کلید SFTP حذف شد')->send();
    }

    /** حالت فعال پشتیبان‌گیری (simple یا weekly_diff) */
    public function scheduleMode(): string
    {
        return app(BackupSchedule::class)->mode();
    }

    /** هشدار تغییر اثرانگشت SFTP (برای صفحه) */
    public function sftpAlert(): ?string
    {
        return app(SftpDestination::class)->alert();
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
        $types = [SiteBackupBuilder::TYPE_FULL => 'کامل', SiteBackupBuilder::TYPE_DB => 'فقط دیتابیس'];
        $schedule->mode() === BackupSchedule::MODE_WEEKLY_DIFF && $types[SiteBackupBuilder::TYPE_DIFF] = 'تغییرات روزانه';

        foreach ($types as $type => $label) {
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

    /**
     * جدول شفاف مقصد: هر نوع پشتیبان کجا ذخیره می‌شود (محلی یا محلی + کدام مقصد بیرونی) و چند نسخه نگه داشته می‌شود.
     *
     * @return list<array{label: string, active: bool, where: string, keep: string}>
     */
    public function destinationTable(): array
    {
        $schedule = app(BackupSchedule::class);
        $weeklyDiff = $schedule->mode() === BackupSchedule::MODE_WEEKLY_DIFF;
        $rows = [];
        $labels = [SiteBackupBuilder::TYPE_DB => 'دیتابیس (فقط دیتابیس)', SiteBackupBuilder::TYPE_FULL => $weeklyDiff ? 'فول هفتگی (دیتابیس + رسانه و فایل‌ها)' : 'کامل (دیتابیس + رسانه و فایل‌ها)'];
        $weeklyDiff && $labels[SiteBackupBuilder::TYPE_DIFF] = 'تغییرات روزانه (دیتابیس کامل + رسانه و فایل‌های تغییرکرده)';

        foreach ($labels as $type => $label) {
            $job = $schedule->job($type);
            $targets = array_map(fn (string $name): string => BackupSchedule::DESTINATIONS[$name], $schedule->targetsFor($type));
            $keepLocal = match (true) {
                $type === SiteBackupBuilder::TYPE_DIFF => 'همراه زنجیره‌ی فولِ پایه (با پاک شدن فول، تغییراتش هم پاک می‌شود)',
                $job['keep_mode'] === BackupSchedule::KEEP_DAYS => PersianFormat::number((int) $job['keep_days']).' روز',
                default => PersianFormat::number((int) $job['keep_count']).' نسخه',
            };
            $keepRemote = [];
            foreach ($schedule->targetsFor($type) as $name) {
                $destination = $schedule->destination($name);
                $keepRemote[] = BackupSchedule::DESTINATIONS[$name].': '.($destination['keep_mode'] === BackupSchedule::KEEP_DAYS ? PersianFormat::number((int) $destination['keep_days']).' روز' : PersianFormat::number((int) $destination['keep_count']).' نسخه');
            }

            $rows[] = [
                'label' => $label,
                'active' => (bool) $job['enabled'],
                'where' => $targets === [] ? 'فقط محلی (روی همین سرور)' : 'محلی + '.implode('، ', $targets),
                'keep' => 'محلی: '.$keepLocal.($keepRemote === [] ? '' : ' — '.implode('، ', $keepRemote)),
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
    private const TYPE_LABELS = ['full' => 'کامل', 'db' => 'فقط دیتابیس', 'diff' => 'تغییرات روزانه', 'safety' => 'ایمنی (پیش از بازگردانی)', 'legacy' => 'قدیمی (فقط دیتابیس)'];

    /** برچسب فارسی سلامت */
    private const HEALTH_LABELS = ['healthy' => 'سالم', 'damaged' => 'خراب', 'unchecked' => 'بررسی‌نشده'];

    /** @return list<array{name: string, size: string, date: string, type: string, type_label: string, legacy: bool, health: string, health_label: string, problems: list<string>, parts: list<string>,offsite: list<array{label: string, ok: bool, text: string}>, base: ?string, news: ?int, media: ?int, files: ?int}> */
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
            'offsite' => $this->offsiteRows($backup['offsite']),
            'base' => $backup['base'],
            'news' => $backup['counts']['news'] ?? null,
            'media' => $backup['counts']['media'] ?? null,
            'files' => $backup['counts']['files'] ?? null,
        ], app(BackupCatalog::class)->all());
    }

    /**
     * وضعیت کپی بیرونی هر پشتیبان برای نمایش: مقصد، موفق یا ناموفق و دلیل.
     *
     * @param  array<string, array{ok: bool, at: string, error: string|null}>  $offsite
     * @return list<array{label: string, ok: bool, text: string}>
     */
    private function offsiteRows(array $offsite): array
    {
        $rows = [];

        foreach ($offsite as $destination => $result) {
            $rows[] = [
                'label' => BackupSchedule::DESTINATIONS[$destination] ?? $destination,
                'ok' => $result['ok'],
                'text' => $result['ok'] ? 'ارسال شد' : 'ناموفق'.($result['error'] !== null ? ': '.$result['error'] : ''),
            ];
        }

        return $rows;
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

        $type = in_array($type, [SiteBackupBuilder::TYPE_DB, SiteBackupBuilder::TYPE_DIFF], true) ? $type : SiteBackupBuilder::TYPE_FULL;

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
