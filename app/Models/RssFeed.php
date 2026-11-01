<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** منبع RSS */
#[Fillable(['title', 'url', 'default_category_id', 'fetch_interval_minutes', 'is_active', 'last_fetched_at', 'last_error'])]
class RssFeed extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'fetch_interval_minutes' => 'integer',
            'is_active' => 'boolean',
            'last_fetched_at' => 'datetime',
        ];
    }

    /**
     * رابطه defaultCategory
     *
     * @return BelongsTo<Category, $this>
     */
    public function defaultCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'default_category_id');
    }

    /**
     * رابطه items
     *
     * @return HasMany<RssItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(RssItem::class);
    }
}
