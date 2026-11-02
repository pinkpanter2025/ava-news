<?php

namespace App\Models;

use App\Enums\AdSlotType;
use App\Observers\AdSlotObserver;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * جایگاه تبلیغاتی
 *
 * @property int $id
 * @property string $key
 * @property string $title
 * @property string|null $size
 * @property AdSlotType $type
 * @property string|null $image
 * @property string|null $code
 * @property string|null $url
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface|null $ends_at
 * @property bool $is_active
 */
#[Fillable(['key', 'title', 'size', 'type', 'image', 'code', 'url', 'starts_at', 'ends_at', 'is_active'])]
#[ObservedBy(AdSlotObserver::class)]
class AdSlot extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'type' => AdSlotType::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /**
     * جایگاه‌هایی که همین حالا باید در سایت نمایش داده شوند: فعال و در بازه تاریخ.
     * شروع/پایان خالی یعنی بدون محدودیت. پایان «تا همان لحظه» حساب می‌شود (بعد از آن نمایش داده نمی‌شود).
     * چرا scope مرکزی: سایت عمومی و هر گزارش دیگر یک قاعده‌ی یکسان بگیرند. از ایندکس (is_active, starts_at, ends_at) استفاده می‌کند.
     *
     * @param  Builder<AdSlot>  $query
     * @return Builder<AdSlot>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query
            ->where($query->qualifyColumn('is_active'), true)
            ->where(fn (Builder $inner) => $inner
                ->whereNull($query->qualifyColumn('starts_at'))
                ->orWhere($query->qualifyColumn('starts_at'), '<=', now()))
            ->where(fn (Builder $inner) => $inner
                ->whereNull($query->qualifyColumn('ends_at'))
                ->orWhere($query->qualifyColumn('ends_at'), '>', now()));
    }

    /** آیا این جایگاه کد دارد یا از نوع کد است؟ (فقط مدیر کل می‌تواند آن را ببیند و ویرایش کند) */
    public function holdsCode(): bool
    {
        return $this->type === AdSlotType::Code || ($this->code !== null && $this->code !== '');
    }
}
