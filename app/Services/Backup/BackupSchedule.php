<?php

namespace App\Services\Backup;

use App\Services\SettingService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * زمان‌بندی، نگهداری و مقصد پشتیبان‌ها؛ از جدول تنظیمات (قابل ویرایش در پنل) خوانده می‌شود و env/config فقط پیش‌فرض است.
 *
 * حالت پشتیبان‌گیری (فقط یکی فعال):
 * - simple: همان رفتار قبلی؛ «کامل» و «فقط دیتابیس» هر کدام برنامه‌ی خودشان را دارند.
 * - weekly_diff: «کامل» هفتگی (یک روز و ساعت) + «تغییرات» (diff) در بقیه‌ی روزها که فقط فایل‌های تازه یا تغییرکرده نسبت به
 *   آخرین کامل (با checksum) و دیتابیس کامل فشرده‌ی همان روز را دارد. «فقط دیتابیس» هم مستقل می‌تواند روشن بماند.
 *
 * مقصدهای بیرونی (S3، FTP، SFTP) هر کدام روشن/خاموش، نگهداری جدا و (برای هر نوع پشتیبان) تیک «کپی به این مقصد» دارند.
 * رمز و کلید خصوصی SFTP اینجا نیست (SftpSecrets، رمزنگاری‌شده).
 */
class BackupSchedule
{
    public const KEY = 'backup_schedule';

    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const KEEP_COUNT = 'count';

    public const KEEP_DAYS = 'days';

    public const MODE_SIMPLE = 'simple';

    public const MODE_WEEKLY_DIFF = 'weekly_diff';

    /** مقصدهای بیرونی */
    public const DESTINATIONS = ['s3' => 'S3', 'ftp' => 'FTP', 'sftp' => 'SFTP'];

    /** نوع‌های پشتیبانِ قابل زمان‌بندی (ایمنی فقط پیش از بازگردانی ساخته می‌شود) */
    public const TYPES = ['full', 'db', 'diff'];

    /** فاصله‌ی مجاز بعد از ساعت اجرا تا هشدار «عقب‌افتاده» (ساخت پشتیبان کامل چند دقیقه طول می‌کشد) */
    private const OVERDUE_GRACE_HOURS = 3;

