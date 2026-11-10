<?php

namespace App\Services\News;

use App\Models\Category;
use App\Models\News;
use App\Models\Revision;
use App\Models\Tag;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use App\Support\Slug;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * بازگردانی یک نسخه قدیمی خبر.
 *
 * فقط «محتوا» برمی‌گردد: متن‌های دوزبانه (تیتر، لید، متن، نامک، سئو)، دسته و برچسب‌ها.
 * وضعیت انتشار، تاریخ انتشار، تصویر اصلی، فوری بودن، نویسنده و دلیل رد عمداً دست نمی‌خورند
 * (بازگردانی متن نباید خبر منتشرشده را به پیش‌نویس ببرد یا تصویر را عوض کند).
 * خود بازگردانی هم یک ذخیره‌ی عادی است: نسخه‌ی جدید ثبت می‌شود و هیچ نسخه‌ای پاک نمی‌شود.
 */
class RevisionRestorer
{
    /** نام رویداد لاگ فعالیت */
    public const LOG_EVENT = 'restored_revision';

    public function __construct(
        private readonly NewsFormData $formData,
        private readonly RevisionRecorder $recorder,
        private readonly SiteCache $cache,
    ) {}

    /**
     * آیا این نسخه برچسب‌ها را ثبت کرده است؟ (نسخه‌های قدیمی‌تر از این قابلیت نه)
     */
    public static function hasTags(Revision $revision): bool
    {
        return is_array($revision->data[RevisionRecorder::TAGS_KEY] ?? null);
    }

    /**
     * @return list<string> هشدارهای فارسی (مثلاً دسته غیرفعال، نامک اشغال)
     *
     * @throws AdminActionException
     */
    public function restore(Revision $revision, User $actor): array
    {
        $news = News::query()->find($revision->news_id);

        if ($news === null || ! Gate::forUser($actor)->allows('restoreRevision', $news)) {
            throw new AdminActionException('شما اجازه بازگردانی این نسخه را ندارید.');
        }

        $warnings = [];

        DB::transaction(function () use ($revision, $actor, &$warnings): void {
            // قفل خبر: هم‌زمان با ویرایش دبیر دیگر روی هم نمی‌نویسند
            $news = News::query()->lockForUpdate()->findOrFail($revision->news_id);
            $data = $revision->data;

            $texts = $this->textsFrom($data);
            $texts['slug'] = $this->resolveSlugs($texts, $news, $warnings);

            if (! isset($texts['title']['fa'])) {
                throw new AdminActionException('این نسخه تیتر فارسی ندارد و بازگردانی نمی‌شود.');
            }

            $this->formData->applyTexts($news, $texts);
            $this->restoreCategory($news, $data['category_id'] ?? null, $warnings);

            $news->save();

            $tagsRestored = $this->restoreTags($news, $data, $warnings);

            // برچسب‌ها بعد از ذخیره عوض شده‌اند؛ نسخه‌ی همین بازگردانی با برچسب‌ها تکمیل می‌شود
            $this->recorder->syncTags($news);

            activity(News::LOG_NAME)
                ->performedOn($news)
                ->causedBy($actor)
                ->event(self::LOG_EVENT)
                ->withProperties([
                    'source_revision_id' => $revision->getKey(),
                    'tags_restored' => $tagsRestored,
                    'warnings' => $warnings,
                ])
                ->log('بازگردانی نسخه شماره '.$revision->getKey());
        });

        // برچسب‌ها با کوئری مستقیم عوض شده‌اند (بدون رویداد مدل)
        $this->cache->forgetNews((int) $revision->news_id);

        return $warnings;
    }

    /**
     * فقط فیلدهای متنی شناخته‌شده از عکس نسخه.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, mixed>>
     */
    private function textsFrom(array $data): array
    {
        $texts = [];

        foreach (NewsFormData::TRANSLATED_FIELDS as $field) {
            // نسخه‌ی قدیمی بدون روتیتر نباید روتیتر فعلی را پاک کند
            if ($field === 'kicker' && ! array_key_exists('kicker', $data)) {
                continue;
            }
            $value = $data[$field] ?? [];
            $texts[$field] = is_array($value) ? $value : [];
        }

        return $texts;
    }

    /**
     * نامک نسخه قدیمی اگر اکنون در خبر دیگری (یا حتی حذف‌شده) استفاده شده باشد پسوند عددی می‌گیرد.
     * چرا پسوند و نه خطا: بازگردانی متن مهم‌تر از نامک است و دبیر بعداً می‌تواند نامک را ویرایش کند.
     *
     * @param  array<string, array<string, mixed>>  $texts
     * @param  list<string>  $warnings
     * @return array<string, string>
     */
    private function resolveSlugs(array $texts, News $news, array &$warnings): array
    {
        $slugs = [];

        foreach (['fa', 'en'] as $locale) {
            $raw = $texts['slug'][$locale] ?? null;
            $slug = is_string($raw) ? ($locale === 'fa' ? Slug::persian($raw) : Slug::english($raw)) : '';

            if ($slug === '') {
                continue;
            }

            $exists = fn (string $candidate): bool => NewsFormData::slugExists($locale, $candidate, (int) $news->getKey());
            $unique = Slug::unique($slug, $exists);

            if ($unique !== $slug) {
                $warnings[] = 'نامک «'.$slug.'» اکنون برای خبر دیگری است؛ نامک «'.$unique.'» ثبت شد.';
            }

            $slugs[$locale] = $unique;
        }

        return $slugs;
    }

    /**
     * دسته‌ی نسخه قدیمی فقط اگر هنوز در سایت قابل استفاده باشد برمی‌گردد؛ وگرنه دسته‌ی فعلی می‌ماند.
     *
     * @param  list<string>  $warnings
     */
    private function restoreCategory(News $news, mixed $categoryId, array &$warnings): void
    {
        if (! is_numeric($categoryId) || (int) $categoryId === $news->category_id) {
            return;
        }

        $usable = Category::query()->publiclyVisible()->whereKey((int) $categoryId)->exists();

        if ($usable) {
            $news->category_id = (int) $categoryId;

            return;
        }

        $warnings[] = 'دسته‌ی این نسخه دیگر وجود ندارد یا غیرفعال است؛ دسته‌ی فعلی خبر حفظ شد.';
    }

    /**
     * برچسب‌های ثبت‌شده در نسخه جایگزین برچسب‌های فعلی می‌شوند (فقط برچسب‌های موجود).
     * نسخه‌های قدیمی برچسب نداشتند؛ در آن‌ها برچسب‌های فعلی دست‌نخورده می‌مانند.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $warnings
     */
    private function restoreTags(News $news, array $data, array &$warnings): bool
    {
        $stored = $data[RevisionRecorder::TAGS_KEY] ?? null;

        if (! is_array($stored)) {
            $warnings[] = 'برچسب‌ها در این نسخه ثبت نشده بود؛ برچسب‌های فعلی خبر تغییر نکرد.';

            return false;
        }

        $wanted = array_values(array_unique(array_map('intval', $stored)));
        $existing = Tag::query()->whereKey($wanted)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        $missing = count($wanted) - count($existing);
        if ($missing > 0) {
            $warnings[] = $missing.' برچسب این نسخه دیگر وجود ندارد و برنگشت.';
        }

        $news->tags()->sync($existing);

        return true;
    }
}
