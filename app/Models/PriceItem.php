<?php

namespace App\Models;

use App\Observers\PriceObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/**
 * قلم قیمتی (دلار، سکه و ...)
 *
 * @property int $id
 * @property string $key
 * @property string $unit
 * @property int $sort_order
 * @property bool $show_in_ticker
 * @property bool $show_in_table
 */
#[ObservedBy(PriceObserver::class)]
#[Fillable(['key', 'name', 'unit', 'sort_order', 'show_in_ticker', 'show_in_table'])]
class PriceItem extends Model
{
    use HasTranslations;

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['name'];

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'show_in_ticker' => 'boolean',
            'show_in_table' => 'boolean',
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
