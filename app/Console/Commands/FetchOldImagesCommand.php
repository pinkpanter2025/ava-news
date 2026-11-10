<?php

namespace App\Console\Commands;

use App\Jobs\FetchOldImageJob;
use App\Models\ImportMapEntry;
use App\Models\Redirect;
use App\Services\Import\OldSite\OldImageFetcher;
use App\Services\Import\OldSite\OldImagePlanner;
use App\Services\Import\OldSite\OldSiteThrottle;
use App\Services\Import\SqliteBackupSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * دانلود عکس خبرهای «واردشده از بکاپ» از سایت قبلی خودمان (bartarnews.com؛ استثنای مصوبه‌ی دانلود از اینترنت، فقط همین دامنه).
 * اجرا در صف (worker لازم است) یا با --sync همین‌جا؛ قابل ادامه بعد از قطع؛ --dry-run هیچ درخواستی نمی‌فرستد.
 */
class FetchOldImagesCommand extends Command
{
    protected $signature = 'ava:fetch-old-images
        {--source= : فایل بکاپ sqlite3 (برای خواندن مسیر عکس هر خبر)}
        {--dry-run : فقط برنامه و آدرس‌ها، بدون درخواست و بدون نوشتن}
        {--limit= : فقط این تعداد خبر}
        {--sync : همین‌جا و پشت‌سرهم اجرا شود (بدون worker)}
        {--retry-failed : خبرهای ناموفق قبلی دوباره امتحان شوند}
        {--report : فقط گزارش وضعیت فعلی}';

    protected $description = 'Download feature images of imported news from our own previous site (bartarnews.com only), resumable and rate limited';

    public function handle(OldImagePlanner $planner, OldSiteThrottle $throttle, OldImageFetcher $fetcher): int
    {
        if ($this->option('report')) {
            $this->printStats();

            return self::SUCCESS;
        }

        $path = (string) $this->option('source');
        if ($path === '') {
            $this->error('مسیر فایل بکاپ را با --source بدهید.');

            return self::INVALID;
        }

        try {
            $source = SqliteBackupSource::open($path);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $limit = is_numeric($this->option('limit')) ? (int) $this->option('limit') : null;

        try {
            $plan = $planner->plan($source, $limit, (bool) $this->option('retry-failed'), persist: ! $dry);
        } finally {
            $source->close();
        }

        $this->info(($dry ? '[dry-run] ' : '').'برنامه: '.json_encode($plan['counts'], JSON_UNESCAPED_UNICODE));
        foreach ($plan['samples'] as $sample) {
            $this->line('  آدرس واقعی نمونه: '.$sample);
        }

        $removed = $this->fixRedirects($dry);
        $removed > 0 && $this->warn(($dry ? 'حذف می‌شد: ' : 'حذف شد: ').$removed.' ریدایرکت حدسی /article/{slug} (آدرس واقعی از نوع /?article={شناسه} است؛ ریدایرکت آن با middleware انجام می‌شود).');

        if ($dry) {
            $this->warn('dry-run بود؛ درخواستی فرستاده نشد.');

            return self::SUCCESS;
        }

        $throttle->reset();

        if ($this->option('sync')) {
            $this->runInline($plan['pending'], $fetcher, $throttle);
        } else {
            foreach ($plan['pending'] as $id) {
                FetchOldImageJob::dispatch($id);
            }
            $this->info(count($plan['pending']).' کار در صف قرار گرفت؛ worker صف را اجرا کنید (php artisan queue:work). وضعیت: ava:fetch-old-images --report');
        }

        $this->printStats();

        return self::SUCCESS;
    }

    /** @param list<int> $ids */
    private function runInline(array $ids, OldImageFetcher $fetcher, OldSiteThrottle $throttle): void
    {
        $done = 0;
        foreach ($ids as $index => $id) {
            if ($throttle->haltedSeconds() > 0) {
                $this->warn('توقف خودکار به‌خاطر خطاهای پشت‌سرهم؛ بعد از چند دقیقه با همین دستور ادامه دهید.');

                return;
            }

            $entry = ImportMapEntry::query()->find($id);
            if ($entry === null) {
                continue;
            }

            try {
                $fetcher->fetch($entry);
                $throttle->success();
            } catch (Throwable $exception) {
                $throttle->failure();
                $this->warn('  خطای گذرا برای '.$entry->source_key.': '.mb_substr($exception->getMessage(), 0, 80));
            }

            $done++;
            if ($done % 25 === 0) {
                $this->line('  '.$done.' / '.count($ids));
            }
        }
    }

    /** ریدایرکت‌های حدسی /article/{slug} که ورود ساخته بود (آدرس واقعی فرق دارد) */
    private function fixRedirects(bool $dry): int
    {
        $entries = ImportMapEntry::query()->where('entity', 'redirect')->where('created', true);
        $ids = $entries->pluck('target_id')->all();
        if ($ids === [] || $dry) {
            return count($ids);
        }

        DB::transaction(function () use ($ids): void {
            Redirect::query()->whereIn('id', $ids)->delete();
            ImportMapEntry::query()->where('entity', 'redirect')->where('created', true)->delete();
        });

        return count($ids);
    }

    private function printStats(): void
    {
        $counts = [];
        $reasons = [];

        // cursor بدون مرتب‌سازی: مرتب‌سازی ردیف‌های دارای ستون JSON روی MySQL با حافظه‌ی کم خطا می‌داد
        foreach (ImportMapEntry::query()->where('entity', 'news')->where('created', true)->select('id', 'meta')->cursor() as $entry) {
            $status = (string) ($entry->meta['status'] ?? 'unplanned');
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            if (isset($entry->meta['reason'])) {
                $key = $status.': '.$entry->meta['reason'];
                $reasons[$key] = ($reasons[$key] ?? 0) + 1;
            }
        }

        $this->table(['وضعیت', 'تعداد'], array_map(fn (string $k, int $v): array => [$k, $v], array_keys($counts), $counts));
        foreach ($reasons as $reason => $count) {
            $this->line('  '.$reason.' = '.$count);
        }
    }
}
