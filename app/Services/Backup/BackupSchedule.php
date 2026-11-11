<?php

namespace App\Services\Backup;

use App\Services\SettingService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * زمان‌بندی و نگهداری پشتیبان‌ها؛ از جدول تنظیمات (قابل ویرایش در پنل) خوانده می‌شود و env/config فقط مقدار پیش‌فرض است.
 *
 * برای هر نوع (کامل و فقط دیتابیس) جدا: روشن/خاموش، تکرار (روزانه، هفتگی با روزهای هفته، ماهانه با روز ماه)، ساعت و
 * مدت نگهداری (به تعداد یا به روز). کپی بیرونی (S3 یا FTP) هم روشن/خاموش و نگهداری جدا دارد.
 * زمان‌بند لاراول هر دقیقه isDue() را می‌پرسد؛ پس تغییر در پنل بی‌درنگ اثر می‌کند.
 */
class BackupSchedule
{
    public const KEY = 'backup_schedule';

    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const KEEP_COUNT = 'count';

    public const KEEP_DAYS = 'days';

    /** دیسک‌های مجاز برای کپی بیرونی */
    public const OFFSITE_DISKS = ['s3' => 'S3', 'ftp' => 'FTP'];

    /** فاصله‌ی مجاز بعد از ساعت اجرا تا هشدار «عقب‌افتاده» (ساخت پشتیبان کامل چند دقیقه طول می‌کشد) */
    private const OVERDUE_GRACE_HOURS = 3;

    /** روزهای هفته با شماره‌ی Carbon (۰ = یکشنبه)، به ترتیب هفته‌ی ایرانی */
    public const WEEKDAYS = [6 => 'شنبه', 0 => 'یکشنبه', 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه'];

    public function __construct(private readonly SettingService $settings) {}

    /**
     * همه‌ی تنظیم‌های نرمال‌شده (پیش‌فرض + مقدار ذخیره‌شده).
     *
     * @return array{full: array<string, mixed>, db: array<string, mixed>, offsite: array<string, mixed>}
     */
    public function all(): array
    {
        $stored = $this->settings->get(self::KEY);
        $stored = is_array($stored) ? $stored : [];
        $defaults = $this->defaults();

        return [
            'full' => $this->normalizeJob(is_array($stored['full'] ?? null) ? $stored['full'] : [], $defaults['full']),
            'db' => $this->normalizeJob(is_array($stored['db'] ?? null) ? $stored['db'] : [], $defaults['db']),
            'offsite' => $this->normalizeOffsite(is_array($stored['offsite'] ?? null) ? $stored['offsite'] : [], $defaults['offsite']),
        ];
    }

    /** @return array<string, mixed> */
    public function job(string $type): array
    {
        return $this->all()[$type === SiteBackupBuilder::TYPE_DB ? 'db' : 'full'];
    }

    /** @return array<string, mixed> */
    public function offsite(): array
    {
        return $this->all()['offsite'];
    }

    /**
     * ذخیره با SettingService (تا کش پاک شود)؛ مقدار ناسالم به مقدار مجاز نزدیک اصلاح می‌شود.
     *
     * @param  array<string, mixed>  $input
     * @return array{full: array<string, mixed>, db: array<string, mixed>, offsite: array<string, mixed>}
     */
    public function save(array $input): array
    {
        $defaults = $this->defaults();
        $normalized = [
            'full' => $this->normalizeJob(is_array($input['full'] ?? null) ? $input['full'] : [], $defaults['full']),
            'db' => $this->normalizeJob(is_array($input['db'] ?? null) ? $input['db'] : [], $defaults['db']),
            'offsite' => $this->normalizeOffsite(is_array($input['offsite'] ?? null) ? $input['offsite'] : [], $defaults['offsite']),
        ];

        $this->settings->set(self::KEY, $normalized);

        return $normalized;
    }

    /** آیا الان (تا دقیقه) نوبت اجرای این نوع است؟ زمان‌بند هر دقیقه می‌پرسد. */
    public function isDue(string $type, CarbonInterface $at): bool
    {
        $job = $this->job($type);

        return $job['enabled'] && $at->format('H:i') === $job['time'] && $this->runsOn($job, $at);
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
            if ($candidate->gt($from) && $this->runsOn($job, $candidate)) {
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
            if ($candidate->lte($from) && $this->runsOn($job, $candidate)) {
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
     * @return array{full: array<string, mixed>, db: array<string, mixed>, offsite: array<string, mixed>}
     */
    public function defaults(): array
    {
        $schedule = (array) config('ava-backup.schedule');
        $offsite = (array) config('ava-backup.offsite');

        return [
            'full' => ['enabled' => true, 'frequency' => self::WEEKLY, 'weekdays' => [(int) $schedule['full_day']], 'day_of_month' => 1, 'time' => (string) $schedule['full_at'], 'keep_mode' => self::KEEP_COUNT, 'keep_count' => (int) config('ava-backup.keep_weekly'), 'keep_days' => 30],
            'db' => ['enabled' => true, 'frequency' => self::DAILY, 'weekdays' => [(int) $schedule['full_day']], 'day_of_month' => 1, 'time' => (string) $schedule['db_at'], 'keep_mode' => self::KEEP_COUNT, 'keep_count' => (int) config('ava-backup.keep_daily'), 'keep_days' => 14],
            'offsite' => ['enabled' => (bool) $offsite['enabled'], 'disk' => (string) $offsite['disk'], 'path' => (string) $offsite['path'], 'keep_mode' => self::KEEP_COUNT, 'keep_count' => (int) ($offsite['keep_count'] ?? 8), 'keep_days' => (int) ($offsite['keep_days'] ?? 60)],
        ];
    }

    /** @param  array<string, mixed>  $job */
    private function runsOn(array $job, CarbonInterface $date): bool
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

        return [
            'enabled' => (bool) ($value['enabled'] ?? $default['enabled']),
            'frequency' => $frequency,
            // هفتگی بدون روز انتخاب‌شده هرگز اجرا نمی‌شد؛ به پیش‌فرض برمی‌گردد
            'weekdays' => $weekdays === [] ? $default['weekdays'] : $weekdays,
            'day_of_month' => $this->clamp($value['day_of_month'] ?? $default['day_of_month'], 1, 31),
            'time' => $this->time($value['time'] ?? null, (string) $default['time']),
            ...$this->keep($value, $default),
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $default
     * @return array<string, mixed>
     */
    private function normalizeOffsite(array $value, array $default): array
    {
        $disk = (string) ($value['disk'] ?? $default['disk']);
        $path = trim((string) ($value['path'] ?? $default['path']), " /\t\n\r");

        return [
            'enabled' => (bool) ($value['enabled'] ?? $default['enabled']),
            'disk' => array_key_exists($disk, self::OFFSITE_DISKS) ? $disk : 's3',
            // مسیر فقط حرف، عدد و - _ / (بدون .. و نویسه‌ی عجیب)
            'path' => preg_match('/^[A-Za-z0-9_\-\/]{1,100}$/', $path) === 1 && ! str_contains($path, '..') ? $path : (string) $default['path'],
            ...$this->keep($value, $default),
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
