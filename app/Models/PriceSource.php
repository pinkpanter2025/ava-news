<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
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
 */
#[Fillable(['name', 'url', 'method', 'fetch_interval_minutes', 'is_active', 'last_fetched_at', 'last_error'])]
class PriceSource extends Model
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
     * رابطه history
     *
     * @return HasMany<PriceHistory, $this>
     */
    public function history(): HasMany
    {
        return $this->hasMany(PriceHistory::class);
    }
}
