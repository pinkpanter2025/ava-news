<?php

namespace App\Services\Ai\Pipeline;

use App\Enums\AiJobStatus;
use App\Enums\AiJobType;
use App\Enums\RssItemStatus;
use App\Filament\Pages\AiSettings;
use App\Models\AiJob;
use App\Models\Category;
use App\Models\News;
use App\Models\RssItem;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\Ai\Service\AiServiceException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * خط تولید: خبر خام (rss_items) ← سرویس هوش مصنوعی ← خبر «منتظر تأیید».
 *
 * دو مرحله‌ی مستقل: dispatch (فرستادن خبرهای خام جدید) و collect (گرفتن نتیجه‌ها). سایت نتیجه را خودش می‌پرسد (pull).
 * اگر سرویس قطع باشد هیچ کاری از بین نمی‌رود: خبر خام «جدید» می‌ماند و کارهای ارسال‌شده «در انتظار» می‌مانند و دفعه‌ی بعد ادامه می‌یابند.
 */
class AiPipeline
{
    public function __construct(
        private readonly AiServiceClient $client,
        private readonly AutoNewsCreator $creator,
        private readonly AiCostCalculator $costs,
        private readonly AiBudget $budget,
        private readonly PromptCompiler $compiler,
        private readonly RawSourceNewsCreator $rawCreator,
    ) {}

    /**
     * وقتی ارائه‌دهنده‌ی واقعی با کلید نیست: خبرهای خام جدید به‌جای بازنویسی، «متن خام منبع – نیاز به بازنویسی» (غیرقابل انتشار) می‌شوند.
     * خبرِ همین آیتم اگر قبلاً ساخته شده باشد دوباره ساخته نمی‌شود. خطای یک آیتم بقیه را متوقف نمی‌کند.
     *
     * @return int تعداد خبر خام ساخته‌شده
     */
    public function createRawFromNew(): int
    {
        $created = 0;

        $items = RssItem::query()
            ->with('feed')
            ->where('status', RssItemStatus::New)
            ->orderBy('id')
            ->limit(max(1, (int) config('automation.ai.raw_batch_size', 10)))
            ->get();

        foreach ($items as $item) {
            try {
                if (! News::query()->where('rss_item_id', $item->id)->exists()) {
                    $this->rawCreator->create($item);
                    $created++;
                }

                $item->status = RssItemStatus::Processed;
            } catch (Throwable $exception) {
                Log::warning('Raw source news could not be created', ['rss_item_id' => $item->id, 'error' => mb_substr($exception->getMessage(), 0, 200)]);
                $item->status = RssItemStatus::Failed;
            }

            $item->save();
        }

        return $created;
    }

    /**
     * ارسال خبرهای خام جدید به سرویس.
     *
     * @return int تعداد کار ارسال‌شده
     */
    public function dispatchNew(): int
    {
        if (! $this->client->isConfigured()) {
            return 0;
        }

        // سقف هزینه‌ی روزانه: کار تازه تا روز بعد فرستاده نمی‌شود (داشبورد قرمز می‌شود)؛ هر روز فقط یک هشدار لاگ می‌شود
        if ($this->budget->exhausted()) {
            if (Cache::add('ai:budget-warning:'.now()->toDateString(), true, now()->endOfDay())) {
                Log::warning('AI daily budget reached; new jobs are paused until tomorrow', ['limit' => $this->budget->limit(), 'spent' => $this->budget->spentToday()]);
            }

            return 0;
        }

        $items = RssItem::query()
            ->where('status', RssItemStatus::New)
            ->orderBy('id')
            ->limit(max(1, (int) config('automation.ai.batch_size', 5)))
            ->get();

        return $this->dispatchItems($items);
    }

    /**
     * ارسال آیتم‌های داده‌شده به سرویس (هم برای خبر خام جدید و هم برای بازنویسی خبرهای «متن خام منبع»).
     *
     * @param  Collection<int, RssItem>  $items
     * @return int تعداد کار ارسال‌شده
     */
    public function dispatchItems(Collection $items): int
    {
        if (! $this->client->isConfigured()) {
            return 0;
        }

        $provider = AiSettings::activeProvider();
        $model = AiSettings::activeModel($provider);
        $categories = $this->categories();
        $sent = 0;

        foreach ($items as $item) {
            try {
                $remoteId = $this->client->submit([
                    'provider' => $provider,
                    'model' => $model,
                    'source' => ['title' => $item->original_title, 'body' => (string) $item->original_body],
                    'categories' => $categories,
                    // دستور هر مرحله + قوانین تحریریه با متغیرهای همین خبر ({title}، {body}، ...)
                    'instructions' => $this->compiler->compile(['title' => $item->original_title, 'body' => (string) $item->original_body]),
                ]);
            } catch (AiServiceException $exception) {
                // سرویس در دسترس نیست: بقیه را هم امتحان نمی‌کنیم؛ دفعه‌ی بعد ادامه می‌یابد
                Log::warning('AI service unavailable while dispatching', ['error' => $exception->getMessage()]);
                break;
            }

            $job = new AiJob;
            $job->rss_item_id = $item->id;
            $job->type = AiJobType::Rewrite;
            $job->status = AiJobStatus::Pending;
            $job->remote_id = $remoteId;
            $job->provider = $provider;
            $job->model = $model;
            $job->save();

            $item->status = RssItemStatus::Processing;
            $item->save();
            $sent++;
        }

        return $sent;
    }

