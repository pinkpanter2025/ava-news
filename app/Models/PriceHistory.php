<?php

namespace App\Models;

use App\Enums\PriceRecordSource;
use App\Observers\PriceObserver;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * یک رکورد تاریخچه قیمت
 *
 * @property int $id
 * @property int $price_item_id
 * @property string $price
 * @property string|null $change_percent
 * @property PriceRecordSource $source
 * @property int|null $price_source_id
 * @property CarbonInterface $recorded_at
 */
#[ObservedBy(PriceObserver::class)]
#[Fillable(['price_item_id', 'price', 'change_percent', 'source', 'price_source_id', 'recorded_at'])]
class PriceHistory extends Model
{
    /** نام جدول صریح، چون جمع‌بندی خودکار لاراول برای این نام درست نیست */
    protected $table = 'price_history';

    /** این جدول created_at/updated_at ندارد؛ زمان رویداد در ستون اختصاصی ثبت می‌شود */
    public $timestamps = false;

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'change_percent' => 'decimal:2',
            'source' => PriceRecordSource::class,
            'recorded_at' => 'datetime',
        ];
    }

    /**
     * رابطه item
     *
     * @return BelongsTo<PriceItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(PriceItem::class, 'price_item_id');
    }

    /**
     * رابطه priceSource
     *
     * @return BelongsTo<PriceSource, $this>
     */
    public function priceSource(): BelongsTo
    {
        return $this->belongsTo(PriceSource::class, 'price_source_id');
    }
}
