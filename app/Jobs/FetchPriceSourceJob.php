<?php

namespace App\Jobs;

use App\Models\PriceSource;
use App\Services\Prices\PriceSourceUpdater;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * دریافت قیمت یک منبع در صف.
 * چرا یکتا: اگر کار قبلی یک منبع هنوز در صف یا در حال اجراست، زمان‌بند دوباره همان منبع را وارد نکند.
 * خطاها داخل PriceSourceUpdater گرفته، لاگ و روی منبع ثبت می‌شوند؛ پس کار هرگز با استثنا نمی‌ماند.
 */
class FetchPriceSourceJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** قفل یکتایی بعد از این مدت (ثانیه) خودکار آزاد می‌شود تا کار گیرکرده منبع را نبندد */
    public int $uniqueFor = 300;

    public int $tries = 1;

    public function __construct(public readonly int $sourceId) {}

    public function uniqueId(): string
    {
        return (string) $this->sourceId;
    }

    public function handle(PriceSourceUpdater $updater): void
    {
        $source = PriceSource::query()->with('item')->find($this->sourceId);

        if ($source === null || ! $source->is_active) {
            return;
        }

        $updater->update($source);
    }
}
