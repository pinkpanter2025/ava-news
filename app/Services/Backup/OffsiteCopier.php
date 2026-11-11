<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use RuntimeException;
use Throwable;

/**
 * کپی پشتیبان روی مقصدهای بیرونی (S3، FTP، SFTP) با نگهداری جدا از نگهداری محلی.
 * روشن/خاموش هر مقصد، مسیر، مدت نگهداری و «کپی این نوع پشتیبان به این مقصد» از تنظیم پنل (BackupSchedule) می‌آید.
 * نتیجه‌ی هر مقصد کنار پشتیبان ثبت می‌شود (BackupCatalog::recordOffsite) و در فهرست پشتیبان‌ها دیده می‌شود.
 * خطای یک مقصد پشتیبان محلی و بقیه‌ی مقصدها را خراب نمی‌کند؛ فقط در لاگ و در وضعیت همان مقصد می‌ماند.
 */
class OffsiteCopier
{
    /** نام پشتیبان‌هایی که روی مقصد پاک‌سازی می‌شوند (ایمنی هرگز کپی نمی‌شود) */
    private const NAME_PATTERN = '/^(ava-news-(full|db|diff)-\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2})\./';

    /** فایل جانبی نتیجه‌ی کپی؛ فقط محلی است و به مقصد نمی‌رود */
    private const LOCAL_ONLY_SUFFIX = '.offsite.json';

    /** آیا دست‌کم یک مقصد روشن است؟ */
    public function enabled(): bool
    {
        foreach (app(BackupSchedule::class)->destinations() as $destination) {
            if ($destination['enabled']) {
                return true;
            }
        }

        return false;
    }

    /**
     * پکیج لازم هر مقصد نصب است؟
     *
     * @return array<string, bool> کلید = مقصد
     */
    public static function driversInstalled(): array
    {
        return ['s3' => class_exists(AwsS3V3Adapter::class), 'ftp' => class_exists(FtpAdapter::class), 'sftp' => class_exists(SftpAdapter::class)];
    }

    /** @return bool true اگر هیچ مقصدی لازم نبود یا کپی به همه‌ی مقصدهای لازم کامل شد */
    public function copy(string $name): bool
    {
        $catalog = app(BackupCatalog::class);
        $set = $catalog->find($name);
        if ($set === null || $set['legacy'] || ! in_array($set['type'], BackupSchedule::TYPES, true)) {
            return true;
        }

        $allOk = true;

        foreach (app(BackupSchedule::class)->targetsFor((string) $set['type']) as $destination) {
            try {
                $disk = $this->diskFor($destination);
                $base = $this->base($destination);

                foreach ($catalog->filesOf($name) as $path) {
                    if (str_ends_with($path, self::LOCAL_ONLY_SUFFIX)) {
                        continue;
                    }

                    $stream = Storage::disk(BackupCatalog::DISK)->readStream($path);
                    if ($stream === null || ! $disk->writeStream($this->join($base, basename($path)), $stream)) {
                        throw new RuntimeException('نوشتن «'.basename($path).'» روی مقصد ممکن نشد.');
                    }
                    is_resource($stream) && fclose($stream);
                }

                $catalog->recordOffsite($name, $destination, true);
                $this->prune(destination: $destination);
            } catch (Throwable $exception) {
                $allOk = false;
                report($exception);
                Log::warning('Offsite backup copy failed', ['backup' => $name, 'destination' => $destination]);
                $catalog->recordOffsite($name, $destination, false, $exception instanceof RuntimeException ? $exception->getMessage() : 'کپی به این مقصد ناموفق بود.');
            }
        }

        return $allOk;
    }

    /**
     * «تست اتصال» یک مقصد: یک فایل کوچک می‌نویسد، می‌خواند و پاک می‌کند.
     *
     * @return array{ok: bool, error: string|null}
     */
    public function test(string $destination): array
    {
        if ($destination === 'sftp') {
            $result = app(SftpDestination::class)->test();

            return ['ok' => $result['ok'], 'error' => $result['error']];
        }

        try {
            $disk = $this->diskFor($destination);
            $probe = $this->join($this->base($destination), 'ava-connection-test-'.bin2hex(random_bytes(4)).'.txt');
            $disk->put($probe, 'ok');
            $read = (string) $disk->get($probe);
            $disk->delete($probe);

            return $read === 'ok' ? ['ok' => true, 'error' => null] : ['ok' => false, 'error' => 'فایل آزمایشی درست خوانده نشد.'];
        } catch (Throwable $exception) {
            report($exception);

            return ['ok' => false, 'error' => 'اتصال یا نوشتن روی مقصد ناموفق بود (پکیج، env و دسترسی را بررسی کنید).'];
        }
    }

