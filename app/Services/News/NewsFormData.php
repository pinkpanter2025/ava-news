<?php

namespace App\Services\News;

use App\Enums\NewsStatus;
use App\Enums\NewsType;
use App\Models\Category;
use App\Models\Media;
use App\Models\News;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\Media\ImageProcessor;
use App\Support\Slug;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * تبدیل داده فرم خبر به رکورد، با اجبار قواعد سمت سرور.
 *
 * چرا اینجا و نه فقط در فرم: فیلد پنهان یا غیرفعال فقط رابط کاربری را محدود می‌کند؛
 * این کلاس هر چیزی را که کاربر اجازه‌اش را ندارد (وضعیت، فوری بودن، نویسنده، تاریخ انتشار) دور می‌ریزد،
 * حتی اگر درخواست Livewire دستکاری شده باشد.
 * وضعیت خبر هرگز از فرم نمی‌آید و فقط با NewsWorkflow عوض می‌شود.
 */
class NewsFormData
{
    /** فیلدهای دوزبانه خبر */
    public const TRANSLATED_FIELDS = ['title', 'lead', 'body', 'slug', 'seo_title', 'seo_description'];

    /** فیلدهای انگلیسی که فقط وقتی معنا دارند که تیتر انگلیسی وجود داشته باشد */
    private const LOCALES = ['fa', 'en'];

    /**
     * ساخت یا به‌روزرسانی خبر از داده فرم.
     *
     * @param  array<string, mixed>  $data  خروجی فرم Filament
     */
    public function save(?News $record, array $data, User $actor): News
    {
        $gate = Gate::forUser($actor);
        $record === null ? $gate->authorize('create', News::class) : $gate->authorize('update', $record);

        $news = $record ?? new News;
        $managesAll = NewsPolicy::managesAll($actor);

        return DB::transaction(function () use ($news, $data, $actor, $managesAll): News {
            $this->fillTranslations($news, $data);

            $news->type = NewsType::tryFrom((string) ($data['type'] ?? '')) ?? $news->type ?? NewsType::Text;
            $news->category_id = $this->resolveCategoryId($data['category_id'] ?? null, $news);
            $news->featured_media_id = $this->resolveFeaturedMedia($data, $news, $actor)?->getKey();

            if (! $news->exists) {
                // خبر تازه همیشه پیش‌نویس است؛ تغییر وضعیت فقط از NewsWorkflow
                $news->status = NewsStatus::Draft;
                $news->author_id = $actor->getKey();
            }

            if ($managesAll) {
                $news->is_breaking = (bool) ($data['is_breaking'] ?? false);
                $news->published_at = filled($data['published_at'] ?? null) ? $data['published_at'] : null;
                $news->author_id = $this->resolveAuthorId($data['author_id'] ?? null, $news, $actor);
            }

            $news->save();

            return $news;
        });
    }

    /**
     * ترجمه‌ها را پاک‌سازی و روی مدل می‌گذارد؛ زبانی که حذف شده از مدل هم برداشته می‌شود
     * (setTranslations فقط ادغام می‌کند و ترجمه قدیمی را نگه می‌دارد).
     *
     * @param  array<string, mixed>  $data
     */
    private function fillTranslations(News $news, array $data): void
    {
        $values = [];
        foreach (self::TRANSLATED_FIELDS as $field) {
            $values[$field] = $this->cleanLocales($data[$field] ?? [], $field === 'body');
        }

        // نامک پس از پاک‌سازی تیتر ساخته می‌شود
        $values['slug'] = $this->resolveSlugs($values['title'], $values['slug'], $news);

        // بدون تیتر انگلیسی، هیچ فیلد انگلیسی دیگری نگه داشته نمی‌شود
        if (! isset($values['title']['en'])) {
            foreach (array_keys($values) as $field) {
                unset($values[$field]['en']);
            }
        }

        foreach ($values as $field => $translations) {
            $this->replaceTranslations($news, $field, $translations);
        }
    }

    /**
     * فقط زبان‌های شناخته‌شده با مقدار غیرخالی می‌مانند.
     * چرا حذف مقدار خالی: «en: null» در JSON، ستون مجازی slug_en را به رشته 'null' تبدیل می‌کند و یکتایی را خراب می‌کند.
     *
     * @return array<string, string>
     */
    private function cleanLocales(mixed $value, bool $isHtml): array
    {
        $clean = [];

        foreach (self::LOCALES as $locale) {
            $text = is_array($value) && is_string($value[$locale] ?? null) ? trim($value[$locale]) : '';

            if ($text !== '' && ! ($isHtml && self::isBlankHtml($text))) {
                $clean[$locale] = $text;
            }
        }

        return $clean;
    }

