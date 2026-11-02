<?php

namespace App\Services\News;

use App\Models\News;
use App\Models\Revision;
use Illuminate\Support\Facades\Auth;

/**
 * ثبت نسخه تاریخچه خبر در جدول revisions.
 * چرا بدون داده حساس: فقط فیلدهای قابل ویرایش و وضعیت ذخیره می‌شود (نه source_url، شمارنده بازدید یا کلیدهای داخلی).
 * نسخه تکراری ثبت نمی‌شود تا ذخیره‌های بی‌تغییر جدول را پر نکنند.
 */
class RevisionRecorder
{
    /** کلید فهرست فیلدهای تغییرکرده نسبت به نسخه قبل، کنار خود داده */
    public const CHANGED_KEY = '_changed';

    /** فیلدهای چندزبانه که به‌صورت {fa, en} ذخیره می‌شوند */
    private const TRANSLATED_FIELDS = ['title', 'lead', 'body', 'slug', 'seo_title', 'seo_description'];

    /** @return Revision|null نسخه تازه، یا null اگر چیزی نسبت به نسخه قبل تغییر نکرده بود */
    public function record(News $news): ?Revision
    {
        $snapshot = $this->snapshot($news);

        /** @var array<string, mixed>|null $previous */
        $previous = Revision::query()
            ->where('news_id', $news->getKey())
            ->latest('id')
            ->value('data');

        if ($previous !== null) {
            unset($previous[self::CHANGED_KEY]);
            // MySQL ستون JSON را با ترتیب کلید دلخواه برمی‌گرداند؛ مقایسه باید به ترتیب وابسته نباشد
            $previous = self::canonical($previous);
        }

        $current = self::canonical($snapshot);

        if ($previous === $current) {
            return null;
        }

        $changed = $previous === null
            ? []
            : array_keys(array_filter(
                $current,
                fn (mixed $value, string $field): bool => ($previous[$field] ?? null) !== $value,
                ARRAY_FILTER_USE_BOTH,
            ));

        $userId = Auth::id();

        return Revision::create([
            'news_id' => $news->getKey(),
            'user_id' => $userId === null ? null : (int) $userId,
            'data' => $snapshot + [self::CHANGED_KEY => $changed],
        ]);
    }

    /**
     * مرتب‌سازی بازگشتی کلیدها برای مقایسه مستقل از ترتیب.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function canonical(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::canonical($value);
            }
        }
        ksort($data);

        return $data;
    }

    /**
     * عکس فعلی فیلدهای قابل ویرایش؛ ترتیب کلیدها ثابت است تا مقایسه دقیق باشد.
     *
     * @return array<string, mixed>
     */
    public function snapshot(News $news): array
    {
        $data = [];

        foreach (self::TRANSLATED_FIELDS as $field) {
            $translations = $news->getTranslations($field);
            ksort($translations);
            $data[$field] = $translations;
        }

        return $data + [
            'type' => $news->type->value,
            'status' => $news->status->value,
            'reject_reason' => $news->reject_reason,
            'is_breaking' => $news->is_breaking,
            'category_id' => $news->category_id,
            'author_id' => $news->author_id,
            'featured_media_id' => $news->featured_media_id,
            'published_at' => $news->published_at?->toIso8601String(),
        ];
    }
}
