<?php

namespace App\Services\Backup;

use App\Jobs\RegenerateMediaImagesJob;
use App\Models\Media;
use App\Models\News;
use App\Services\Cache\PageCache;
use App\Services\Cache\SiteCache;
use App\Services\Media\ImageProcessor;
use App\Services\System\CacheMaintenance;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * کارهای بعد از بازگردانی: لینک storage، پاک کردن کش، ایندکس جستجو، نقشه‌ی سایت، ساخت نسخه‌های گم‌شده‌ی WebP.
 * کلاس جدا تا تست‌ها جایگزینش کنند و Artisan و صف واقعی اجرا نشود. هر کار جدا try/catch دارد:
 * خرابی یکی (مثلاً Meilisearch خاموش) بازگردانی را خراب نمی‌کند و در گزارش می‌آید.
 */
class PostRestoreTasks
{
    /**
     * همه‌ی کارها را اجرا می‌کند.
     *
     * @return array<string, string> کار ← «ok» یا پیام خطا
     */
    public function run(): array
    {
        $result = [];
        foreach (['storage_link' => fn () => $this->linkStorage(), 'cache' => fn () => $this->clearCaches(), 'search_index' => fn () => $this->reindexSearch(), 'sitemap' => fn () => $this->refreshSitemap()] as $task => $callback) {
            try {
                $callback();
                $result[$task] = 'ok';
            } catch (Throwable $exception) {
                report($exception);
                $result[$task] = 'failed: '.class_basename($exception);
            }
        }

        return $result;
    }

    public function linkStorage(): void
    {
        if (! is_link(public_path('storage')) && ! is_dir(public_path('storage'))) {
            Artisan::call('storage:link');
        }
    }

    public function clearCaches(): void
    {
        app(CacheMaintenance::class)->clearApplicationCache();
        PageCache::flush();
    }

    public function reindexSearch(): void
    {
        Artisan::call('scout:import', ['model' => News::class]);
    }

    /** نقشه‌ی سایت و فید با نسخه‌ی کش گروه‌ها ساخته می‌شوند؛ با پاک شدن نسخه‌ها، درخواست بعدی دوباره می‌سازدشان */
    public function refreshSitemap(): void
    {
        app(SiteCache::class)->forgetAll();
    }

    /**
     * تصویری که هر کدام از نسخه‌های ثبت‌شده‌اش روی دیسک نیست ولی نسخه‌ای برای ساخت دوباره دارد، در صف می‌رود.
     *
     * @return int شمار کارهای صف‌شده
     */
    public function queueMissingImageVersions(string $publicRoot): int
    {
        $queued = 0;

        Media::query()->where('disk', ImageProcessor::DISK)->where('mime', 'image/webp')->orderBy('id')->each(function (Media $media) use ($publicRoot, &$queued): void {
            $paths = [$media->path];
            foreach ((array) $media->sizes as $key => $version) {
                if ($key !== 'legacy' && isset($version['path'])) {
                    $paths[] = (string) $version['path'];
                }
            }

            $existing = array_filter($paths, fn (string $path): bool => is_file($publicRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path)));
            // هیچ نسخه‌ای نمانده = منبعی برای ساخت نیست (در گزارش «تصویر پیدا نشد» می‌آید)
            if ($existing !== [] && count($existing) < count(array_unique($paths))) {
                RegenerateMediaImagesJob::dispatch($media->id);
                $queued++;
            }
        }, 200);

        return $queued;
    }
}