    /**
     * گرفتن نتیجه‌ی کارهای در انتظار و ساخت خبر.
     *
     * @return int تعداد خبر ساخته‌شده
     */
    public function collect(): int
    {
        if (! $this->client->isConfigured()) {
            return 0;
        }

        $created = 0;
        $jobs = AiJob::query()
            ->where('status', AiJobStatus::Pending)
            ->whereNotNull('remote_id')
            ->with('rssItem.feed')
            ->orderBy('id')
            ->limit(max(1, (int) config('automation.ai.collect_limit', 20)))
            ->get();

        foreach ($jobs as $job) {
            try {
                $remote = $this->client->fetch((string) $job->remote_id);
            } catch (AiServiceException $exception) {
                Log::warning('AI service unavailable while collecting', ['job_id' => $job->id, 'error' => $exception->getMessage()]);

                // مهلت کلی کار: کار خیلی قدیمی گیرکرده است
                if ($job->created_at !== null && $job->created_at->lt(now()->subMinutes((int) config('automation.ai.job_timeout_minutes', 120)))) {
                    $this->fail($job, 'مهلت انجام کار تمام شد.');
                }

                break;
            }

            $status = (string) ($remote['status'] ?? '');
            $usage = is_array($remote['usage'] ?? null) ? $remote['usage'] : [];
            $job->tokens_in = (int) ($usage['tokens_in'] ?? 0);
            $job->tokens_out = (int) ($usage['tokens_out'] ?? 0);
            // هزینه با قیمت همان مدلی که کار با آن فرستاده شد (حتی کار ناموفق، چون توکن مصرف شده)
            $job->cost = number_format($this->costs->cost((string) $job->model, $job->tokens_in, $job->tokens_out), 6, '.', '');

            if ($status === 'done' && is_array($remote['result'] ?? null)) {
                $created += $this->finish($job, $remote['result']) ? 1 : 0;
            } elseif ($status === 'failed') {
                $this->fail($job, (string) ($remote['error'] ?? 'سرویس خطا برگرداند.'));
                $this->acknowledge($job);
            } elseif ($job->created_at !== null && $job->created_at->lt(now()->subMinutes((int) config('automation.ai.job_timeout_minutes', 120)))) {
                $this->fail($job, 'مهلت انجام کار تمام شد.');
            } else {
                // هنوز صف یا در حال انجام: فقط شمارش توکن (اگر هست) ذخیره می‌شود
                $job->save();
            }
        }

        return $created;
    }

    /** @param array<string, mixed> $result */
    private function finish(AiJob $job, array $result): bool
    {
        $item = $job->rssItem;

        try {
            if ($item === null) {
                throw new \RuntimeException('خبر خام این کار پیدا نشد.');
            }

            // آیتمی که «متن خام منبع» دارد: همان خبر بازنویسی و قفلش برداشته می‌شود (خبر دوم ساخته نمی‌شود)
            $raw = News::query()->where('rss_item_id', $item->id)->where('is_raw_source', true)->first();
            $news = $raw !== null ? $this->creator->rewrite($raw, $result) : $this->creator->create($item, $result);
        } catch (Throwable $exception) {
            $this->fail($job, $exception->getMessage());
            $this->acknowledge($job);
            Log::error('AI pipeline could not create news', ['job_id' => $job->id, 'error' => $exception->getMessage()]);

            return false;
        }

        $job->news_id = $news->id;
        $job->status = AiJobStatus::Completed;
        $job->error = null;
        $job->save();

        $item->status = RssItemStatus::Processed;
        $item->save();
        $this->acknowledge($job);

        return true;
    }

    /** خطا: کار ناموفق؛ خبر خام تا سقف تلاش دوباره «جدید» می‌شود، بعد «ناموفق» */
    private function fail(AiJob $job, string $message): void
    {
        $job->status = AiJobStatus::Failed;
        $job->error = mb_substr($message, 0, 500);
        $job->save();

        $item = $job->rssItem;
        if ($item !== null) {
            $attempts = AiJob::query()->where('rss_item_id', $item->id)->count();
            $item->status = $attempts >= (int) config('automation.ai.max_attempts', 3) ? RssItemStatus::Failed : RssItemStatus::New;
            $item->save();
        }

        Log::warning('AI job failed', ['job_id' => $job->id, 'error' => $job->error]);
    }

    /** پاک کردن نتیجه از سرویس؛ خطایش مهم نیست (سرویس خودش بعد از مهلت پاک می‌کند) */
    private function acknowledge(AiJob $job): void
    {
        try {
            $this->client->acknowledge((string) $job->remote_id);
        } catch (AiServiceException) {
            // نادیده
        }
    }

    /** @return list<array{slug: string, name: string}> */
    private function categories(): array
    {
        $list = [];
        foreach (Category::query()->publiclyVisible()->orderBy('sort_order')->get(['id', 'name', 'slug']) as $category) {
            $list[] = ['slug' => (string) $category->getTranslation('slug', 'fa', false), 'name' => (string) $category->getTranslation('name', 'fa', false)];
        }

        return $list;
    }
}
