<?php

namespace App\Services\Ai\Pipeline;

use App\Enums\AiJobStatus;
use App\Enums\AiJobType;
use App\Filament\Pages\AiSettings;
use App\Models\AiJob;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\Ai\Service\AiServiceException;
use RuntimeException;

/**
 * «آزمایش روی یک خبر نمونه»: دستورهای فعلی فرم (حتی ذخیره‌نشده) را روی یک خبر نمونه اجرا می‌کند و خروجی را برمی‌گرداند.
 *
 * هزینه‌ی آزمایش واقعی است: سقف روزانه رعایت می‌شود و کار با هزینه‌اش در «کارهای هوش مصنوعی» ثبت می‌شود.
 * هیچ خبری ساخته نمی‌شود و نتیجه فقط به همان صفحه برمی‌گردد.
 */
class PromptSampleRunner
{
    /** خبر نمونه‌ی داخلی برای وقتی که خبر خامی نیست */
    public const BUILTIN = [
        'title' => 'مجلس فردا طرح تازه‌ی مالیاتی را بررسی می‌کند',
        'body' => 'جلسه‌ی علنی مجلس فردا به بررسی طرح اصلاح قانون مالیات‌های مستقیم اختصاص دارد. به گفته‌ی سخنگوی هیئت‌رئیسه، طرح در کمیسیون اقتصادی با ۱۷ رأی موافق و ۹ رأی مخالف تصویب شده و اگر در صحن هم تأیید شود، از ابتدای سال مالی آینده اجرا می‌شود. منتقدان می‌گویند اجرای طرح بدون ارزیابی اثر بر تولیدکنندگان کوچک ممکن است فشار تازه‌ای ایجاد کند، اما موافقان آن را گامی برای شفاف‌سازی درآمدهای دولت می‌دانند.',
    ];

    public function __construct(
        private readonly AiServiceClient $client,
        private readonly PromptCompiler $compiler,
        private readonly AiBudget $budget,
        private readonly AiCostCalculator $costs,
    ) {}

    /**
     * @param  array{title: string, body: string}  $source
     * @param  array<string, string>  $prompts  دستورهای فعلی فرم (نوع ← متن) و قوانین تحریریه با کلید AiPrompts::RULES_KEY
     * @return array{result: array<string, mixed>, tokens_in: int, tokens_out: int, cost: float}
     *
     * @throws RuntimeException پیام فارسی
     */
    public function run(array $source, array $prompts): array
    {
        if (! $this->client->isConfigured()) {
            throw new RuntimeException('آدرس یا کلید مشترک سرویس هوش مصنوعی در env تنظیم نشده است.');
        }

        if ($this->budget->exhausted()) {
            throw new RuntimeException('سقف هزینه‌ی روزانه‌ی هوش مصنوعی تمام شده است؛ آزمایش تا فردا ممکن نیست.');
        }

        $provider = AiSettings::activeProvider();
        $model = AiSettings::activeModel($provider);

        try {
            $remoteId = $this->client->submit([
                'provider' => $provider,
                'model' => $model,
                'source' => $source,
                'categories' => [],
                'instructions' => $this->compiler->compile($source, $prompts),
            ]);
            $remote = $this->wait($remoteId);
        } catch (AiServiceException $exception) {
            throw new RuntimeException($exception->getMessage());
        }

        $job = new AiJob;
        $job->type = AiJobType::Rewrite;
        $job->provider = $provider;
        $job->model = $model;
        $job->remote_id = $remoteId;
        $usage = is_array($remote['usage'] ?? null) ? $remote['usage'] : [];
        $job->tokens_in = (int) ($usage['tokens_in'] ?? 0);
        $job->tokens_out = (int) ($usage['tokens_out'] ?? 0);
        $job->cost = number_format($this->costs->cost($model, $job->tokens_in, $job->tokens_out), 6, '.', '');

        if (($remote['status'] ?? '') !== 'done' || ! is_array($remote['result'] ?? null)) {
            $job->status = AiJobStatus::Failed;
            $job->error = mb_substr((string) ($remote['error'] ?? 'آزمایش در مهلت مجاز تمام نشد.'), 0, 500);
            $job->save();
            $this->acknowledge($remoteId);

            throw new RuntimeException('آزمایش ناموفق بود: '.$job->error);
        }

        $job->status = AiJobStatus::Completed;
        $job->save();
        $this->acknowledge($remoteId);

        return ['result' => $remote['result'], 'tokens_in' => $job->tokens_in, 'tokens_out' => $job->tokens_out, 'cost' => (float) $job->cost];
    }

    /**
     * تا آماده شدن نتیجه (یا پایان مهلت) هر نیم ثانیه می‌پرسد.
     *
     * @return array<string, mixed>
     *
     * @throws AiServiceException
     */
    private function wait(string $remoteId): array
    {
        $deadline = microtime(true) + max(1, (int) config('automation.ai.sample_wait_seconds', 25));

        do {
            $remote = $this->client->fetch($remoteId);
            if (in_array($remote['status'] ?? '', ['done', 'failed'], true)) {
                return $remote;
            }
            usleep(500_000);
        } while (microtime(true) < $deadline);

        return ['status' => 'timeout', 'usage' => []];
    }

    private function acknowledge(string $remoteId): void
    {
        try {
            $this->client->acknowledge($remoteId);
        } catch (AiServiceException) {
            // نتیجه خودش بعد از مهلت روی سرویس پاک می‌شود
        }
    }
}
