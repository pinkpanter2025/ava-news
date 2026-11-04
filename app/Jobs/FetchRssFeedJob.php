<?php

namespace App\Jobs;

use App\Models\RssFeed;
use App\Services\Rss\RssFeedFetcher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** دریافت یک فید RSS در صف؛ یکتا برای هر فید تا دو دریافت هم‌زمان یک فید نباشد */
class FetchRssFeedJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $tries = 1;

    public function __construct(public readonly int $feedId) {}

    public function uniqueId(): string
    {
        return (string) $this->feedId;
    }

    public function handle(RssFeedFetcher $fetcher): void
    {
        $feed = RssFeed::query()->find($this->feedId);

        if ($feed === null || ! $feed->is_active) {
            return;
        }

        $fetcher->fetch($feed);
    }
}
