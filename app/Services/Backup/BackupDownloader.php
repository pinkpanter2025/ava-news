<?php

namespace App\Services\Backup;

use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * دانلود جریانی پشتیبان — رفع خطای ۵۰۲ برای تکه‌های بزرگ.
 *
 * چرایی: پاسخ دانلود بزرگ از PHP-FPM و بافرهای وب‌سرور می‌گذرد؛ استریم تکه‌ای،
 * هدر ضدبافر و پشتیبانی Range از پایان زودهنگام درخواست جلوگیری می‌کنند.
 */
class BackupDownloader
{
    private const CHUNK_BYTES = 1024 * 1024;

    /**
     * پاسخ دانلود یک تکه؛ در صورت پیکربندی، nginx فایل کامل را مستقیم می‌فرستد.
     */
    public function response(Request $request, string $name, string $part = ''): Response
    {
        [$file, $path, $size, $bounds] = $this->prepare($request, $name, $part);
        $headers = $this->headers($file, $size, $bounds);
        $xaccel = rtrim((string) config('ava-backup.xaccel_prefix', ''), '/');

        if ($xaccel !== '' && $bounds === [0, $size - 1]) {
            abort_unless(str_starts_with($xaccel, '/') && ! str_starts_with($xaccel, '//') && ! str_contains($xaccel, '..'), 500);

            return response('', 200, $headers + ['X-Accel-Redirect' => $xaccel.'/'.$path]);
        }

        return $this->stream($path, $size, $bounds !== [0, $size - 1], $file);
    }

    /**
     * پاسخ stream برای مسیر مستقیم و اکشن Livewire.
     */
    public function stream(string $path, int $size, bool $partial, ?string $file = null): StreamedResponse
    {
        $bounds = $this->rangeBounds(request(), $size);
        $partial = $bounds !== [0, $size - 1];
        $headers = $this->headers($file ?? basename($path), $size, $bounds);

        if ($partial) {
            $headers['Content-Range'] = 'bytes '.$bounds[0].'-'.$bounds[1].'/'.$size;
        }

        return response()->stream(function () use ($path, $bounds): void {
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }

            @ini_set('zlib.output_compression', '0');
            if (! app()->runningUnitTests()) {
                while (ob_get_level() > 0) {
                    @ob_end_flush();
                }
            }

            $stream = Storage::disk(BackupCatalog::DISK)->readStream($path);
            if (! is_resource($stream)) {
                throw new RuntimeException('Backup download stream could not be opened.');
            }

            try {
                $skipped = 0;
                while ($skipped < $bounds[0]) {
                    $chunk = fread($stream, max(1, min(self::CHUNK_BYTES, $bounds[0] - $skipped)));
                    if ($chunk === false || $chunk === '') {
                        throw new RuntimeException('Backup download stream ended before the requested range.');
                    }
                    $skipped += strlen($chunk);
                }

                $remaining = $bounds[1] - $bounds[0] + 1;
                while ($remaining > 0) {
                    $chunk = fread($stream, max(1, min(self::CHUNK_BYTES, $remaining)));
                    if ($chunk === false || $chunk === '') {
                        throw new RuntimeException('Backup download stream ended unexpectedly.');
                    }

                    echo $chunk;
                    flush();
                    $remaining -= strlen($chunk);
                }
            } finally {
                fclose($stream);
            }
        }, $partial ? 206 : 200, $headers);
    }

    /**
     * @return array{0: string, 1: string, 2: int, 3: array{0: int, 1: int}}
     */
    private function prepare(Request $request, string $name, string $part): array
    {
        $catalog = app(BackupCatalog::class);
        $set = $catalog->find($name);
        abort_if($set === null, 404);

        $file = $part !== '' ? $part : basename($catalog->diskPath($name));
        abort_unless(
            basename($file) === $file
                && str_ends_with(strtolower($file), '.zip')
                && in_array($file, $set['parts'], true),
            404,
        );

        $disk = Storage::disk(BackupCatalog::DISK);
        $path = BackupCatalog::DIRECTORY.'/'.$file;
        abort_unless($disk->exists($path), 404);
        $size = (int) $disk->size($path);
        $bounds = $this->rangeBounds($request, $size);

        activity('backups')
            ->causedBy(Filament::auth()->user())
            ->event('backup_downloaded')
            ->withProperties(['backup' => $name, 'part' => $file])
            ->log('دانلود پشتیبان');

        return [$file, $path, $size, $bounds];
    }

    /**
     * @param  array{0: int, 1: int}  $bounds
     * @return array<string, string>
     */
    private function headers(string $file, int $size, array $bounds): array
    {
        return [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) max(0, $bounds[1] - $bounds[0] + 1),
            'Content-Disposition' => 'attachment; filename="'.$file.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
            'X-Accel-Buffering' => 'no',
        ];
    }

    /**
     * یک بازه‌ی بایتی یا کل فایل؛ Range نامعتبر مطابق نیاز مرورگر به دانلود کامل برمی‌گردد.
     *
     * @return array{0: int, 1: int}
     */
    private function rangeBounds(Request $request, int $size): array
    {
        $header = trim((string) $request->header('Range', ''));
        if ($size < 1 || preg_match('/^bytes=(\d*)-(\d*)$/i', $header, $matches) !== 1 || ($matches[1] === '' && $matches[2] === '')) {
            return [0, $size - 1];
        }

        $from = $matches[1] !== '' ? (int) $matches[1] : max(0, $size - (int) $matches[2]);
        $to = $matches[2] !== '' ? min((int) $matches[2], $size - 1) : $size - 1;
        if ($from > $to || $from >= $size) {
            abort(416);
        }

        return [$from, $to];
    }
}