    /** روزهای هفته با شماره‌ی Carbon (۰ = یکشنبه)، به ترتیب هفته‌ی ایرانی */
    public const WEEKDAYS = [6 => 'شنبه', 0 => 'یکشنبه', 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه'];

    public function __construct(private readonly SettingService $settings) {}

    /**
     * همه‌ی تنظیم‌های نرمال‌شده (پیش‌فرض + مقدار ذخیره‌شده).
     *
     * @return array{mode: string, full: array<string, mixed>, db: array<string, mixed>, diff: array<string, mixed>, destinations: array<string, array<string, mixed>>}
     */
    public function all(): array
    {
        $stored = $this->settings->get(self::KEY);

        return $this->normalize(is_array($stored) ? $stored : []);
    }

    /** @return array<string, mixed> */
    public function job(string $type): array
    {
        $all = $this->all();

        return $all[in_array($type, ['db', 'diff'], true) ? $type : 'full'];
    }

    public function mode(): string
    {
        return $this->all()['mode'];
    }

    /** @return array<string, mixed> */
    public function destination(string $name): array
    {
        return $this->all()['destinations'][$name] ?? [];
    }

    /** @return array<string, array<string, mixed>> */
    public function destinations(): array
    {
        return $this->all()['destinations'];
    }

    /**
     * مقصدهای روشنی که این نوع پشتیبان باید به آن‌ها کپی شود.
     *
     * @return list<string>
     */
    public function targetsFor(string $type): array
    {
        $all = $this->all();
        $flags = (array) ($all[$type]['offsite'] ?? []);
        $targets = [];

        foreach ($all['destinations'] as $name => $destination) {
            if ($destination['enabled'] && ($flags[$name] ?? false)) {
                $targets[] = $name;
            }
        }

        return $targets;
    }

    /**
     * ذخیره با SettingService (تا کش پاک شود)؛ مقدار ناسالم به مقدار مجاز نزدیک اصلاح می‌شود.
     *
     * @param  array<string, mixed>  $input
     * @return array{mode: string, full: array<string, mixed>, db: array<string, mixed>, diff: array<string, mixed>, destinations: array<string, array<string, mixed>>}
     */
    public function save(array $input): array
    {
        // مقدار نیامده یعنی بدون تغییر نسبت به آنچه الان ذخیره است
        $normalized = $this->normalize($this->merge($this->all(), $input));

        $this->settings->set(self::KEY, $normalized);

        return $normalized;
    }

    /**
     * ادغام ورودی روی مقدار فعلی: آرایه‌ی انجمنی کلید به کلید، لیست (مثل روزهای هفته) کامل جایگزین می‌شود.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function merge(array $base, array $input): array
    {
        foreach ($input as $key => $value) {
            $base[$key] = is_array($value) && is_array($base[$key] ?? null) && ! array_is_list($value) ? $this->merge($base[$key], $value) : $value;
        }

        return $base;
    }

    /** آیا الان (تا دقیقه) نوبت اجرای این نوع است؟ زمان‌بند هر دقیقه می‌پرسد. */
    public function isDue(string $type, CarbonInterface $at): bool
    {
        $job = $this->job($type);

        return $job['enabled'] && $at->format('H:i') === $job['time'] && $this->runsOn($type, $at);
    }

    /** اجرای بعدی بعد از $from (null اگر خاموش است) */
    public function nextRun(string $type, ?CarbonInterface $from = null): ?CarbonImmutable
    {
        $job = $this->job($type);
        if (! $job['enabled']) {
            return null;
        }

        $from = CarbonImmutable::instance($from ?? now());

        // ماهانه (روز ۳۱) حداکثر ۶۲ روز و هفتگی ۷ روز؛ ۴۰۰ سقف ایمنی است
        for ($offset = 0; $offset <= 400; $offset++) {
            $candidate = $this->at($job, $from->startOfDay()->addDays($offset));
            if ($candidate->gt($from) && $this->runsOn($type, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** آخرین زمانی که طبق برنامه باید اجرا می‌شد (تا و شامل $from) */
    public function previousRun(string $type, ?CarbonInterface $from = null): ?CarbonImmutable
    {
        $job = $this->job($type);
        if (! $job['enabled']) {
            return null;
        }

        $from = CarbonImmutable::instance($from ?? now());

        for ($offset = 0; $offset <= 400; $offset++) {
            $candidate = $this->at($job, $from->startOfDay()->subDays($offset));
            if ($candidate->lte($from) && $this->runsOn($type, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** زمان آخرین پشتیبان موفق (سالم یا هنوز بررسی‌نشده، نه خراب) از این نوع */
    public function lastSuccess(string $type): ?CarbonImmutable
    {
        foreach (app(BackupCatalog::class)->all() as $set) {
            if ($set['type'] === $type && ! $set['legacy'] && $set['health'] !== BackupCatalog::DAMAGED) {
                return $set['created_at'];
            }
        }

        return null;
    }

    /** پشتیبان این نوع بعد از آخرین زمان برنامه‌ریزی‌شده (با مهلت) ساخته نشده است؟ */
    public function isOverdue(string $type, ?CarbonInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now());
        $previous = $this->previousRun($type, $now);

        if ($previous === null || $now->lt($previous->addHours(self::OVERDUE_GRACE_HOURS))) {
            return false;
        }

        $last = $this->lastSuccess($type);

        return $last === null || $last->lt($previous->subMinutes(5));
    }

    /**
     * مقدار پیش‌فرض از config/env (همان رفتار قبل از وجود تنظیم پنل).
     *
     * @return array{mode: string, full: array<string, mixed>, db: array<string, mixed>, diff: array<string, mixed>, destinations: array<string, array<string, mixed>>}
     */
    public function defaults(): array
    {
        $schedule = (array) config('ava-backup.schedule');
        $offsite = (array) config('ava-backup.offsite');
        $allTargets = array_fill_keys(array_keys(self::DESTINATIONS), true);
        $keep = ['keep_mode' => self::KEEP_COUNT, 'keep_count' => (int) ($offsite['keep_count'] ?? 8), 'keep_days' => (int) ($offsite['keep_days'] ?? 60)];

        return [
            'mode' => self::MODE_SIMPLE,
            'full' => ['enabled' => true, 'frequency' => self::WEEKLY, 'weekdays' => [(int) $schedule['full_day']], 'day_of_month' => 1, 'time' => (string) $schedule['full_at'], 'keep_mode' => self::KEEP_COUNT, 'keep_count' => (int) config('ava-backup.keep_weekly'), 'keep_days' => 30, 'offsite' => $allTargets],
            'db' => ['enabled' => true, 'frequency' => self::DAILY, 'weekdays' => [(int) $schedule['full_day']], 'day_of_month' => 1, 'time' => (string) $schedule['db_at'], 'keep_mode' => self::KEEP_COUNT, 'keep_count' => (int) config('ava-backup.keep_daily'), 'keep_days' => 14, 'offsite' => $allTargets],
            // تغییرات روزانه: در حالت weekly_diff در همه‌ی روزهای غیرِ روز کامل؛ نگهداری‌اش همراه زنجیره‌ی کامل است
            'diff' => ['enabled' => true, 'frequency' => self::DAILY, 'weekdays' => [(int) $schedule['full_day']], 'day_of_month' => 1, 'time' => '03:30', 'keep_mode' => self::KEEP_COUNT, 'keep_count' => (int) config('ava-backup.keep_weekly'), 'keep_days' => 30, 'offsite' => $allTargets],
            'destinations' => [
                's3' => ['enabled' => (bool) $offsite['enabled'] && $offsite['disk'] === 's3', 'path' => (string) $offsite['path']] + $keep,
                'ftp' => ['enabled' => (bool) $offsite['enabled'] && $offsite['disk'] === 'ftp', 'path' => (string) $offsite['path']] + $keep,
                'sftp' => ['enabled' => false, 'host' => '', 'port' => 22, 'username' => '', 'auth_type' => 'password', 'host_fingerprint' => '', 'pending_fingerprint' => '', 'public_key' => '', 'path' => (string) $offsite['path']] + $keep,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $stored
     * @return array{mode: string, full: array<string, mixed>, db: array<string, mixed>, diff: array<string, mixed>, destinations: array<string, array<string, mixed>>}
     */
    private function normalize(array $stored): array
    {
        $defaults = $this->defaults();

        // ساختار قدیمی: یک مقصد بیرونی (offsite) با دیسک انتخابی → همان مقصد در ساختار تازه
        if (! isset($stored['destinations']) && is_array($stored['offsite'] ?? null)) {
            $old = $stored['offsite'];
            $disk = array_key_exists((string) ($old['disk'] ?? ''), self::DESTINATIONS) ? (string) $old['disk'] : 's3';
            $stored['destinations'] = [$disk => $old];
        }

        $mode = ($stored['mode'] ?? null) === self::MODE_WEEKLY_DIFF ? self::MODE_WEEKLY_DIFF : self::MODE_SIMPLE;
        $full = $this->normalizeJob(is_array($stored['full'] ?? null) ? $stored['full'] : [], $defaults['full']);

        // کامل هفتگی در این حالت دقیقاً یک روز دارد
        if ($mode === self::MODE_WEEKLY_DIFF) {
            $full['frequency'] = self::WEEKLY;
            $full['weekdays'] = [$full['weekdays'][0]];
        }

        $destinations = [];
        foreach (array_keys(self::DESTINATIONS) as $name) {
            $destinations[$name] = $this->normalizeDestination($name, is_array($stored['destinations'][$name] ?? null) ? $stored['destinations'][$name] : [], $defaults['destinations'][$name]);
        }

        return [
            'mode' => $mode,
            'full' => $full,
            'db' => $this->normalizeJob(is_array($stored['db'] ?? null) ? $stored['db'] : [], $defaults['db']),
            'diff' => $this->normalizeJob(is_array($stored['diff'] ?? null) ? $stored['diff'] : [], $defaults['diff']),
            'destinations' => $destinations,
        ];
    }

    private function runsOn(string $type, CarbonInterface $date): bool
    {
        $all = $this->all();

        if ($type === 'diff') {
            // تغییرات فقط در حالت weekly_diff و در همه‌ی روزها جز روز کامل (کامل خودش همه‌چیز را دارد)
            return $all['mode'] === self::MODE_WEEKLY_DIFF && ! $this->matches($all['full'], $date);
        }

        return $this->matches($all[$type === 'db' ? 'db' : 'full'], $date);
    }

    /** @param  array<string, mixed>  $job */
    private function matches(array $job, CarbonInterface $date): bool
    {
        return match ($job['frequency']) {
            self::WEEKLY => in_array($date->dayOfWeek, $job['weekdays'], true),
            // ماه کوتاه‌تر از روز انتخابی (مثلاً ۳۱) در آخرین روز همان ماه اجرا می‌شود
            self::MONTHLY => $date->day === min((int) $job['day_of_month'], $date->daysInMonth),
            default => true,
        };
    }

    /** @param  array<string, mixed>  $job */
    private function at(array $job, CarbonImmutable $day): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', (string) $job['time']));

        return $day->setTime($hour, $minute);
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $default
     * @return array<string, mixed>
     */
    private function normalizeJob(array $value, array $default): array
    {
        $frequency = in_array($value['frequency'] ?? null, [self::DAILY, self::WEEKLY, self::MONTHLY], true) ? $value['frequency'] : $default['frequency'];
        $weekdays = array_values(array_unique(array_filter(array_map('intval', array_filter((array) ($value['weekdays'] ?? $default['weekdays']), 'is_numeric')), fn (int $day): bool => $day >= 0 && $day <= 6)));
        sort($weekdays);
        $flags = is_array($value['offsite'] ?? null) ? $value['offsite'] : [];
        $offsite = [];
        foreach (array_keys(self::DESTINATIONS) as $name) {
            $offsite[$name] = (bool) ($flags[$name] ?? $default['offsite'][$name]);
        }

        return [
            'enabled' => (bool) ($value['enabled'] ?? $default['enabled']),
            'frequency' => $frequency,
            // هفتگی بدون روز انتخاب‌شده هرگز اجرا نمی‌شد؛ به پیش‌فرض برمی‌گردد
            'weekdays' => $weekdays === [] ? $default['weekdays'] : $weekdays,
            'day_of_month' => $this->clamp($value['day_of_month'] ?? $default['day_of_month'], 1, 31),
            'time' => $this->time($value['time'] ?? null, (string) $default['time']),
            'offsite' => $offsite,
            ...$this->keep($value, $default),
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $default
     * @return array<string, mixed>
     */
    private function normalizeDestination(string $name, array $value, array $default): array
    {
        $path = trim((string) ($value['path'] ?? $default['path']), " \t\n\r");
        $path = $name === 'sftp' ? $path : trim($path, '/');
        // مسیر فقط حرف، عدد و - _ . / (بدون .. و نویسه‌ی عجیب)
        $validPath = preg_match('/^[A-Za-z0-9_\-\.\/]{1,200}$/', $path) === 1 && ! str_contains($path, '..');

        $enabled = (bool) ($value['enabled'] ?? $default['enabled']);
        $result = [
            'enabled' => $enabled,
            // «افزوده‌شده» = در فهرست مقصدهای پنل است (مقصدِ روشنِ قدیمی خودکار افزوده حساب می‌شود)
            'added' => (bool) ($value['added'] ?? $enabled),
            'path' => $validPath ? $path : (string) $default['path'],
            ...$this->keep($value, $default),
        ];

        if ($name !== 'sftp') {
            return $result;
        }

        $host = strtolower(trim((string) ($value['host'] ?? $default['host'])));
        $username = trim((string) ($value['username'] ?? $default['username']));
        $fingerprint = trim((string) ($value['host_fingerprint'] ?? $default['host_fingerprint']));
        $pending = trim((string) ($value['pending_fingerprint'] ?? $default['pending_fingerprint']));
        $publicKey = trim((string) ($value['public_key'] ?? $default['public_key']));

        return $result + [
            // نام میزبان یا IP؛ نام نامعتبر هرگز ذخیره نمی‌شود
            'host' => preg_match('/^[a-z0-9]([a-z0-9\-\.]{0,251}[a-z0-9])?$/', $host) === 1 || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false ? $host : '',
            'port' => $this->clamp($value['port'] ?? $default['port'], 1, 65535),
            'username' => preg_match('/^[A-Za-z0-9_\-\.@]{1,64}$/', $username) === 1 ? $username : '',
            'auth_type' => ($value['auth_type'] ?? $default['auth_type']) === 'key' ? 'key' : 'password',
            'host_fingerprint' => preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/', $fingerprint) === 1 ? $fingerprint : '',
            // اثرانگشتی که «تست اتصال» دیده و هنوز مدیر کل تأییدش نکرده (تا تأیید، هیچ رمزی به سرور نمی‌رود)
            'pending_fingerprint' => preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/', $pending) === 1 ? $pending : '',
            // کلید عمومیِ جفت‌کلیدی که پنل ساخته (عمومی است و برای کپی در authorized_keys نمایش داده می‌شود)
            'public_key' => preg_match('/^ssh-ed25519 [A-Za-z0-9+\/=]{40,120}( [A-Za-z0-9_@.\-]{1,64})?$/', $publicKey) === 1 ? $publicKey : '',
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $default
     * @return array{keep_mode: string, keep_count: int, keep_days: int}
     */
    private function keep(array $value, array $default): array
    {
        return [
            'keep_mode' => ($value['keep_mode'] ?? $default['keep_mode']) === self::KEEP_DAYS ? self::KEEP_DAYS : self::KEEP_COUNT,
            'keep_count' => $this->clamp($value['keep_count'] ?? $default['keep_count'], 1, 365),
            'keep_days' => $this->clamp($value['keep_days'] ?? $default['keep_days'], 1, 3650),
        ];
    }

    private function clamp(mixed $value, int $min, int $max): int
    {
        return max($min, min($max, (int) $value));
    }

    private function time(mixed $value, string $default): string
    {
        // انتخاب‌گر ساعت پنل ممکن است ثانیه هم بدهد (۰۲:۳۰:۰۰)
        $value = is_string($value) && preg_match('/^\d{2}:\d{2}:\d{2}$/', $value) === 1 ? substr($value, 0, 5) : $value;

        return is_string($value) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value) === 1 ? $value : $default;
    }
}
