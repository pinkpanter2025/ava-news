<?php

namespace App\Services\News;

use App\Models\News;
use App\Models\Revision;
use App\Services\Seo\NewsSeoScorer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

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
    private const TRANSLATED_FIELDS = ['title', 'kicker', 'lead', 'body', 'slug', 'seo_title', 'seo_description'];

    /** کلید شناسه برچسب‌ها در عکس نسخه؛ نسخه‌های قدیمی این کلید را ندارند */
    public const TAGS_KEY = 'tag_ids';

    /**
     * نسخه‌ای که در همین پردازش برای هر نمونه مدل ساخته شد.
     * چرا WeakMap: برچسب‌ها بعد از ذخیره خبر (در مرحله ذخیره روابط فرم) ثبت می‌شوند؛ همان نسخه باید تکمیل شود
     * نه اینکه برای یک ذخیره دو نسخه ساخته شود. کلید خود نمونه مدل است، پس نمونه‌های بی‌ربط یا فرایند قبلی قاطی نمی‌شوند.
     *
     * @var \WeakMap<News, Revision>
     */
    private \WeakMap $recordedFor;

    public function __construct()
    {
        $this->recordedFor = new \WeakMap;
    }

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
            // نسخه قدیمی برچسب‌ها را ثبت نکرده بود؛ نبودنش «تغییر برچسب» حساب نمی‌شود
            // همین‌طور نسخه‌های قدیمی بدون روتیتر
            foreach ([self::TAGS_KEY, 'kicker'] as $laterKey) {
                if (! array_key_exists($laterKey, $previous)) {
                    $previous[$laterKey] = $snapshot[$laterKey];
                }
            }
            // MySQL ستون JSON را با ترتیب کلید دلخواه برمی‌گرداند؛ مقایسه باید به ترتیب وابسته نباشد
            $previous = self::canonical($previous);
        }

        $current = self::canonical($snapshot);

        if ($previous === $current) {
            // این ذخیره نسخه‌ای نساخت؛ نسخه‌ی قدیمی‌تر همین نمونه نباید بعداً با برچسب‌ها تکمیل شود
            unset($this->recordedFor[$news]);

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

        $revision = Revision::create([
            'news_id' => $news->getKey(),
            'user_id' => $userId === null ? null : (int) $userId,
            'data' => $snapshot + [self::CHANGED_KEY => $changed],
        ]);

        $this->recordedFor[$news] = $revision;

        return $revision;
    }

    /**
     * ثبت برچسب‌های خبر بعد از همگام‌سازی آن‌ها (فرم پنل برچسب‌ها را بعد از ذخیره خود خبر می‌نویسد).
     * اگر برای همین نمونه خبر در همین ذخیره نسخه‌ای ساخته شده، همان تکمیل می‌شود؛ وگرنه (فقط برچسب عوض شده)
     * نسخه تازه‌ای با «تغییر: برچسب‌ها» ساخته می‌شود.
     */
    public function syncTags(News $news): void
    {
        // شمارش برچسب در امتیاز سئو است؛ برچسب‌ها همین الان همگام شده‌اند
        app(NewsSeoScorer::class)->refresh($news);

        $revision = $this->recordedFor[$news] ?? null;
        // یک‌بار مصرف: همین تکمیل برای این ذخیره است
        unset($this->recordedFor[$news]);

        if ($revision === null) {
            $this->record($news);

            return;
        }

        $tagIds = $this->tagIds($news);
        $data = $revision->data;

        if (($data[self::TAGS_KEY] ?? null) === $tagIds) {
            return;
        }

        $data[self::TAGS_KEY] = $tagIds;
        $data[self::CHANGED_KEY] = $this->changedFieldsWithTags($revision, $data, $tagIds);

        $revision->data = $data;
        $revision->save();
    }

    /**
     * فهرست فیلدهای تغییرکرده‌ی یک نسخه، بعد از تعیین برچسب‌هایش.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $tagIds
     * @return list<string>
     */
    private function changedFieldsWithTags(Revision $revision, array $data, array $tagIds): array
    {
        $changed = array_values(array_filter(
            is_array($data[self::CHANGED_KEY] ?? null) ? $data[self::CHANGED_KEY] : [],
            fn (mixed $field): bool => is_string($field) && $field !== self::TAGS_KEY,
        ));

        /** @var array<string, mixed>|null $previous */
        $previous = Revision::query()
            ->where('news_id', $revision->news_id)
            ->where('id', '<', $revision->getKey())
            ->latest('id')
            ->value('data');

        // نسخه اول «ایجاد» است و فهرست تغییر ندارد؛ نسخه‌ی قبلِ بدون برچسب هم تغییر حساب نمی‌شود
        if ($previous !== null && array_key_exists(self::TAGS_KEY, $previous) && $previous[self::TAGS_KEY] !== $tagIds) {
            $changed[] = self::TAGS_KEY;
        }

        return $changed;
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
            self::TAGS_KEY => $this->tagIds($news),
        ];
    }

    /**
     * شناسه برچسب‌های خبر، مرتب‌شده (یک کوئری ساده روی جدول واسط).
     *
     * @return list<int>
     */
    private function tagIds(News $news): array
    {
        if (! $news->exists) {
            return [];
        }

        $ids = DB::table('news_tag')
            ->where('news_id', $news->getKey())
            ->orderBy('tag_id')
            ->pluck('tag_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values($ids);
    }
}
