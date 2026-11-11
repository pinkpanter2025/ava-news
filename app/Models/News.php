<?php

namespace App\Models;

use App\Enums\NewsStatus;
use App\Enums\NewsType;
use App\Models\Concerns\SanitizesTranslations;
use App\Observers\NewsObserver;
use App\Policies\NewsPolicy;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Scout\Searchable;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * خبر (دوزبانه، با حذف نرم)
 *
 * @property int $id
 * @property NewsStatus $status
 * @property NewsType $type
 * @property string|null $reject_reason
 * @property bool $is_breaking
 * @property bool $show_in_slider قصد دبیر برای اسلایدر؛ مقدار آن را فقط NewsFormData و SliderService می‌نویسند (عمداً در Fillable نیست)
 * @property bool $is_featured «گزیده» برای بخش گزیده‌ی صفحه اصلی؛ فقط NewsFormData مقدارش را می‌نویسد (عمداً در Fillable نیست)
 * @property CarbonInterface|null $breaking_until
 * @property int|null $author_id
 * @property int $category_id
 * @property int|null $featured_media_id
 * @property CarbonInterface|null $published_at
 * @property CarbonInterface|null $content_updated_at
 * @property bool $is_raw_source
 * @property int $reading_time
 * @property bool $en_enabled
 * @property int|null $seo_score امتیاز سئوی نسخه فارسی (۰ تا ۱۰۰)
 * @property list<string>|null $seo_issues کلید معیارهای رد‌شده‌ی نسخه فارسی
 * @property bool $is_auto_generated
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property CarbonInterface|null $deleted_at
 */
#[Fillable(['title', 'kicker', 'lead', 'body', 'slug', 'seo_title', 'seo_description', 'focus_keyword', 'seo_score', 'seo_issues', 'type', 'status', 'reject_reason', 'is_breaking', 'en_enabled', 'breaking_until', 'category_id', 'author_id', 'featured_media_id', 'published_at', 'views_count', 'reading_time', 'is_auto_generated', 'rss_item_id', 'source_url'])]
// فیلدهای داخلی (دلیل رد، نویسنده، منشأ خودکار، منبع) هرگز در toArray/JSON و پاسخ Inertia نمی‌آیند؛ دسترسی مستقیم به attribute همچنان کار می‌کند
#[Hidden(['source_url', 'reject_reason', 'author_id', 'is_auto_generated', 'is_raw_source', 'rss_item_id', 'search_title', 'search_lead'])]
#[ObservedBy(NewsObserver::class)]
#[UsePolicy(NewsPolicy::class)]
class News extends Model
{
    use LogsActivity, SanitizesTranslations, Searchable, SoftDeletes;

    /**
     * فقط خبر منتشرشده در نمایه‌ی جستجو می‌ماند (پیش‌نویس و رد‌شده هرگز پیدا نمی‌شوند).
     * خبر زمان‌بندی‌شده هم با رسیدن زمانش و ذخیره‌ی بعدی وارد می‌شود؛ فیلتر نهایی «منتشرشده تا همین لحظه» در خود کوئری سایت هم هست.
     */
    public function shouldBeSearchable(): bool
    {
        return $this->status === NewsStatus::Published && ! $this->is_raw_source;
    }

    /**
     * داده‌ی نمایه‌ی جستجو. کلیدها همان ستون‌های جدول‌اند چون درایور database روی همین ستون‌ها جستجو می‌کند
     * (و مقدارها را نادیده می‌گیرد)؛ برای Meilisearch مقدارها متن ساده‌ی دو زبان‌اند.
     *
     * @return array<string, string>
     */
    public function toSearchableArray(): array
    {
        $plain = fn (string $field): string => trim(implode(' ', array_filter(array_map(
            fn ($text): string => trim(strip_tags((string) $text)),
            $this->getTranslations($field),
        ))));

        return [
            'title' => $plain('title'),
            'lead' => $plain('lead'),
            'body' => $plain('body'),
        ];
    }

    /** نام لاگ فعالیت‌های خبر در activitylog */
    public const LOG_NAME = 'news';

    /** نام جدول صریح، چون جمع‌بندی خودکار لاراول برای این نام درست نیست */
    protected $table = 'news';

    /**
     * همان پیش‌فرض ستون‌های دیتابیس؛ بدون این، خبر تازه‌ساخته‌شده تا خواندن دوباره از دیتابیس
     * نوع و وضعیت ندارد و observer نسخه تاریخچه را با مقدار خالی می‌ساخت.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'text',
        'status' => 'draft',
        'is_breaking' => false,
        'show_in_slider' => false,
        'is_featured' => false,
        'en_enabled' => false,
    ];

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['title', 'kicker', 'lead', 'body', 'slug', 'seo_title', 'seo_description', 'focus_keyword'];

    /** فیلدهای HTML ویرایشگر؛ هنگام ذخیره با لیست سفید پاک‌سازی می‌شوند */
    protected function htmlTranslatableFields(): array
    {
        return ['body'];
    }

