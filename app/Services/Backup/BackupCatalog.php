<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * فهرست پشتیبان‌های ذخیره‌شده روی دیسک خصوصی `backups`.
 *
 * دو نوع پشتیبان:
 * - «مجموعه» (جدید): یک یا چند تکه‌ی zip + فایل‌های جانبی `{نام}.meta.json` (خلاصه، آخر از همه نوشته می‌شود)،
 *   `{نام}.manifest.json` (فهرست کامل فایل‌ها با حجم و هش) و `{نام}.health.json` (نتیجه‌ی بررسی سلامت).
 * - «قدیمی»: یک zip ساده‌ی ساخته‌شده با spatie (بدون فهرست)؛ فقط بازگردانی دیتابیس.
 *
 * نام از مرورگر می‌آید؛ فقط نامی پذیرفته می‌شود که «واقعاً در همین فهرست» باشد،
 * پس مسیرنما (../) یا فایل دلخواه هرگز به دانلود یا بازگردانی نمی‌رسد.
 */
class BackupCatalog
{
    public const DISK = 'backups';

    /** پوشه‌ی پشتیبان‌های این برنامه (همان نام در config/ava-backup.php) */
    public const DIRECTORY = 'ava-news';

    public const HEALTHY = 'healthy';

    public const DAMAGED = 'damaged';

    public const UNCHECKED = 'unchecked';

    /**
     * جدیدترین اول.
     *
     * @return list<array{name: string, size: int, created_at: CarbonImmutable, type: string, legacy: bool, parts: list<string>, health: string, health_checked_at: ?CarbonImmutable, problems: list<string>, counts: array<string, int>, base: ?string, offsite: array<string, array{ok: bool, at: string, error: string|null}>}>
     */
    public function all(): array
    {
        $disk = Storage::disk(self::DISK);
        $files = $disk->files(self::DIRECTORY);
        $names = array_map('basename', $files);
        $sets = [];
        $coveredZips = [];

        foreach ($names as $file) {
            if (! str_ends_with($file, '.meta.json')) {
                continue;
            }

            $name = substr($file, 0, -strlen('.meta.json'));
            $meta = $this->readJson(self::DIRECTORY.'/'.$file);
            if ($meta === null) {
                continue;
            }

            $parts = array_values(array_map('strval', (array) ($meta['parts'] ?? [])));
            $problems = [];
            $missingParts = false;
            $size = 0;
            foreach ($parts as $part) {
                $coveredZips[$part] = true;
                if (! in_array($part, $names, true)) {
                    $problems[] = 'تکه‌ی «'.$part.'» روی دیسک نیست.';
                    $missingParts = true;

                    continue;
                }
                $size += (int) $disk->size(self::DIRECTORY.'/'.$part);
            }

            $health = $this->readJson(self::DIRECTORY.'/'.$name.'.health.json');
            $status = $health['status'] ?? self::UNCHECKED;
            $problems = array_merge($problems, array_values(array_map('strval', (array) ($health['problems'] ?? []))));
            // تکه‌ی گم‌شده یعنی خراب، حتی اگر بررسی قبلی «سالم» نوشته باشد
            if ($missingParts) {
                $status = self::DAMAGED;
            }

            $sets[] = [
                'name' => $name,
                'size' => $size,
                'created_at' => CarbonImmutable::parse((string) ($meta['created_at'] ?? 'now'))->setTimezone((string) config('app.timezone')),
                'type' => (string) ($meta['type'] ?? 'full'),
                'legacy' => false,
                'parts' => $parts,
                'health' => (string) $status,
                'health_checked_at' => isset($health['checked_at']) ? CarbonImmutable::parse((string) $health['checked_at'])->setTimezone((string) config('app.timezone')) : null,
                'problems' => $problems,
                'counts' => array_map('intval', (array) ($meta['counts'] ?? [])),
                // نوع «تغییرات» (diff): نام کامل پایه‌اش؛ کپی بیرونی: نتیجه‌ی هر مقصد {ok, at, error}
                'base' => isset($meta['base']) ? (string) $meta['base'] : null,
                'offsite' => $this->readOffsite($name),
            ];
        }

        foreach ($files as $path) {
            $file = basename($path);
            if (! str_ends_with(strtolower($file), '.zip') || isset($coveredZips[$file])) {
                continue;
            }

            $sets[] = [
                'name' => $file,
                'size' => (int) $disk->size($path),
                'created_at' => CarbonImmutable::createFromTimestamp($disk->lastModified($path), (string) config('app.timezone')),
                'type' => 'legacy',
                'legacy' => true,
                'parts' => [$file],
                'health' => self::UNCHECKED,
                'health_checked_at' => null,
                'problems' => [],
                'counts' => [],
                'base' => null,
                'offsite' => [],
            ];
        }

        usort($sets, fn (array $a, array $b): int => [$b['created_at'], $b['name']] <=> [$a['created_at'], $a['name']]);

        return $sets;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_column($this->all(), 'name');
    }

