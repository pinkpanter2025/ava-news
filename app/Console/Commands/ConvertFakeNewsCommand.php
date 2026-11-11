<?php

namespace App\Console\Commands;

use App\Models\AiJob;
use App\Models\News;
use App\Services\Ai\Pipeline\RawSourceNewsCreator;
use Illuminate\Console\Command;
use Throwable;

/**
 * تبدیل خبرهایی که با ارائه‌دهنده‌ی fake ساخته شده‌اند (متن «آزمایشی») به «متن خام منبع – نیاز به بازنویسی».
 * تیتر، لید و متن کامل از آیتم RSS خود خبر (و در صورت خلاصه بودن، صفحه‌ی منبع؛ فقط متن) جایگزین می‌شود؛ خبر قفل می‌شود.
 * قابل ادامه بعد از قطع: خبرِ تبدیل‌شده دوباره انتخاب نمی‌شود. --dry-run فقط شمارش می‌کند.
 */
class ConvertFakeNewsCommand extends Command
{
    protected $signature = 'ava:convert-fake-news
        {--dry-run : فقط شمارش}
        {--no-fetch : متن کامل از صفحه‌ی منبع خوانده نشود (فقط متن RSS)}
        {--limit= : فقط این تعداد خبر}';

    protected $description = 'Replace fake-provider test text of RSS news with the raw source text and lock them from publishing';

    public function handle(RawSourceNewsCreator $creator): int
    {
        $query = News::query()
            ->where('is_raw_source', false)
            ->whereNotNull('rss_item_id')
            ->whereIn('id', AiJob::query()->where('provider', 'fake')->whereNotNull('news_id')->select('news_id'))
            ->with('rssItem.feed')
            ->orderBy('id');

        $total = (clone $query)->count();
        $limit = is_numeric($this->option('limit')) ? max(1, (int) $this->option('limit')) : null;

        $this->info('خبر ساخته‌شده با fake و تبدیل‌نشده: '.$total.($this->option('dry-run') ? ' (dry-run؛ چیزی تغییر نکرد)' : ''));

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $converted = 0;
        $failed = 0;

        foreach ($limit === null ? $query->lazyById(50) : $query->limit($limit)->get() as $news) {
            $item = $news->rssItem;
            if ($item === null) {
                $failed++;

                continue;
            }

            try {
                $creator->convert($news, $item, ! $this->option('no-fetch'));
                $converted++;
            } catch (Throwable $exception) {
                $failed++;
                report($exception);
                $this->warn("خبر {$news->id}: ".mb_substr($exception->getMessage(), 0, 100));
            }

            if (($converted + $failed) % 25 === 0) {
                $this->line("پیشرفت: {$converted} تبدیل شد، {$failed} ناموفق");
            }
        }

        $this->info("تمام شد: {$converted} خبر تبدیل شد، {$failed} ناموفق.");

        return self::SUCCESS;
    }
}
