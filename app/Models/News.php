<?php

namespace App\Models;

use App\Enums\NewsStatus;
use App\Enums\NewsType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Translatable\HasTranslations;

/** خبر (دوزبانه، با حذف نرم) */
#[Fillable(['title', 'lead', 'body', 'slug', 'seo_title', 'seo_description', 'type', 'status', 'is_breaking', 'category_id', 'author_id', 'featured_media_id', 'published_at', 'views_count', 'reading_time', 'is_auto_generated', 'rss_item_id', 'source_url'])]
#[Hidden(['source_url'])]
class News extends Model
{
    use HasTranslations, SoftDeletes;

    /** نام جدول صریح، چون جمع‌بندی خودکار لاراول برای این نام درست نیست */
    protected $table = 'news';

    /** فیلدهای دوزبانه (کلیدهای fa و en) */
    public array $translatable = ['title', 'lead', 'body', 'slug', 'seo_title', 'seo_description'];

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'type' => NewsType::class,
            'status' => NewsStatus::class,
            'is_breaking' => 'boolean',
            'published_at' => 'datetime',
            'views_count' => 'integer',
            'reading_time' => 'integer',
            'is_auto_generated' => 'boolean',
        ];
    }

    /** رابطه category */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** رابطه author */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** رابطه featuredMedia */
    public function featuredMedia(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'featured_media_id');
    }

    /** رابطه rssItem */
    public function rssItem(): BelongsTo
    {
        return $this->belongsTo(RssItem::class);
    }

    /** رابطه tags */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'news_tag');
    }

    /** رابطه revisions */
    public function revisions(): HasMany
    {
        return $this->hasMany(Revision::class);
    }

    /** رابطه comments */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /** رابطه sliderItems */
    public function sliderItems(): HasMany
    {
        return $this->hasMany(SliderItem::class);
    }

    /** رابطه bookmarks */
    public function bookmarks(): HasMany
    {
        return $this->hasMany(Bookmark::class);
    }

    /** رابطه aiJobs */
    public function aiJobs(): HasMany
    {
        return $this->hasMany(AiJob::class);
    }
}