    /** آیا این نام دقیقاً یکی از پشتیبان‌های موجود است؟ */
    public function exists(string $name): bool
    {
        return in_array($name, $this->names(), true);
    }

    /**
     * @return array<string, mixed>|null اطلاعات یک پشتیبان یا null
     */
    public function find(string $name): ?array
    {
        foreach ($this->all() as $set) {
            if ($set['name'] === $name) {
                return $set;
            }
        }

        return null;
    }

    /** مسیر کامل فایل (برای مجموعه: تکه‌ی اول) روی سرور؛ فقط برای نام تأییدشده */
    public function absolutePath(string $name): string
    {
        $set = $this->find($name);
        $file = $set !== null && $set['parts'] !== [] ? $set['parts'][0] : $name;

        return Storage::disk(self::DISK)->path(self::DIRECTORY.'/'.$file);
    }

    /** مسیر کامل یک تکه‌ی مشخص از یک مجموعه‌ی تأییدشده */
    public function partPath(string $name, string $part): string
    {
        return Storage::disk(self::DISK)->path(self::DIRECTORY.'/'.$part);
    }

    /** مسیر نسبی روی دیسک (برای دانلود) */
    public function diskPath(string $name): string
    {
        $set = $this->find($name);

        return self::DIRECTORY.'/'.($set !== null && $set['parts'] !== [] ? $set['parts'][0] : $name);
    }

    /**
     * فهرست کامل فایل‌های یک مجموعه (manifest)؛ برای پشتیبان قدیمی null.
     *
     * @return array<string, mixed>|null
     */
    public function manifest(string $name): ?array
    {
        $set = $this->find($name);
        if ($set === null || $set['legacy']) {
            return null;
        }

        return $this->readJson(self::DIRECTORY.'/'.$name.'.manifest.json');
    }

    /**
     * نتیجه‌ی بررسی سلامت را کنار پشتیبان ذخیره می‌کند.
     *
     * @param  list<string>  $problems
     */
    public function writeHealth(string $name, string $status, array $problems): void
    {
        Storage::disk(self::DISK)->put(self::DIRECTORY.'/'.$name.'.health.json', (string) json_encode([
            'status' => $status,
            'checked_at' => now()->toIso8601String(),
            'problems' => array_slice($problems, 0, 50),
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * همه‌ی فایل‌های یک مجموعه (تکه‌ها و فایل‌های جانبی) — برای پاک‌سازی نگهداری
     *
     * @return list<string>
     */
    public function filesOf(string $name): array
    {
        $set = $this->find($name);
        if ($set === null) {
            return [];
        }
        if ($set['legacy']) {
            return [self::DIRECTORY.'/'.$name];
        }

        $files = array_map(fn (string $part): string => self::DIRECTORY.'/'.$part, $set['parts']);
        foreach (['.meta.json', '.manifest.json', '.health.json', '.offsite.json'] as $suffix) {
            $files[] = self::DIRECTORY.'/'.$name.$suffix;
        }

        return array_values($files);
    }

    /**
     * نتیجه‌ی کپی بیرونی هر مقصد برای یک پشتیبان.
     *
     * @return array<string, array{ok: bool, at: string, error: string|null}>
     */
    private function readOffsite(string $name): array
    {
        $data = $this->readJson(self::DIRECTORY.'/'.$name.'.offsite.json');
        $result = [];

        foreach ((array) $data as $destination => $row) {
            if (is_array($row)) {
                $result[(string) $destination] = ['ok' => (bool) ($row['ok'] ?? false), 'at' => (string) ($row['at'] ?? ''), 'error' => isset($row['error']) ? (string) $row['error'] : null];
            }
        }

        return $result;
    }

    /** نتیجه‌ی کپی به یک مقصد را کنار پشتیبان ثبت می‌کند (فقط متن فارسی کوتاه، بدون جزئیات فنی) */
    public function recordOffsite(string $name, string $destination, bool $ok, ?string $error = null): void
    {
        $current = $this->readJson(self::DIRECTORY.'/'.$name.'.offsite.json') ?? [];
        $current[$destination] = ['ok' => $ok, 'at' => now()->toIso8601String(), 'error' => $error === null ? null : mb_substr($error, 0, 200)];

        Storage::disk(self::DISK)->put(self::DIRECTORY.'/'.$name.'.offsite.json', (string) json_encode($current, JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, mixed>|null */
    private function readJson(string $path): ?array
    {
        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($path)) {
            return null;
        }

        $decoded = json_decode((string) $disk->get($path), true);

        return is_array($decoded) ? $decoded : null;
    }
}
