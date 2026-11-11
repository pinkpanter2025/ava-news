<?php

namespace App\Services\News;

use App\Enums\NewsStatus;
use App\Enums\NewsType;
use App\Models\Category;
use App\Models\Media;
use App\Models\News;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\Content\ContentSanitizer;
use App\Services\Media\ImageProcessor;
use App\Services\Slider\SliderService;
use App\Support\Slug;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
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
    public const TRANSLATED_FIELDS = ['title', 'kicker', 'lead', 'body', 'slug', 'seo_title', 'seo_description'];

    /** سقف طول کلمه کلیدی اصلی (نویسه) */
    private const MAX_FOCUS_KEYWORD = 100;

    /** فیلدهای انگلیسی که فقط وقتی معنا دارند که تیتر انگلیسی وجود داشته باشد */
    private const LOCALES = ['fa', 'en'];

    public function __construct(
        private readonly ContentSanitizer $sanitizer,
        private readonly SliderService $slider,
    ) {}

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
            $releaseRawSource = false;

            $this->fillTranslations($news, $data);
            $this->applyFocusKeyword($news, $data);
            $this->applyEnglishVersion($news, $data);

            $news->type = NewsType::tryFrom((string) ($data['type'] ?? '')) ?? $news->type ?? NewsType::Text;
            $news->category_id = $this->resolveCategoryId($data['category_id'] ?? null, $news);

            $featuredMedia = $this->resolveFeaturedMedia($data, $news, $actor, $managesAll);
            $news->featured_media_id = $featuredMedia?->getKey();
            $this->assertLiveNewsKeepsFeaturedImage($news);

            if (! $news->exists) {
                // خبر تازه همیشه پیش‌نویس است؛ تغییر وضعیت فقط از NewsWorkflow
                $news->status = NewsStatus::Draft;
                $news->author_id = $actor->getKey();
            }

            if ($managesAll) {
                // برداشتن قفل «متن خام منبع» فقط با تأیید صریح دبیر به بالا که متن را کامل بازنویسی کرده؛ در لاگ فعالیت ثبت می‌شود
                if ($news->exists && $news->is_raw_source && ! empty($data['raw_source_rewritten'])) {
                    $news->is_raw_source = false;
                    $releaseRawSource = true;
                }

                $news->is_breaking = (bool) ($data['is_breaking'] ?? false);
                // قصد اسلایدر روی خود خبر می‌ماند؛ ورود واقعی به اسلایدر هنگام انتشار توسط NewsObserver انجام می‌شود
                if (array_key_exists('show_in_slider', $data)) {
                    $news->show_in_slider = (bool) $data['show_in_slider'];
                }
                // «گزیده» فقط دبیر به بالا؛ مقدار نیامده یعنی بدون تغییر
                if (array_key_exists('is_featured', $data)) {
                    $news->is_featured = (bool) $data['is_featured'];
                }
                $news->published_at = $this->resolvePublishedAt($data, $news);
                $news->author_id = $this->resolveAuthorId($data['author_id'] ?? null, $news, $actor);
            }

            // متن جایگزین تصویر فقط بعد از موفق بودن همه بررسی‌ها ذخیره می‌شود
            if ($featuredMedia !== null) {
                $this->saveFeaturedAlt($featuredMedia, $data, $actor);
            }

            $news->save();

            $releaseRawSource && activity('news')->performedOn($news)->causedBy($actor)->event('raw_source_released')->log('برداشتن قفل «متن خام منبع» با تأیید دبیر: متن را کامل بازنویسی کردم');

            // کلید اسلایدر فقط برای دبیر به بالا؛ برای خبرنگار حتی اگر درخواست دستکاری شود نادیده گرفته می‌شود.
            // خاموش کردن اسلاید فعالِ خبر منتشرشده همین‌جا انجام می‌شود (حذف نمی‌شود، فقط منقضی می‌شود)
            if ($managesAll && array_key_exists('show_in_slider', $data)) {
                $data['show_in_slider'] ? $this->slider->addWhenEligible($news) : $this->slider->setVisibility($news, false);
            }

            return $news;
        });
    }

    /**
     * جایگزینی متن‌های دوزبانه خبر از یک عکس نسخه (بازگردانی نسخه) با همان پاک‌سازی و قواعد نامک فرم.
     * چرا همین مسیر: متن قدیمی نباید HTML ناامن یا نامک تکراری را دور از چشم این بررسی‌ها وارد دیتابیس کند.
     *
     * @param  array<string, mixed>  $data  کلیدهای title/lead/body/slug/seo_title/seo_description (هر کدام {fa, en})
     */
    public function applyTexts(News $news, array $data): void
    {
        $this->fillTranslations($news, $data);
    }

    /**
     * کلمه کلیدی اصلی سئو (دوزبانه، متن تک‌خطی). کلید نیامده در داده یعنی بدون تغییر (ایمپورت، بازگردانی).
     * چرا جدا از fillTranslations: جزو TRANSLATED_FIELDS نیست تا بازگردانی نسخه قدیمی آن را پاک نکند.
     *
     * @param  array<string, mixed>  $data
     */
    private function applyFocusKeyword(News $news, array $data): void
    {
        if (! array_key_exists('focus_keyword', $data)) {
            return;
        }

        $values = [];
        foreach (self::LOCALES as $locale) {
            $text = mb_substr($this->sanitizer->singleLineText((string) data_get($data, "focus_keyword.{$locale}", '')), 0, self::MAX_FOCUS_KEYWORD);

            if ($text !== '') {
                $values[$locale] = $text;
            }
        }

        $this->replaceTranslations($news, 'focus_keyword', $values);
    }

    /**
     * کلید «نسخه انگلیسی»: فقط وقتی روشن است تیتر و متن انگلیسی اجباری است.
     * سمت سرور هم اجبار می‌شود، چون فرم قابل دست‌کاری است و سایت عمومی خبر ناقص را در نسخه انگلیسی نشان می‌داد.
     * کلیدی که در داده نیامده مقدار قبلی را نگه می‌دارد.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function applyEnglishVersion(News $news, array $data): void
    {
        if (array_key_exists('en_enabled', $data)) {
            $news->en_enabled = (bool) $data['en_enabled'];
        }

        if (! $news->en_enabled) {
            return;
        }

        $errors = [];
        if ($news->getTranslation('title', 'en', false) === '') {
            $errors['data.title.en'] = 'برای نسخه انگلیسی، تیتر انگلیسی لازم است.';
        }
        if ($news->getTranslation('body', 'en', false) === '') {
            $errors['data.body.en'] = 'برای نسخه انگلیسی، متن انگلیسی لازم است.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * آیا کاربر می‌تواند متن جایگزین (alt) این تصویر را عوض کند؟
     * چرا محدود: Media بین خبرها مشترک است و تغییر alt روی همه خبرهایی که از این تصویر استفاده می‌کنند اثر دارد؛
     * پس فقط آپلودکننده یا دبیر به بالا (news.publish) مجاز است.
     */
    public static function canEditAlt(Media $media, User $actor): bool
    {
        return ($media->uploaded_by !== null && $media->uploaded_by === $actor->getKey())
            || NewsPolicy::managesAll($actor);
    }

    /**
     * خبر منتشرشده یا زمان‌بندی‌شده نباید تصویر اصلی‌اش را از دست بدهد.
     *
     * @throws ValidationException
     */
    private function assertLiveNewsKeepsFeaturedImage(News $news): void
    {
        if ($news->exists && $news->featured_media_id === null && in_array($news->status, NewsStatus::liveStatuses(), true)) {
            throw ValidationException::withMessages(['data.featured_image' => NewsWorkflowException::cannotRemoveFeaturedImage()->getMessage()]);
        }
    }

    /**
     * تاریخ انتشار از فرم (فقط دبیر به بالا).
     * خبر زمان‌بندی‌شده باید تاریخ آینده داشته باشد؛ تاریخ خالی یا گذشته رد می‌شود چون خبر هرگز خودکار منتشر نمی‌شد.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function resolvePublishedAt(array $data, News $news): mixed
    {
        $value = $data['published_at'] ?? null;

        if ($news->status !== NewsStatus::Scheduled) {
            return filled($value) ? $value : null;
        }

        // فیلد اصلاً نیامده یعنی کاربر تاریخ را لمس نکرده (مثلاً فرم بدون آن فیلد)
        if (! array_key_exists('published_at', $data)) {
            return $news->published_at;
        }

        $date = null;
        if (filled($value)) {
            try {
                $date = Carbon::parse((string) $value);
            } catch (InvalidFormatException) {
                $date = null;
            }
        }

        if ($date === null || ! $date->isFuture()) {
            throw ValidationException::withMessages(['data.published_at' => NewsWorkflowException::scheduleDateRequired()->getMessage()]);
        }

        return $date;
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
            // روتیتر اختیاری و بعداً اضافه شده: داده‌ای که کلیدش را ندارد (ایمپورت، نسخه‌ی قدیمی تاریخچه) آن را پاک نمی‌کند
            if ($field === 'kicker' && ! array_key_exists('kicker', $data)) {
                continue;
            }
            $values[$field] = $this->cleanLocales($data[$field] ?? [], $field);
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
     * پاک‌سازی HTML (body) و متن ساده (lead) همین‌جا هم انجام می‌شود، قبل از بررسی «خالی بودن»:
     * متنی که فقط script باشد پس از پاک‌سازی خالی است و نباید به‌عنوان متن معتبر ذخیره شود.
     * (مدل هم هنگام ذخیره همین پاک‌سازی را تکرار می‌کند؛ ایدمپوتنت است.)
     *
     * @return array<string, string>
     */
    private function cleanLocales(mixed $value, string $field): array
    {
        $clean = [];
        $isHtml = $field === 'body';

        foreach (self::LOCALES as $locale) {
            $text = is_array($value) && is_string($value[$locale] ?? null) ? trim($value[$locale]) : '';

            $text = match ($field) {
                'body' => $this->sanitizer->html($text),
                'kicker' => $this->sanitizer->singleLineText($text),
                'lead' => $this->sanitizer->plainText($text),
                default => $text,
            };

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
        // «فعال» یعنی در سایت دیده شود: دسته‌ی فعالِ زیر والد غیرفعال هم قابل انتخاب نیست
        $isActive = $id > 0 && Category::query()->publiclyVisible()->whereKey($id)->exists();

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
     * خبرنگار فقط تصویر خودش یا همان تصویر فعلی خبر را می‌تواند انتخاب کند (جلوگیری از برداشتن تصویر دیگران با دستکاری مسیر)؛
     * دبیر به بالا آزاد است.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function resolveFeaturedMedia(array $data, News $news, User $actor, bool $managesAll): ?Media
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

        $isCurrentImage = $news->exists && $news->featured_media_id === $media->getKey();
        $isOwnUpload = $media->uploaded_by !== null && $media->uploaded_by === $actor->getKey();

        if (! $managesAll && ! $isCurrentImage && ! $isOwnUpload) {
            throw ValidationException::withMessages(['data.featured_image' => 'شما فقط می‌توانید از تصویرهایی که خودتان آپلود کرده‌اید استفاده کنید.']);
        }

        return $media;
    }

    /**
     * متن جایگزین دوزبانه روی خود رسانه ذخیره می‌شود؛ اگر کاربر اجازه ندارد، مقدار ارسالی بی‌صدا نادیده گرفته می‌شود
     * (فیلد در فرم غیرفعال است و درخواست دستکاری‌شده هم اثری ندارد).
     *
     * @param  array<string, mixed>  $data
     */
    private function saveFeaturedAlt(Media $media, array $data, User $actor): void
    {
        if (! array_key_exists('featured_alt', $data) || ! self::canEditAlt($media, $actor)) {
            return;
        }

        $this->replaceTranslations($media, 'alt', $this->cleanLocales($data['featured_alt'], 'alt'));

        if ($media->isDirty()) {
            $media->save();
        }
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
