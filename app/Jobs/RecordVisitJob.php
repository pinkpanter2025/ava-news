<?php

namespace App\Jobs;

use App\Services\Stats\VisitRecorder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * ثبت بازدید در صف تا صفحه‌ی خبر منتظر نوشتن در دیتابیس نماند.
 * فقط مقدارهای ساده نگه داشته می‌شود (هش گمنام، نه آی‌پی)؛ خطا هرگز به بازدیدکننده نمی‌رسد.
 */
class RecordVisitJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(
        public readonly int $newsId,
        public readonly string $visitorHash,
        public readonly string $path,
        public readonly ?string $referrerHost,
        public readonly string $visitedAt,
    ) {}

    public function handle(VisitRecorder $recorder): void
    {
        $recorder->record($this->newsId, $this->visitorHash, $this->path, $this->referrerHost, Carbon::parse($this->visitedAt));
    }
}