    /**
     * نگهداری روی مقصد (جدا از محلی). «کامل» و «تغییرات» یک زنجیره‌اند: کامل‌ها طبق تعداد یا روز نگه داشته می‌شوند و با پاک شدن
     * یک کامل، همه‌ی تغییراتش هم پاک می‌شود؛ تغییراتِ بی‌پایه هم پاک می‌شود. «فقط دیتابیس» جدا و طبق همان قاعده است.
     * جدیدترین هر نوع همیشه می‌ماند؛ فایل‌های غیرپشتیبان دست نمی‌خورند.
     *
     * @return list<string> نام مجموعه‌های پاک‌شده (یا در dry-run: آنهایی که پاک می‌شدند)
     */
    public function prune(bool $dryRun = false, ?string $destination = null): array
    {
        $deleted = [];

        foreach (app(BackupSchedule::class)->destinations() as $name => $settings) {
            if (! $settings['enabled'] || ($destination !== null && $destination !== $name)) {
                continue;
            }

            $disk = $this->diskFor($name);

            /** @var array<string, array<string, list<string>>> $sets نوع ← نام مجموعه ← فایل‌ها */
            $sets = [];
            foreach ($disk->files($this->base($name)) as $path) {
                if (preg_match(self::NAME_PATTERN, basename($path), $match) === 1) {
                    $sets[$match[2]][$match[1]][] = $path;
                }
            }

            $remove = [];
            foreach (['db', 'full'] as $type) {
                $names = $this->newestFirst(array_keys($sets[$type] ?? []));
                foreach ($this->excess($names, $settings) as $victim) {
                    $remove[] = $victim;
                }
            }

            // تغییراتِ یک کامل پاک‌شده (یا بی‌پایه) با همان کامل پاک می‌شود
            foreach (array_keys($sets['diff'] ?? []) as $diff) {
                $parent = $this->baseOf($disk, $sets['diff'][$diff]);
                if ($parent === null || in_array($parent, $remove, true) || ! isset($sets['full'][$parent])) {
                    $remove[] = $diff;
                }
            }

            foreach (array_unique($remove) as $victim) {
                $type = preg_match('/^ava-news-(full|db|diff)-/', $victim, $m) === 1 ? $m[1] : 'db';
                $deleted[] = $victim;
                $dryRun || $disk->delete($sets[$type][$victim] ?? []);
            }
        }

        return $deleted;
    }

    /**
     * @param  list<string>  $names  جدیدترین اول
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private function excess(array $names, array $settings): array
    {
        return $settings['keep_mode'] === BackupSchedule::KEEP_DAYS
            ? array_values(array_filter(array_slice($names, 1), fn (string $name): bool => $this->createdAt($name)->lt(now()->subDays((int) $settings['keep_days']))))
            : array_slice($names, max(1, (int) $settings['keep_count']));
    }

    /**
     * نام کامل پایه‌ی یک «تغییرات» روی مقصد (از meta همان تغییرات)
     *
     * @param  list<string>  $files
     */
    private function baseOf(Filesystem $disk, array $files): ?string
    {
        foreach ($files as $path) {
            if (str_ends_with($path, '.meta.json')) {
                $meta = json_decode((string) $disk->get($path), true);

                return is_array($meta) && is_string($meta['base'] ?? null) ? $meta['base'] : null;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function newestFirst(array $names): array
    {
        // نام شامل تاریخ است؛ مرتب‌سازی معکوس = جدیدترین اول
        rsort($names);

        return $names;
    }

    /** دیسک مقصد: S3 و FTP از config/filesystems.php (اتصال env)، SFTP با اثرانگشت و رمزنگاری خودش */
    private function diskFor(string $destination): Filesystem
    {
        return $destination === 'sftp' ? app(SftpDestination::class)->disk() : Storage::disk($destination);
    }

    /** پوشه‌ی مقصد؛ برای SFTP ریشه‌ی دیسک همان مسیر است */
    private function base(string $destination): string
    {
        return $destination === 'sftp' ? '' : (string) app(BackupSchedule::class)->destination($destination)['path'];
    }

    private function join(string $base, string $file): string
    {
        return $base === '' ? $file : rtrim($base, '/').'/'.$file;
    }

    private function createdAt(string $name): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d-H-i-s', (string) preg_replace('/^ava-news-(?:full|db|diff)-/', '', $name)) ?: CarbonImmutable::now();
    }
}
