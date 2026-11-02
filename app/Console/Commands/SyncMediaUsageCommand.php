<?php

namespace App\Console\Commands;

use App\Models\News;
use App\Services\Media\MediaUsageSync;
use Illuminate\Console\Command;

/**
 * پر کردن جدول media_news برای خبرهای موجود (backfill).
 * فقط ردیف‌های همین جدول را می‌نویسد؛ هیچ خبر، رسانه یا فایلی تغییر نمی‌کند و اجرای دوباره بی‌خطر است.
 */
class SyncMediaUsageCommand extends Command
{
    protected $signature = 'ava:sync-media-usage';

    protected $description = 'Rebuild the media usage table (featured and in-body images) for all existing news';

    public function handle(MediaUsageSync $sync): int
    {
        $count = 0;

        // خبرهای حذف‌نرم‌شده هم حساب می‌شوند تا با بازگردانی، قفل حذف تصویر برقرار بماند
        News::query()
            ->withTrashed()
            ->select(['id', 'featured_media_id', 'body'])
            ->chunkById(200, function ($chunk) use ($sync, &$count): void {
                foreach ($chunk as $news) {
                    $sync->sync($news);
                    $count++;
                }
            });

        $this->info("Media usage synced for {$count} news.");

        return self::SUCCESS;
    }
}
