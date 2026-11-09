<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * منبع RSS
 *
 * @property int $id
 * @property string $title
 * @property string $url
 * @property int|null $default_category_id
 * @property int $fetch_interval_minutes
 * @property bool $is_active
 * @property CarbonInterface|null $last_fetched_at
 * @property CarbonInterface|null $last_success_at آخرین دریافت موفق
 * @property string|null $last_error
 * @property CarbonInterface|null $last_error_at زمان آخرین خطا (با دریافت موفق بعدی پاک می‌شود)
 */
#[Fillable(['title', 'url', 'default_category_id', 'fetch_interval_minutes', 'is_active', 'last_fetched_at', 'last_success_at', 'last_error', 'last_error_at', 'consecutive_failures'])]
class RssFeed extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'fetch_interval_minutes' => 'integer',
            'is_active' => 'boolean',
            'last_fetched_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_error_at' => 'datetime',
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