    /** فیلدهایی که متن ساده‌اند و هر تگی از آن‌ها حذف می‌شود */
    protected function plainTextTranslatableFields(): array
    {
        return ['kicker', 'lead'];
    }

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'type' => NewsType::class,
            'status' => NewsStatus::class,
            'is_breaking' => 'boolean',
            'show_in_slider' => 'boolean',
            'is_featured' => 'boolean',
            'en_enabled' => 'boolean',
            'seo_score' => 'integer',
            'seo_issues' => 'array',
            'breaking_until' => 'datetime',
            'published_at' => 'datetime',
            'content_updated_at' => 'datetime',
            'is_raw_source' => 'boolean',
            'views_count' => 'integer',
            'reading_time' => 'integer',
            'is_auto_generated' => 'boolean',
        ];
    }

    /**
     * آدرس نهایی خبر در سایت عمومی: /news/{id}/{slug}
     * چرا شناسه هم در آدرس است: اگر نامک بعداً ویرایش شد، آدرس قدیمی با شناسه همچنان قابل تشخیص و ریدایرکت است.
     * مسیر خودش هنوز ساخته نشده (سایت عمومی بعداً)؛ فقط ساختار آدرس اینجا ثابت می‌شود.
     */
    public function publicUrl(string $locale = 'fa'): string
    {
        return url($this->publicPath($locale));
    }

    /**
     * مسیر نسبی خبر (بدون دامنه).
     * چرا جدا از publicUrl: لینک‌های داخل سایت باید نسبی باشند تا با دامنه‌ی توسعه (Herd) و سرور اصلی یکسان کار کنند.
     */
    public function publicPath(string $locale = 'fa'): string
    {
        $slug = $this->getTranslation('slug', $locale, false);
        // خبر بدون نامک در زبان درخواستی به نامک فارسی برمی‌گردد
        $slug = $slug !== '' ? $slug : $this->getTranslation('slug', 'fa', false);

        return '/news/'.$this->getKey().'/'.rawurlencode($slug);
    }

    /**
     * فقط فیلدهای مهم در لاگ فعالیت می‌روند؛ متن کامل خبر (body) عمداً ثبت نمی‌شود
     * تا جدول لاگ حجیم نشود (متن کامل هر نسخه در جدول revisions نگهداری می‌شود).
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName(self::LOG_NAME)
            ->logOnly(['title', 'status', 'reject_reason', 'is_breaking', 'breaking_until', 'type', 'category_id', 'author_id', 'featured_media_id', 'published_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * خبرهایی که همین حالا در سایت منتشرشده‌اند (وضعیت منتشرشده و تاریخ انتشار رسیده).
     *
     * @param  Builder<News>  $query
     * @return Builder<News>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where($query->qualifyColumn('status'), NewsStatus::Published->value)
            // خبر «متن خام منبع» هرگز عمومی نیست، حتی اگر وضعیتش به هر راهی منتشرشده شده باشد
            ->where($query->qualifyColumn('is_raw_source'), false)
            ->where($query->qualifyColumn('published_at'), '<=', now());
    }

    /**
     * خبرهای فوریِ منقضی‌نشده (بدون توجه به وضعیت انتشار)؛ فهرست مدیریت خبر فوری در پنل از همین استفاده می‌کند.
     * از ایندکس (is_breaking, breaking_until) استفاده می‌کند.
     *
     * @param  Builder<News>  $query
     * @return Builder<News>
     */
    public function scopeBreakingUnexpired(Builder $query): Builder
    {
        return $query
            ->where($query->qualifyColumn('is_breaking'), true)
            ->where($query->qualifyColumn('breaking_until'), '>', now());
    }

    /**
     * خبرهای فوریِ قابل نمایش در سایت: فوری منقضی‌نشده و منتشرشده.
     * چرا scope مرکزی: خبر فوری با گذشتن مهلتش بدون هیچ job یا ذخیره‌ای از سایت محو می‌شود.
     *
     * @param  Builder<News>  $query
     * @return Builder<News>
     */
    public function scopeBreakingActive(Builder $query): Builder
    {
        return $query->breakingUnexpired()->published();
    }

    /**
     * رابطه category
     *
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * رابطه author
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * رابطه featuredMedia
     *
     * @return BelongsTo<Media, $this>
     */
    public function featuredMedia(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'featured_media_id');
    }

    /**
     * رابطه rssItem
     *
     * @return BelongsTo<RssItem, $this>
     */
    public function rssItem(): BelongsTo
    {
        return $this->belongsTo(RssItem::class);
    }

    /**
     * رابطه tags
     *
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'news_tag');
    }

    /**
     * رابطه revisions
     *
     * @return HasMany<Revision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(Revision::class);
    }

    /**
     * رابطه comments
     *
     * @return HasMany<Comment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /**
     * رابطه sliderItems
     *
     * @return HasMany<SliderItem, $this>
     */
    public function sliderItems(): HasMany
    {
        return $this->hasMany(SliderItem::class);
    }

    /**
     * رابطه bookmarks
     *
     * @return HasMany<Bookmark, $this>
     */
    public function bookmarks(): HasMany
    {
        return $this->hasMany(Bookmark::class);
    }

    /**
     * نظرسنجی‌های متصل به این خبر
     *
     * @return HasMany<Poll, $this>
     */
    public function polls(): HasMany
    {
        return $this->hasMany(Poll::class);
    }

    /**
     * رسانه‌هایی که این خبر استفاده می‌کند (تصویر اصلی و تصاویر داخل متن)؛ جدول media_news با MediaUsageSync پر می‌شود
     *
     * @return BelongsToMany<Media, $this>
     */
    public function usedMedia(): BelongsToMany
    {
        return $this->belongsToMany(Media::class, 'media_news')->withPivot('usage');
    }

    /**
     * رابطه aiJobs
     *
     * @return HasMany<AiJob, $this>
     */
    public function aiJobs(): HasMany
    {
        return $this->hasMany(AiJob::class);
    }
}
