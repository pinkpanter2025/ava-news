<?php

namespace App\Console\Commands;

use App\Jobs\FetchPriceSourceJob;
use App\Models\PriceSource;
use App\Services\FeatureService;
use Illuminate\Console\Command;

/**
 * هر دقیقه از scheduler اجرا می‌شود و برای منبع‌های فعالی که فاصله‌ی دریافتشان رسیده یک کار در صف می‌گذارد.
 * با خاموش بودن ویژگی «دریافت خودکار قیمت» هیچ کاری نمی‌کند.
 */
class FetchPricesCommand extends Command
{
    protected $signature = 'ava:fetch-prices
        {--source= : Fetch only this price source id (ignores the schedule interval)}';

    protected $description = 'Queue price fetch jobs for the active price sources that are due';

    public function handle(FeatureService $features): int
    {
        if (! $features->isEnabled('auto_prices')) {
            $this->info('Automatic price fetching is disabled.');

            return self::SUCCESS;
        }

        $query = PriceSource::query()->where('is_active', true)->whereNotNull('price_item_id');

        if ($this->option('source') !== null) {
            $query->whereKey((int) $this->option('source'));
        }

        $queued = 0;
        foreach ($query->get(['id', 'fetch_interval_minutes', 'last_fetched_at']) as $source) {
            $due = $this->option('source') !== null
                || $source->last_fetched_at === null
                || $source->last_fetched_at->copy()->addMinutes($source->fetch_interval_minutes)->lte(now());

            if ($due) {
                FetchPriceSourceJob::dispatch($source->id);
                $queued++;
            }
        }

        $this->info("Queued {$queued} price source jobs.");

        return self::SUCCESS;
    }
}
