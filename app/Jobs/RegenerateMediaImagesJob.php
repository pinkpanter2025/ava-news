<?php

namespace App\Jobs;

use App\Models\Media;
use App\Services\Media\ImageProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * ساخت دوباره‌ی نسخه‌های WebP یک تصویر (از روی اصل).
 * چرا یک job برای هر تصویر: هزاران تصویر یک‌جا حافظه و زمان صف را می‌بلعد؛ خرابی یک تصویر بقیه را نمی‌اندازد
 * و اجرای دوباره ایدمپوتنت است.
 */
class RegenerateMediaImagesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(public readonly int $mediaId) {}

    public function handle(ImageProcessor $processor): void
    {
        $media = Media::query()->find($this->mediaId);

        if ($media !== null) {
            $processor->regenerate($media);
        }
    }
}
