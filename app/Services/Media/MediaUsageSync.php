<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Models\News;
use Illuminate\Support\Facades\DB;

/**
 * همگام‌سازی جدول media_news با تصویر اصلی و تصاویر داخل متن یک خبر.
 *
 * چرا جدول: پیدا کردن «کدام خبرها این تصویر را دارند» با جستجوی مسیر در متن JSON همه خبرها گران است.
 * این سرویس فقط هنگام ذخیره خبر (و دستور backfill) یک خبر را می‌خواند، پس هزینه به تعداد تصاویر همان خبر است.
 * فقط ردیف‌های «مشتق‌شده» این جدول به‌روز می‌شوند؛ هیچ رسانه، فایل یا خبری پاک نمی‌شود.
 */
class MediaUsageSync
{
    public const USAGE_FEATURED = 'featured';

    public const USAGE_BODY = 'body';

    public const USAGE_BOTH = 'both';

    /** پیشوند آدرس عمومی فایل‌ها در متن خبر (ContentSanitizer فقط همین را نگه می‌دارد) */
    private const PUBLIC_PREFIX = '/storage/';

    /** اندازه‌های ذخیره‌شده در sizes که ممکن است در متن به‌کار رفته باشند */
    private const SIZE_NAMES = ['thumb', 'small', 'medium', 'large'];

    /**
     * جدول استفاده یک خبر را با وضعیت فعلی خبر یکسان می‌کند (ایدمپوتنت).
     */
    public function sync(News $news): void
    {
        $desired = $this->usagesFor($news);

        DB::transaction(function () use ($news, $desired): void {
            $existing = DB::table('media_news')->where('news_id', $news->getKey())->pluck('usage', 'media_id');

            $obsolete = $existing->keys()->diff(array_keys($desired))->values()->all();
            if ($obsolete !== []) {
                DB::table('media_news')->where('news_id', $news->getKey())->whereIn('media_id', $obsolete)->delete();
            }

            $now = now();
            $changed = [];
            foreach ($desired as $mediaId => $usage) {
                if (($existing[$mediaId] ?? null) !== $usage) {
                    $changed[] = ['media_id' => $mediaId, 'news_id' => $news->getKey(), 'usage' => $usage, 'created_at' => $now, 'updated_at' => $now];
                }
            }

            if ($changed !== []) {
                DB::table('media_news')->upsert($changed, ['media_id', 'news_id'], ['usage', 'updated_at']);
            }
        });
    }

    /**
     * رسانه‌های استفاده‌شده در یک خبر: شناسه رسانه => featured|body|both
     *
     * @return array<int, string>
     */
    public function usagesFor(News $news): array
    {
        $usages = [];

        if ($news->featured_media_id !== null) {
            $usages[(int) $news->featured_media_id] = self::USAGE_FEATURED;
        }

        foreach ($this->bodyMediaIds($news) as $mediaId) {
            $usages[$mediaId] = isset($usages[$mediaId]) ? self::USAGE_BOTH : self::USAGE_BODY;
        }

        return $usages;
    }

    /**
     * شناسه رسانه‌هایی که با مسیرشان در متن خبر (همه زبان‌ها) آمده‌اند.
     *
     * @return list<int>
     */
    private function bodyMediaIds(News $news): array
    {
        $paths = [];

        foreach ($news->getTranslations('body') as $html) {
            foreach ($this->imagePaths((string) $html) as $path) {
                $paths[$path] = true;
            }
        }

        if ($paths === []) {
            return [];
        }

        $paths = array_keys($paths);

        // تصویر داخل متن اندازه medium است، ولی با هر اندازه‌ی ذخیره‌شده (یا مسیر اصلی) هم تطبیق می‌دهیم
        $ids = Media::query()
            ->where('disk', ImageProcessor::DISK)
            ->where(function ($query) use ($paths): void {
                $query->whereIn('path', $paths);

                foreach (self::SIZE_NAMES as $size) {
                    $query->orWhereIn("sizes->{$size}->path", $paths);
                    // خبرهای قدیمی به فایل‌های پیش از تبدیل گروهی تصاویر اشاره می‌کنند
                    $query->orWhereIn('sizes->'.ImageProcessor::LEGACY."->{$size}->path", $paths);
                }
            })
            ->pluck('id');

        return array_values($ids->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * مسیرهای فایل (بدون /storage/) از تگ‌های img متن پاک‌سازی‌شده.
     * چرا regex و نه DOM: متن قبلاً با ContentSanitizer پاک شده و src همیشه با نقل‌قول دوتایی نوشته می‌شود؛
     * پارس کامل DOM برای هر ذخیره خبر هزینه‌ای بی‌دلیل است.
     *
     * @return list<string>
     */
    private function imagePaths(string $html): array
    {
        if ($html === '' || stripos($html, '<img') === false) {
            return [];
        }

        preg_match_all('/<img\b[^>]*?\bsrc="([^"]+)"/i', $html, $matches);

        $paths = [];
        foreach ($matches[1] as $src) {
            $src = html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (str_starts_with($src, self::PUBLIC_PREFIX)) {
                $paths[] = rawurldecode(substr($src, strlen(self::PUBLIC_PREFIX)));
            }
        }

        return $paths;
    }
}
