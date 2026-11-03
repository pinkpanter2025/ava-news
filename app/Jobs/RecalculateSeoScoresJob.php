<?php

namespace App\Jobs;

use App\Services\Seo\NewsSeoScorer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * محاسبه‌ی دوباره‌ی امتیاز سئوی همه‌ی خبرها در صف.
 * چرا قدم‌به‌قدم (هر قدم ۲۰۰ خبر و ارسال قدم بعد): یک job بلند برای هزاران خبر timeout می‌خورد و حافظه را پر می‌کند؛
 * هر قدم کوتاه است و خرابی وسط کار فقط همان قدم را تکرار می‌کند (محاسبه ایدمپوتنت است).
 */
class RecalculateSeoScoresJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(
        public readonly int $afterId = 0,
        public readonly int $processed = 0,
        public readonly string $startedAt = '',
    ) {}

    public function handle(NewsSeoScorer $scorer): void
    {
        $startedAt = $this->startedAt !== '' ? $this->startedAt : now()->toIso8601String();
        $chunk = $scorer->refreshChunk($this->afterId);

        if ($chunk === null) {
            $scorer->markRun(['status' => 'done', 'processed' => $this->processed, 'started_at' => $startedAt, 'finished_at' => now()->toIso8601String()]);

            return;
        }

        $processed = $this->processed + $chunk['count'];
        $scorer->markRun(['status' => 'running', 'processed' => $processed, 'started_at' => $startedAt]);

        self::dispatch($chunk['last'], $processed, $startedAt);
    }
}
