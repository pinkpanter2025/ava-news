<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * منبع دریافت خودکار قیمت
 *
 * @property int $id
 * @property string $name
 * @property string $url
 * @property string $method
 * @property int $fetch_interval_minutes
 * @property bool $is_active
 * @property CarbonInterface|null $last_fetched_at
 * @property string|null $last_error
 * @property int|null $price_item_id
 * @property string $format
 * @property string|null $data_path
 * @property string $multiplier
 * @property string $max_change_percent
 * @property int $consecutive_failures
 */
#[Fillable(['name', 'url', 'price_item_id', 'method', 'format', 'data_path', 'multiplier', 'max_change_percent', 'fetch_interval_minutes', 'is_active', 'last_fetched_at', 'last_error', 'consecutive_failures'])]
class PriceSource extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'fetch_interval_minutes' => 'integer',
            'consecutive_failures' => 'integer',
            'is_active' => 'boolean',
            'last_fetched_at' => 'datetime',
        ];
    }

    /**
     * قلمی که این منبع قیمتش را می‌دهد
     *
     * @return BelongsTo<PriceItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(PriceItem::class, 'price_item_id');
    }

    /**
     * رابطه history
     *
     * @return HasMany<PriceHistory, $this>
     */
    public function history(): HasMany
    {
        return $this->hasMany(PriceHistory::class);
    }
}
