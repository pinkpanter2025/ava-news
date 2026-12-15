<?php

namespace App\Filament\Pages;

use App\Jobs\RestoreDatabaseJob;
use App\Jobs\RunBackupJob;
use App\Jobs\VerifyBackupJob;
use App\Models\User;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupDownloader;
use App\Services\Backup\BackupIngest;
use App\Services\Backup\BackupSchedule;
use App\Services\Backup\OffsiteCopier;
use App\Services\Backup\RestoreService;
use App\Services\Backup\SftpDestination;
use App\Services\Backup\SftpSecrets;
use App\Services\Backup\SiteBackupBuilder;
use App\Services\System\StorageReport;
use App\Support\PersianFormat;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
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
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;
use ZipArchive;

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
        $all = app(BackupSchedule::class)->all();

        // «روز فول» در حالت تغییرات یک مقدار جداست (با CheckboxList روزهای هفته هم‌مسیر نباشد تا هنگام پنهان بودن آن حذف نشود)
        return $all + ['full_day' => $all['full']['weekdays'][0]];
    }

    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, ['schedule', 'destinations', 'restore'], true) ? $tab : 'backups';
    }

    /** بنر تب بازگردانی؛ کش به‌جای polling مستقیم از دیتابیس خوانده می‌شود. */
    public function restoreRunning(): bool
    {
        return (bool) Cache::get('ava:backup:restore-running');
    }

    /** @return list<Action> افزودن پشتیبان بیرونی از بالای صفحه */
    protected function getHeaderActions(): array
    {
        return [
            $this->uploadBackupsAction(),
            $this->ingestPathAction(),
        ];
    }

    /**
     * ثبت zip یا تکه‌های آپلودشده از رایانه؛ فایل بزرگ‌تر باید با SFTP روی سرور گذاشته شود.
     */
    public function uploadBackupsAction(): Action
    {
        return Action::make('uploadBackups')
            ->label('افزودن پشتیبان از فایل')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->modalHeading('افزودن پشتیبان از فایل‌های رایانه')
            ->modalDescription('فایل zip پشتیبان یا همه‌ی تکه‌های آن را با هم انتخاب کنید. برای فایل‌های بزرگ‌تر از سقف آپلود سرور، از «افزودن پشتیبان از مسیر سرور» استفاده کنید.')
            ->schema([
                FileUpload::make('files')
                    ->label('فایل‌های پشتیبان (zip)')
                    ->multiple()
                    ->minFiles(1)
                    ->maxFiles(50)
                    ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed'])
                    ->disk(BackupCatalog::DISK)
                    ->directory('incoming')
                    ->visibility('private')
                    ->maxSize((int) config('ava-backup.upload_max_mb', 512) * 1024)
                    ->helperText('برای پشتیبان چندتکه، تکه‌ی اول و همه‌ی تکه‌های بعدی را انتخاب کنید.')
                    ->required(),
            ])
            ->action(function (array $data): void {
                abort_unless(self::canAccess(), 403);

                $disk = Storage::disk(BackupCatalog::DISK);
                $relativePaths = array_values((array) ($data['files'] ?? []));
                $paths = array_map(fn (string $relative): string => $disk->path($relative), $relativePaths);
                $source = $this->pickIngestSource($paths);

                if ($source === null) {
                    Notification::make()->danger()->title('تکه‌ی اول پشتیبان پیدا نشد')
                        ->body('فهرست داخل فایل پیدا نشد؛ تکه‌ی اول و همه‌ی تکه‌های پشتیبان را انتخاب کنید.')->send();

                    return;
                }

                if ($this->ingest($source) !== null) {
                    foreach ($relativePaths as $relative) {
                        $disk->delete($relative);
                    }
                }
            });
    }

    /** ثبت پشتیبان بزرگی که مدیر با SFTP یا ابزار دیگری در مسیر خصوصی سرور گذاشته است. */
    public function ingestPathAction(): Action
    {
        return Action::make('ingestPath')
            ->label('افزودن پشتیبان از مسیر سرور')
            ->icon(Heroicon::OutlinedFolderOpen)
            ->color('gray')
            ->modalHeading('افزودن پشتیبان از مسیر سرور')
            ->modalDescription('مسیر کامل فایل zip را وارد کنید. برای پشتیبان چندتکه، مسیر تکه‌ی اول را بدهید و همه‌ی تکه‌ها را در همان پوشه قرار دهید.')
            ->schema([
                TextInput::make('path')
                    ->label('مسیر فایل روی سرور')
                    ->required()
                    ->maxLength(500)
                    ->extraInputAttributes(['dir' => 'ltr', 'autocomplete' => 'off']),
            ])
            ->action(function (array $data): void {
                abort_unless(self::canAccess(), 403);

                $path = trim((string) ($data['path'] ?? ''));
                $real = realpath($path);
                $public = realpath(public_path());

                if ($real === false || ! is_file($real) || ! str_ends_with(strtolower($real), '.zip')
                    || ($public !== false && $this->isPathInside($real, $public))) {
                    Notification::make()->danger()->title('فایل پیدا نشد یا مسیر مجاز نیست')
                        ->body('فایل باید zip باشد و بیرون از پوشه‌ی public قرار داشته باشد.')->send();

                    return;
                }

                $this->ingest($real);
            });
    }

    /** @return string|null نام پشتیبان ثبت‌شده */
    private function ingest(string $source): ?string
    {
        try {
            $name = app(BackupIngest::class)->register($source);
        } catch (RuntimeException $exception) {
            Notification::make()->danger()->title('ثبت پشتیبان انجام نشد')->body($exception->getMessage())->send();

            return null;
        }

        activity('backups')->causedBy(Filament::auth()->user())->event('backup_ingested')
            ->withProperties(['backup' => $name])->log('ثبت پشتیبان بیرونی در فهرست');
        Notification::make()->success()->title('پشتیبان ثبت شد')->body('«'.$name.'» اکنون در فهرست بازگردانی است.')->send();

        return $name;
    }

    /**
     * @param  list<string>  $paths
     */
    private function pickIngestSource(array $paths): ?string
    {
        foreach ($paths as $path) {
            if (! is_file($path) || ! str_ends_with(strtolower($path), '.zip')) {
                continue;
            }

            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                continue;
            }

            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            $zip->close();
            $parts = is_array($manifest) && is_array($manifest['parts'] ?? null) ? $manifest['parts'] : [];
            $first = (string) ($parts[0] ?? '');

            if ($first !== '' && basename($path) === $first) {
                return $path;
            }
        }

        return null;
    }

    private function isPathInside(string $path, string $directory): bool
    {
        $prefix = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if (DIRECTORY_SEPARATOR === '\\') {
            return str_starts_with(strtolower($path), strtolower($prefix));
        }

        return str_starts_with($path, $prefix);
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
                ]);
        }

        return $schema->components($sections)->statePath('data');
    }

    /** @return list<array{key: string, label: string, enabled: bool, targets: string, last: string, last_ok: ?bool, driver: bool}> فهرست جمع‌وجور مقصدهای افزوده‌شده */
    public function destinationList(): array
    {
        $schedule = app(BackupSchedule::class);
        $sets = app(BackupCatalog::class)->all();
        $rows = [];

        foreach ($schedule->destinations() as $key => $destination) {
            if (! $destination['added']) {
                continue;
            }

            // آخرین پشتیبانی که برای این مقصد نتیجه‌ای ثبت کرده
            $last = null;
            foreach ($sets as $set) {
                if (isset($set['offsite'][$key])) {
                    $last = $set['offsite'][$key];

                    break;
                }
            }

            $types = [];
            foreach (['full' => 'کامل', 'db' => 'دیتابیس', 'diff' => 'تغییرات'] as $type => $label) {
                ($schedule->job($type)['offsite'][$key] ?? false) && $types[] = $label;
            }

            $rows[] = [
                'key' => $key,
                'label' => BackupSchedule::DESTINATIONS[$key],
                'enabled' => (bool) $destination['enabled'],
                'targets' => $types === [] ? 'هیچ نوعی تیک نخورده' : implode('، ', $types),
                'last' => $last === null ? 'هنوز ارسالی نشده' : ($last['ok'] ? 'موفق' : 'ناموفق').($last['at'] !== '' ? ' — '.PersianFormat::ago(CarbonImmutable::parse($last['at'])) : ''),
                'last_ok' => $last === null ? null : $last['ok'],
                'driver' => OffsiteCopier::driversInstalled()[$key],
            ];
        }

        return $rows;
    }

    /**
     * نوع‌هایی که هنوز افزوده نشده‌اند (برای «افزودن مقصد»).
     *
     * @return array<string, string>
     */
    public function availableDestinationTypes(): array
    {
        $destinations = app(BackupSchedule::class)->destinations();

        return array_filter(BackupSchedule::DESTINATIONS, fn (string $label, string $key): bool => ! $destinations[$key]['added'], ARRAY_FILTER_USE_BOTH);
    }

    /**
     * افزودن یا ویرایش یک مقصد: اول «نوع اتصال» و فقط فیلدهای همان نوع؛ تیک‌های «کپی این نوع پشتیبان به این مقصد» هم داخل همین فرم است.
     */
    public function editDestinationAction(): Action
    {
        return Action::make('editDestination')
            ->modalHeading(fn (array $arguments): string => isset($arguments['destination']) ? 'ویرایش مقصد '.BackupSchedule::DESTINATIONS[$arguments['destination']] : 'افزودن مقصد')
            ->modalSubmitActionLabel('ذخیره')
            ->fillForm(fn (array $arguments): array => $this->destinationFormState($arguments['destination'] ?? null))
            ->schema(fn (array $arguments): array => $this->destinationFields(isset($arguments['destination'])))
            ->action(function (array $data, array $arguments): void {
                abort_unless(self::canAccess(), 403);

                $this->saveDestination((string) ($arguments['destination'] ?? $data['type']), $data);
            });
    }

    /** @return array<string, mixed> */
    private function destinationFormState(?string $key): array
    {
        $schedule = app(BackupSchedule::class);
        $key ??= (string) array_key_first($this->availableDestinationTypes());
        $destination = $schedule->destination($key);

        return [
            'type' => $key,
            ...$destination,
            'enabled' => $destination['added'] ? $destination['enabled'] : true,
            // مقصد SFTP تازه: ورود با کلید SSH (امن‌تر از رمز) پیش‌فرض است
            'auth_type' => $destination['added'] ? ($destination['auth_type'] ?? 'key') : 'key',
            'copy_full' => (bool) ($schedule->job('full')['offsite'][$key] ?? true),
            'copy_db' => (bool) ($schedule->job('db')['offsite'][$key] ?? true),
            'copy_diff' => (bool) ($schedule->job('diff')['offsite'][$key] ?? true),
            'sftp_password' => null,
            'sftp_private_key' => null,
            'sftp_passphrase' => null,
        ];
    }

    /** @return list<mixed> */
    private function destinationFields(bool $editing): array
    {
        $secrets = app(SftpSecrets::class);
        $isSftp = fn (Get $get): bool => $get('type') === 'sftp';

        return [
            Select::make('type')->label('نوع اتصال')->options($editing ? BackupSchedule::DESTINATIONS : $this->availableDestinationTypes())->required()->native(false)->live()->disabled($editing)->dehydrated(),
            Text::make(fn (Get $get): string => match ($get('type')) {
                's3' => 'اتصال S3 (کلید و آدرس) از AWS_* در env سرور خوانده می‌شود.',
                'ftp' => 'اتصال FTP (میزبان، کاربر و رمز) از FTP_* در env سرور خوانده می‌شود.',
                default => 'سرور دیگر با SSH. رمز یا کلید خصوصی رمزنگاری‌شده ذخیره می‌شود و بعد از ذخیره فقط «تنظیم شده» دیده می‌شود.',
            }),
            Toggle::make('enabled')->label('فعال'),
            TextInput::make('host')->label('میزبان (نام یا IP)')->maxLength(253)->extraInputAttributes(['dir' => 'ltr'])->visible($isSftp),
            TextInput::make('port')->label('پورت')->numeric()->integer()->minValue(1)->maxValue(65535)->default(22)->visible($isSftp),
            TextInput::make('username')->label('نام کاربری')->maxLength(64)->extraInputAttributes(['dir' => 'ltr', 'autocomplete' => 'off'])->visible($isSftp),
            Select::make('auth_type')->label('ورود با')->options(['key' => 'کلید SSH (پیشنهادی)', 'password' => 'رمز عبور'])->native(false)->live()->visible($isSftp),
            TextInput::make('sftp_password')->label('رمز')->password()->revealable()->maxLength(400)
                ->placeholder(fn (): string => $secrets->get('password') !== null ? 'تنظیم شده؛ برای تغییر مقدار تازه بنویسید' : '')
                ->extraInputAttributes(['autocomplete' => 'new-password', 'dir' => 'ltr'])
                ->visible(fn (Get $get): bool => $get('type') === 'sftp' && $get('auth_type') !== 'key'),
            Textarea::make('sftp_private_key')->label('کلید خصوصی (OpenSSH یا PEM) — یا خالی بگذارید و بعد از ذخیره «ساخت جفت کلید SSH» را بزنید')->rows(4)->maxLength(10000)
                ->placeholder(fn (): string => $secrets->get('private_key') !== null ? 'تنظیم شده؛ برای تغییر کلید تازه را بچسبانید' : '')
                ->extraInputAttributes(['autocomplete' => 'off', 'dir' => 'ltr'])
                ->visible(fn (Get $get): bool => $get('type') === 'sftp' && $get('auth_type') === 'key'),
            TextInput::make('sftp_passphrase')->label('رمز کلید خصوصی (اگر دارد)')->password()->revealable()->maxLength(400)
                ->placeholder(fn (): string => $secrets->get('passphrase') !== null ? 'تنظیم شده' : '')
                ->extraInputAttributes(['autocomplete' => 'new-password', 'dir' => 'ltr'])
                ->visible(fn (Get $get): bool => $get('type') === 'sftp' && $get('auth_type') === 'key'),
            TextInput::make('path')->label(fn (Get $get): string => $get('type') === 'sftp' ? 'مسیر روی سرور' : 'پوشه در مقصد')->maxLength(200)->extraInputAttributes(['dir' => 'ltr'])->helperText('فقط حرف انگلیسی، عدد و - _ . /'),
            Select::make('keep_mode')->label('نگهداری روی این مقصد')->options([BackupSchedule::KEEP_COUNT => 'بر اساس تعداد پشتیبان', BackupSchedule::KEEP_DAYS => 'بر اساس تعداد روز'])->required()->native(false)->live(),
            TextInput::make('keep_count')->label('چند پشتیبان بماند')->numeric()->minValue(1)->maxValue(365)->visible(fn (Get $get): bool => $get('keep_mode') !== BackupSchedule::KEEP_DAYS),
            TextInput::make('keep_days')->label('چند روز بماند')->numeric()->minValue(1)->maxValue(3650)->visible(fn (Get $get): bool => $get('keep_mode') === BackupSchedule::KEEP_DAYS),
            Section::make('کدام پشتیبان‌ها به این مقصد بروند؟')->columns(3)->schema([
                Toggle::make('copy_full')->label('کپی به این مقصد: کامل'),
                Toggle::make('copy_db')->label('کپی به این مقصد: فقط دیتابیس'),
                Toggle::make('copy_diff')->label('کپی به این مقصد: تغییرات'),
            ]),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function saveDestination(string $key, array $data): void
    {
        abort_unless(array_key_exists($key, BackupSchedule::DESTINATIONS), 403);

        if ($key === 'sftp') {
            foreach (['password' => 'sftp_password', 'private_key' => 'sftp_private_key', 'passphrase' => 'sftp_passphrase'] as $field => $input) {
                app(SftpSecrets::class)->set($field, is_string($data[$input] ?? null) ? $data[$input] : null);
            }
        }

        $settings = array_intersect_key($data, array_flip(['enabled', 'path', 'keep_mode', 'keep_count', 'keep_days', 'host', 'port', 'username', 'auth_type']));
        $schedule = app(BackupSchedule::class);
        $schedule->save([
            'destinations' => [$key => ['added' => true] + $settings],
            'full' => ['offsite' => [$key => (bool) ($data['copy_full'] ?? false)]],
            'db' => ['offsite' => [$key => (bool) ($data['copy_db'] ?? false)]],
            'diff' => ['offsite' => [$key => (bool) ($data['copy_diff'] ?? false)]],
        ]);

        activity('backups')->causedBy(Filament::auth()->user())->event('destination_saved')->withProperties(['destination' => $key, 'enabled' => (bool) ($data['enabled'] ?? false)])->log('ذخیره‌ی مقصد بیرونی بکاپ');
        Notification::make()->success()->title('مقصد ذخیره شد')->send();
        $this->form->fill($this->formState());
    }

    /** حذف مقصد از فهرست (غیرفعال می‌شود؛ رمز و کلید SFTP هم پاک می‌شود) */
    public function removeDestinationAction(): Action
    {
        return Action::make('removeDestination')
            ->requiresConfirmation()
            ->modalHeading('حذف مقصد؟')
            ->modalDescription('مقصد از فهرست برداشته و غیرفعال می‌شود. فایل‌هایی که قبلاً روی آن مقصد رفته‌اند پاک نمی‌شوند.')
            ->action(function (array $arguments): void {
                abort_unless(self::canAccess() && array_key_exists((string) ($arguments['destination'] ?? ''), BackupSchedule::DESTINATIONS), 403);

                $key = (string) $arguments['destination'];
                // SFTP: کلید عمومی و اثرانگشت هم پاک می‌شود تا افزودن دوباره از صفر و با تأیید تازه باشد
                app(BackupSchedule::class)->save(['destinations' => [$key => ['added' => false, 'enabled' => false] + ($key === 'sftp' ? ['public_key' => '', 'host_fingerprint' => '', 'pending_fingerprint' => ''] : [])]]);
                if ($key === 'sftp') {
                    foreach (SftpSecrets::FIELDS as $field) {
                        app(SftpSecrets::class)->forget($field);
                    }
                }
                activity('backups')->causedBy(Filament::auth()->user())->event('destination_removed')->withProperties(['destination' => $key])->log('حذف مقصد بیرونی بکاپ');
                Notification::make()->success()->title('مقصد حذف شد')->send();
            });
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

        if (($state['mode'] ?? null) === BackupSchedule::MODE_WEEKLY_DIFF && isset($state['full_day'])) {
            $state['full']['weekdays'] = [(int) $state['full_day']];
        }
        unset($state['full_day']);

        $saved = app(BackupSchedule::class)->save($state);
        $this->form->fill($this->formState());

        // مقدار تنظیم‌ها (مسیر، میزبان، رمز) در لاگ نمی‌آید؛ فقط خلاصه‌ی روشن/خاموش
        activity('backups')->causedBy(Filament::auth()->user())->event('schedule_updated')
            ->withProperties(['mode' => $saved['mode'], 'full' => $saved['full']['enabled'], 'db' => $saved['db']['enabled'], 'diff' => $saved['diff']['enabled']])
            ->log('تغییر زمان‌بندی پشتیبان‌گیری');

        Notification::make()->success()->title('زمان‌بندی ذخیره شد')->send();
    }

    /** «تست اتصال» یک مقصد (S3، FTP یا SFTP): فایل کوچک می‌نویسد و پاک می‌کند */
    public function testDestination(string $destination): void
    {
        abort_unless(self::canAccess() && array_key_exists($destination, BackupSchedule::DESTINATIONS), 403);

        if ($destination === 'sftp') {
            $result = app(SftpDestination::class)->test();

            match (true) {
                $result['needs_confirmation'] => Notification::make()->warning()->title('اثرانگشت کلید سرور را تأیید کنید')
                    ->body('اثرانگشت سرور: '.$result['fingerprint'].' — آن را با اثرانگشت واقعی سرورتان مقایسه کنید (روی سرور: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub). اگر یکی است «تأیید اثرانگشت» را بزنید؛ تا تأیید هیچ رمز یا کلیدی فرستاده نمی‌شود.')
                    ->persistent()->send(),
                $result['ok'] => Notification::make()->success()->title('اتصال SFTP برقرار است')
                    ->body('پوشه و فایل آزمایشی ساخته، خوانده و پاک شد. اثرانگشت کلید سرور با مقدار تأییدشده یکی است.')->send(),
                default => Notification::make()->danger()->title('اتصال SFTP ناموفق بود')->body((string) $result['error'])->send(),
            };

            return;
        }

        $result = app(OffsiteCopier::class)->test($destination);
        $result['ok']
            ? Notification::make()->success()->title('اتصال '.BackupSchedule::DESTINATIONS[$destination].' برقرار است')->send()
            : Notification::make()->danger()->title('اتصال '.BackupSchedule::DESTINATIONS[$destination].' ناموفق بود')->body((string) $result['error'])->send();
    }

    /** اثرانگشتی که «تست اتصال» دیده و منتظر تأیید است (برای صفحه) */
    public function pendingSftpFingerprint(): ?string
    {
        $sftp = app(BackupSchedule::class)->destination('sftp');

        return $sftp['host_fingerprint'] === '' && $sftp['pending_fingerprint'] !== '' ? (string) $sftp['pending_fingerprint'] : null;
    }

    /** کلید عمومی جفت‌کلید ساخته‌شده در پنل (عمومی است؛ برای کپی در authorized_keys) */
    public function sftpPublicKey(): ?string
    {
        $key = (string) app(BackupSchedule::class)->destination('sftp')['public_key'];

        return $key !== '' && app(SftpSecrets::class)->get('private_key') !== null ? $key : null;
    }

    /** مدیر کل اثرانگشت نمایش‌داده‌شده را تأیید می‌کند (فقط اگر هنوز همان باشد) */
    public function confirmSftpFingerprint(string $fingerprint): void
    {
        abort_unless(self::canAccess(), 403);

        if (! app(SftpDestination::class)->confirmFingerprint($fingerprint)) {
            Notification::make()->danger()->title('اثرانگشت تأیید نشد')->body('اثرانگشت عوض شده یا منقضی است؛ دوباره «تست اتصال» را بزنید.')->send();

            return;
        }

        activity('backups')->causedBy(Filament::auth()->user())->event('sftp_fingerprint_confirmed')->withProperties(['fingerprint' => $fingerprint])->log('تأیید اثرانگشت سرور SFTP');
        Notification::make()->success()->title('اثرانگشت تأیید و ذخیره شد')->body('حالا دوباره «تست اتصال» را بزنید تا ورود، ساخت پوشه و نوشتن فایل آزمایش شود.')->send();
    }

    /** «ساخت جفت کلید SSH»: کلید خصوصی فقط رمزنگاری‌شده روی سرور می‌ماند؛ کلید عمومی برای کپی نمایش داده می‌شود */
    public function generateSftpKeyAction(): Action
    {
        return Action::make('generateSftpKey')
            ->label('ساخت جفت کلید SSH')
            ->requiresConfirmation()
            ->modalHeading('ساخت جفت کلید SSH؟')
            ->modalDescription(fn (): string => app(SftpSecrets::class)->get('private_key') !== null
                ? 'کلید خصوصی فعلی جایگزین می‌شود و کلید عمومی قبلی دیگر کار نمی‌کند؛ باید کلید عمومی تازه را در سرور مقصد بگذارید.'
                : 'کلید خصوصی فقط روی همین سرور و رمزنگاری‌شده می‌ماند و هرگز نمایش داده نمی‌شود. کلید عمومی را در فایل authorized_keys سرور مقصد بگذارید.')
            ->modalSubmitActionLabel('بساز')
            ->action(function (): void {
                abort_unless(self::canAccess(), 403);

                app(SftpDestination::class)->generateKeyPair();
                activity('backups')->causedBy(Filament::auth()->user())->event('sftp_key_generated')->log('ساخت جفت کلید SSH برای SFTP');
                Notification::make()->success()->title('جفت کلید ساخته شد')->body('کلید عمومی زیر مقصد SFTP نمایش داده شد؛ آن را کپی و در سرور مقصد بگذارید.')->send();
            });
    }

    /** مدیر کل اثرانگشت جدید سرور SFTP را (بعد از اطمینان از تغییر سرور) می‌پذیرد */
    public function acceptSftpFingerprint(): void
    {
        abort_unless(self::canAccess(), 403);

        app(SftpDestination::class)->acceptNewFingerprint();
        activity('backups')->causedBy(Filament::auth()->user())->event('sftp_fingerprint_reset')->log('پذیرفتن اثرانگشت جدید سرور SFTP');
        Notification::make()->warning()->title('اثرانگشت قبلی پاک شد')->body('«تست اتصال SFTP» را بزنید و اثرانگشت تازه را بعد از مقایسه تأیید کنید.')->send();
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
        $path = BackupCatalog::DIRECTORY.'/'.$file;
        $disk = Storage::disk(BackupCatalog::DISK);
        if (! $disk->exists($path)) {
            Notification::make()->danger()->title('این پشتیبان پیدا نشد')->send();

            return null;
        }

        activity('backups')->causedBy(Filament::auth()->user())->event('backup_downloaded')->withProperties(['backup' => $name, 'part' => $file])->log('دانلود پشتیبان');

        return app(BackupDownloader::class)->stream($path, (int) $disk->size($path), false, $file);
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
        $this->tab = 'restore';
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
