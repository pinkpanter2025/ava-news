<?php

namespace App\Console\Commands;

use App\Enums\AiJobStatus;
use App\Models\AiJob;
use App\Models\News;
use App\Services\Ai\AiReadiness;
use App\Services\Ai\Pipeline\AiBudget;
use App\Services\Ai\Pipeline\AiPipeline;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * بازنویسی خبرهای «متن خام منبع» با هوش مصنوعی واقعی (بعد از ثبت کلید ارائه‌دهنده).
 * کارها در صف سرویس می‌روند و نتیجه را همان خط تولید (ava:ai-pipeline، هر دقیقه) می‌گیرد: خبر به
 * «منتظر تأیید + نیاز به آپلود» می‌رود و قفل انتشارش برداشته می‌شود. سقف هزینه‌ی روزانه رعایت می‌شود.
 */
class RewriteRawNewsCommand extends Command
{
    protected $signature = 'ava:rewrite-raw-news
        {--limit= : فقط این تعداد خبر}
        {--dry-run : فقط شمارش، بدون ارسال به سرویس}';

    protected $description = 'Rewrite raw-source RSS news with the real AI provider (queued; respects the daily budget)';

    public function handle(AiReadiness $readiness, AiPipeline $pipeline, AiBudget $budget): int
    {
        if (! $readiness->realProviderReady()) {
            $this->error('ارائه‌دهنده‌ی واقعی با کلید ثبت‌شده آماده نیست. ابتدا در «تنظیمات هوش مصنوعی» کلید را ثبت و آزمایش کنید.');

            return self::FAILURE;
        }

        $query = News::query()
            ->where('is_raw_source', true)
            ->whereNotNull('rss_item_id')
            // خبری که کارش همین حالا در انتظار نتیجه است دوباره فرستاده نمی‌شود
            ->whereNotIn('rss_item_id', AiJob::query()->where('status', AiJobStatus::Pending)->whereNotNull('rss_item_id')->select('rss_item_id'))
            ->with('rssItem')
            ->orderBy('id');

        $total = (clone $query)->count();
        $limit = is_numeric($this->option('limit')) ? max(1, (int) $this->option('limit')) : null;
        $planned = $limit === null ? $total : min($total, $limit);

        $this->info("خبر «متن خام منبع»: {$total} | در این اجرا: {$planned}".($this->option('dry-run') ? ' (dry-run؛ چیزی فرستاده نشد)' : ''));

        if ($this->option('dry-run') || $planned === 0) {
            return self::SUCCESS;
        }

        $sent = 0;
        $batch = max(1, (int) config('automation.ai.batch_size', 5));

        foreach ($query->limit($planned)->get()->chunk($batch) as $chunk) {
            if ($budget->exhausted()) {
                $this->warn('سقف هزینه‌ی روزانه‌ی هوش مصنوعی رسید؛ فردا دوباره اجرا کنید.');
                break;
            }

            $items = $chunk->map(function (News $news) {
                $item = $news->rssItem;
                if ($item === null) {
                    return null;
                }

                // متن کامل‌تر (از صفحه‌ی منبع) ورودی بازنویسی می‌شود
                $full = trim(strip_tags(str_replace(['</p>', '<br>'], "\n", (string) $news->getTranslation('body', 'fa'))));
                if (Str::length($full) > Str::length((string) $item->original_body)) {
                    $item->original_body = $full;
                    $item->save();
                }

                return $item;
            })->filter()->values();

            $sent += $pipeline->dispatchItems(new Collection($items->all()));
        }

        $this->info("به صف بازنویسی رفت: {$sent} خبر. نتیجه را خط تولید (ava:ai-pipeline) می‌گیرد.");

        return self::SUCCESS;
    }
}