    /**
     * نامک هر زبان: اگر دستی نوشته شده نرمال می‌شود، وگرنه از تیتر ساخته می‌شود؛
     * نامک ساخته‌شده خودکار پسوند عددی می‌گیرد، ولی نامک دستی تکراری خطا است (فرمان کاربر عوض نمی‌شود).
     *
     * @param  array<string, string>  $titles
     * @param  array<string, string>  $typedSlugs
     * @return array<string, string>
     */
    private function resolveSlugs(array $titles, array $typedSlugs, News $news): array
    {
        $slugs = [];
        $ignoreId = $news->exists ? (int) $news->getKey() : null;

        foreach (self::LOCALES as $locale) {
            if (! isset($titles[$locale])) {
                continue;
            }

            $normalize = fn (string $text): string => $locale === 'fa' ? Slug::persian($text) : Slug::english($text);
            $exists = fn (string $candidate): bool => $this->slugExists($locale, $candidate, $ignoreId);

            $typed = isset($typedSlugs[$locale]) ? $normalize($typedSlugs[$locale]) : '';

            if ($typed !== '') {
                if ($exists($typed)) {
                    throw ValidationException::withMessages(["data.slug.{$locale}" => self::duplicateSlugMessage()]);
                }
                $slugs[$locale] = $typed;

                continue;
            }

            $generated = Slug::unique($normalize($titles[$locale]), $exists);
            if ($generated === '') {
                // تیتر فقط علامت نگارشی بوده و هیچ حرفی برای ساخت نامک نمانده
                throw ValidationException::withMessages(["data.slug.{$locale}" => 'از روی این تیتر نامک ساخته نشد؛ نامک را دستی بنویسید.']);
            }
            $slugs[$locale] = $generated;
        }

        return $slugs;
    }

    /** پیام یکسان خطای نامک تکراری (فرم و سرور) */
    public static function duplicateSlugMessage(): string
    {
        return 'این نامک قبلاً استفاده شده است (ممکن است متعلق به خبر حذف‌شده باشد). نامک دیگری بنویسید.';
    }

    /** آیا نامک در خبر دیگری (حتی حذف‌شده) هست؟ ردیف حذف نرم هم نامک را اشغال می‌کند */
    public static function slugExists(string $locale, string $slug, ?int $ignoreNewsId = null): bool
    {
        $column = $locale === 'en' ? 'slug_en' : 'slug_fa';

        return News::withTrashed()
            ->where($column, $slug)
            ->when($ignoreNewsId !== null, fn ($query) => $query->whereKeyNot($ignoreNewsId))
            ->exists();
    }

    /** متن ویرایشگر که فقط تگ خالی است (مثل <p></p>) محتوا حساب نمی‌شود، مگر تصویر داشته باشد */
    public static function isBlankHtml(string $html): bool
    {
        if (stripos($html, '<img') !== false) {
            return false;
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text)) === '';
    }

    /**
     * دسته باید فعال باشد، مگر همان دسته فعلی خبر که بعداً غیرفعال شده.
     *
     * @return positive-int
     *
     * @throws ValidationException
     */
    private function resolveCategoryId(mixed $categoryId, News $news): int
    {
        $id = is_numeric($categoryId) ? (int) $categoryId : 0;

        $isCurrent = $news->exists && $news->category_id === $id;
        $isActive = $id > 0 && Category::query()->whereKey($id)->where('is_active', true)->exists();

        if ($id <= 0 || (! $isCurrent && ! $isActive)) {
            throw ValidationException::withMessages(['data.category_id' => 'دسته انتخاب‌شده معتبر یا فعال نیست.']);
        }

        return $id;
    }

    /**
     * نویسنده باید از کارکنان فعال پنل باشد.
     *
     * @throws ValidationException
     */
    private function resolveAuthorId(mixed $authorId, News $news, User $actor): int
    {
        $current = $news->author_id ?? (int) $actor->getKey();
        $id = is_numeric($authorId) ? (int) $authorId : $current;

        if ($id === $current) {
            return $id;
        }

        /** @var list<string> $staffRoles */
        $staffRoles = config('admin.staff_roles', []);
        $isStaff = User::query()->whereKey($id)->where('is_active', true)->role($staffRoles)->exists();

        if (! $isStaff) {
            throw ValidationException::withMessages(['data.author_id' => 'نویسنده انتخاب‌شده معتبر نیست.']);
        }

        return $id;
    }

    /**
     * مسیر تصویر فرم را به رکورد Media تبدیل می‌کند؛ فقط تصویری که قبلاً توسط ImageProcessor ساخته شده معتبر است.
     * چرا این‌طور: مسیر از سمت مرورگر می‌آید و قابل دستکاری است؛ مسیر ناشناس هرگز به خبر وصل نمی‌شود.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveFeaturedMedia(array $data, News $news, User $actor): ?Media
    {
        $path = $data['featured_image'] ?? null;
        $path = is_array($path) ? (reset($path) ?: null) : $path;

        if (! is_string($path) || $path === '') {
            return null;
        }

        $media = Media::query()->where('disk', ImageProcessor::DISK)->where('path', $path)->first();

        if ($media === null) {
            throw ValidationException::withMessages(['data.featured_image' => 'تصویر انتخاب‌شده معتبر نیست؛ دوباره آپلود کنید.']);
        }

        // متن جایگزین دوزبانه روی خود رسانه ذخیره می‌شود
        if (array_key_exists('featured_alt', $data)) {
            $this->replaceTranslations($media, 'alt', $this->cleanLocales($data['featured_alt'], false));
            $media->save();
        }

        return $media;
    }

    /**
     * جایگزینی کامل ترجمه‌های یک فیلد (نه ادغام).
     *
     * @param  array<string, string>  $translations
     */
    private function replaceTranslations(News|Media $model, string $field, array $translations): void
    {
        foreach (array_keys($model->getTranslations($field)) as $locale) {
            if (! isset($translations[$locale])) {
                $model->forgetTranslation($field, $locale);
            }
        }

        $model->setTranslations($field, $translations);
    }
}
