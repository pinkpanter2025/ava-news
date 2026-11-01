<?php

namespace App\Models;

use App\Enums\RssItemStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** آیتم خام دریافت‌شده از RSS */
#[Fillable(['rss_feed_id', 'guid', 'original_title', 'original_body', 'original_url', 'fingerprint', 'status'])]
class RssItem extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'status' => RssItemStatus::class,
        ];
    }

    /**
     * رابطه feed
     *
     * @return BelongsTo<RssFeed, $this>
     */
    public function feed(): BelongsTo
    {
        return $this->belongsTo(RssFeed::class, 'rss_feed_id');
    }

    /**
     * رابطه news
     *
     * @return HasOne<News, $this>
     */
    public function news(): HasOne
    {
        return $this->hasOne(News::class);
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
