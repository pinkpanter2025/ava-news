<?php

namespace App\Services\Prices;

use App\Enums\PriceRecordSource;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\PriceSource;
use App\Models\User;
use App\Services\AdminActionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * ثبت دستی قیمت و جابه‌جایی ترتیب اقلام بازار.
 *
 * چرا درصد تغییر سمت سرور: مقدار ورودی فقط «قیمت جدید» است؛ درصد نسبت به آخرین قیمت ثبت‌شده همان قلم حساب می‌شود
 * تا دبیر نتواند درصد نادرست وارد کند و نوار قیمت با تاریخچه هم‌خوان بماند.
 */
class PriceService
{
    /** بزرگ‌ترین مقدار مجاز (ستون decimal(20,2)) */
    public const MAX_PRICE = 999_999_999_999_999_999.0;

    /** نام لاگ فعالیت‌های قیمت */
    public const LOG_NAME = 'prices';

    /**
     * ثبت قیمت دستی؛ source=manual و زمان ثبت = اکنون.
     *
     * @throws AdminActionException
     */
    public function record(PriceItem $item, float|int|string $price, User $actor): PriceHistory
    {
        if (! Gate::forUser($actor)->allows('update', $item)) {
            throw new AdminActionException('شما اجازه ثبت قیمت را ندارید.');
        }

        $value = $this->validatedPrice($price);

        $history = DB::transaction(function () use ($item, $value): PriceHistory {
            // قفل ردیف قلم: دو ثبت هم‌زمان یک «قیمت قبلی» را نبینند
            PriceItem::query()->whereKey($item->getKey())->lockForUpdate()->first();

            $previous = $this->latestPrice($item);

            $history = new PriceHistory;
            $history->price_item_id = $item->getKey();
            // ستون decimal است و مدل رشته می‌خواهد؛ قالب ثابت دو رقم اعشار
            $history->price = number_format($value, 2, '.', '');
            $history->change_percent = $previous === null || (float) $previous === 0.0
                ? null
                : number_format(round((($value - $previous) / $previous) * 100, 2), 2, '.', '');
            $history->source = PriceRecordSource::Manual;
            $history->price_source_id = null;
            $history->recorded_at = now();
            $history->save();

            return $history;
        });

        activity(self::LOG_NAME)
            ->performedOn($item)
            ->causedBy($actor)
            ->event('recorded')
            ->withProperties(['price' => $value, 'change_percent' => $history->change_percent])
            ->log('ثبت دستی قیمت');

        return $history;
    }

    /**
     * ثبت قیمت دریافتی از منبع خودکار (source=source)؛ درصد تغییر مثل ثبت دستی نسبت به آخرین قیمت حساب می‌شود.
     */
    public function recordFromSource(PriceItem $item, float $value, PriceSource $source): PriceHistory
    {
        return DB::transaction(function () use ($item, $value, $source): PriceHistory {
            PriceItem::query()->whereKey($item->getKey())->lockForUpdate()->first();
            $previous = $this->latestPrice($item);

            $history = new PriceHistory;
            $history->price_item_id = $item->getKey();
            $history->price = number_format($value, 2, '.', '');
            $history->change_percent = $previous === null || $previous === 0.0
                ? null
                : number_format(round((($value - $previous) / $previous) * 100, 2), 2, '.', '');
            $history->source = PriceRecordSource::Source;
            $history->price_source_id = $source->getKey();
            $history->recorded_at = now();
            $history->save();

            return $history;
        });
    }

    /** آخرین قیمت ثبت‌شده‌ی یک قلم (null اگر هنوز قیمتی نیست) */
    public function latestPrice(PriceItem $item): ?float
    {
        $price = PriceHistory::query()
            ->where('price_item_id', $item->getKey())
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->value('price');

        return $price === null ? null : (float) $price;
    }

    /**
     * یک پله بالا/پایین بردن قلم؛ با قلم همسایه جابه‌جا می‌شود و ترتیب همه اقلام پشت‌سرهم (۱..n) می‌شود.
     * هر قلم جدا با save() ذخیره می‌شود تا کش سایت پاک شود.
     *
     * @param  'up'|'down'  $direction
     *
     * @throws AdminActionException
     */
    public function move(PriceItem $item, string $direction, User $actor): void
    {
        if (! Gate::forUser($actor)->allows('update', $item)) {
            throw new AdminActionException('شما اجازه تغییر ترتیب را ندارید.');
        }

        DB::transaction(function () use ($item, $direction): void {
            $ordered = PriceItem::query()->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get()->values();
            $index = $ordered->search(fn (PriceItem $candidate): bool => $candidate->is($item));

            if ($index === false) {
                return;
            }

            $target = $direction === 'up' ? $index - 1 : $index + 1;
            if ($target < 0 || $target >= $ordered->count()) {
                return;
            }

            $list = $ordered->all();
            [$list[$index], $list[$target]] = [$list[$target], $list[$index]];

            foreach ($list as $position => $row) {
                $row->sort_order = $position + 1;
                if ($row->isDirty('sort_order')) {
                    $row->save();
                }
            }
        });
    }

    /**
     * آخرین رکوردهای تاریخچه برای نمودار (قدیم به جدید).
     *
     * @return list<array{price: float, at: string, change: float|null}>
     */
    public function series(PriceItem $item, int $limit = 60): array
    {
        $series = [];

        $rows = PriceHistory::query()
            ->where('price_item_id', $item->getKey())
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['price', 'change_percent', 'recorded_at']);

        foreach ($rows->reverse() as $row) {
            $series[] = [
                'price' => (float) $row->price,
                'at' => $row->recorded_at->toDateTimeString(),
                'change' => $row->change_percent === null ? null : (float) $row->change_percent,
            ];
        }

        return $series;
    }

    /** @throws AdminActionException */
    private function validatedPrice(float|int|string $price): float
    {
        $normalized = is_string($price) ? strtr(trim($price), ['٬' => '', ',' => '', '٫' => '.']) : $price;

        if (! is_numeric($normalized)) {
            throw new AdminActionException('قیمت باید عدد باشد.');
        }

        $value = round((float) $normalized, 2);

        if ($value <= 0) {
            throw new AdminActionException('قیمت باید بزرگ‌تر از صفر باشد.');
        }
        if ($value > self::MAX_PRICE) {
            throw new AdminActionException('قیمت بیش از حد بزرگ است.');
        }

        return $value;
    }
}
