<?php

namespace App\Console\Commands;

use App\Jobs\FetchRssFeedJob;
use App\Models\RssFeed;
use App\Services\FeatureService;
use Illuminate\Console\Command;

/**
 * زمان‌بند: برای فیدهای فعالی که فاصله‌ی دریافتشان رسیده یک کار در صف می‌گذارد.
 * با خاموش بودن ویژگی «دریافت خودکار RSS» هیچ کاری نمی‌کند.
 */
class FetchRssCommand extends Command
{
    protected $signature = 'ava:fetch-rss
        {--feed= : Fetch only this feed id (ignores the schedule interval)}';

    protected $description = 'Queue fetch jobs for the active RSS feeds that are due';

    public function handle(FeatureService $features): int
    {
        if (! $features->isEnabled('auto_rss')) {
            $this->info('Automatic RSS fetching is disabled.');

            return self::SUCCESS;
        }

        $query = RssFeed::query()->where('is_active', true);
        if ($this->option('feed') !== null) {
            $query->whereKey((int) $this->option('feed'));
        }

        $queued = 0;
        foreach ($query->get(['id', 'fetch_interval_minutes', 'last_fetched_at']) as $feed) {
            $due = $this->option('feed') !== null
                || $feed->last_fetched_at === null
                || $feed->last_fetched_at->copy()->addMinutes($feed->fetch_interval_minutes)->lte(now());

            if ($due) {
                FetchRssFeedJob::dispatch($feed->id);
                $queued++;
            }
        }

        $this->info("Queued {$queued} RSS feed jobs.");

        return self::SUCCESS;
    }
}
