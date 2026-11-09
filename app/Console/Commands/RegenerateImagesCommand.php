<?php

namespace App\Console\Commands;

use App\Jobs\RegenerateMediaImagesJob;
use App\Models\Media;
use App\Services\Media\ImageProcessor;
use Illuminate\Console\Command;

/**
 * تبدیل تصاویر فعلی به مجموعه‌ی جدید نسخه‌ها (۳۲۰/۶۴۰/۹۶۰/۱۲۸۰ با واترمارک در صورت روشن بودن) در صف.
 * هیچ فایلی پاک یا بازنویسی نمی‌شود: فایل‌های قدیمی سر جایشان می‌مانند و فقط نسخه‌های جدید کنارشان ساخته می‌شود.
 */
class RegenerateImagesCommand extends Command
{
    protected $signature = 'ava:regenerate-images {--only-missing : فقط تصویرهایی که هنوز نسخه‌ی جدید ندارند} {--sync : بدون صف و همین‌جا اجرا شود} {--limit=0 : حداکثر تعداد تصویر (۰ یعنی همه)}';

    protected $description = 'Rebuild WebP sizes (and watermark) for existing images through the queue';

    public function handle(ImageProcessor $processor): int
    {
        $limit = max(0, (int) $this->option('limit'));
        $count = 0;
        $failed = 0;

        Media::query()
            ->where('disk', ImageProcessor::DISK)
            ->where('mime', 'image/webp')
            ->orderBy('id')
            ->each(function (Media $media) use ($processor, $limit, &$count, &$failed): bool {
                if ($limit > 0 && $count >= $limit) {
                    return false;
                }
                if ($this->option('only-missing') && isset($media->sizes['small'], $media->sizes[ImageProcessor::ORIGINAL])) {
                    return true;
                }

                if ($this->option('sync')) {
                    $processor->regenerate($media) ?: $failed++;
                } else {
                    RegenerateMediaImagesJob::dispatch($media->id);
                }
                $count++;

                return true;
            }, 200);

        $this->info(($this->option('sync') ? 'Regenerated ' : 'Queued ').$count.' images.'.($failed > 0 ? " {$failed} failed (source file missing or unreadable)." : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
