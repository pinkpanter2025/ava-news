<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** منبع دریافت خودکار قیمت */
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
