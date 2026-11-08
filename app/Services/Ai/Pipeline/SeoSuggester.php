<?php

namespace App\Services\Ai\Pipeline;

use App\Enums\AiJobStatus;
use App\Enums\AiJobType;
use App\Filament\Pages\AiSettings;
use App\Models\AiJob;
use App\Services\Ai\AiPrompts;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\Ai\Service\AiServiceException;
use RuntimeException;

/**
 * «پیشنهاد سئو» برای خبر در فرم خبر (دستی و خودکار): عنوان و توضیح سئو، کلمه‌ی کلیدی، نامک، برچسب و متن alt تصویر.
 *
 * فقط پیشنهاد برمی‌گرداند؛ جایگزینی را خبرنگار مورد‌به‌مورد انجام می‌دهد. سقف هزینه‌ی روزانه رعایت می‌شود
 * و هر درخواست با هزینه‌اش در «کارهای هوش مصنوعی» ثبت می‌شود.
 */
class SeoSuggester
{
    /** کلیدهای پیشنهاد به ترتیب نمایش */
    public const FIELDS = ['seo_title', 'seo_description', 'focus_keyword', 'slug', 'tags', 'image_alt'];

    public function __construct(
        private readonly AiServiceClient $client,
        private readonly PromptCompiler $compiler,
        private readonly AiBudget $budget,
        private readonly AiCostCalculator $costs,
        private readonly RemoteJobWaiter $waiter,
    ) {}

    /**
     * @param  array{title: string, body: string, lead?: string, tags?: list<string>}  $source
     * @return array{seo_title: string, seo_description: string, focus_keyword: string, slug: string, tags: list<string>, image_alt: string}
     *
     * @throws RuntimeException پیام فارسی برای نمایش به خبرنگار
     */
    public function suggest(array $source, string $locale): array
    {
        if (trim($source['title']) === '' || trim(strip_tags($source['body'])) === '') {
            throw new RuntimeException('برای پیشنهاد سئو، اول تیتر و متن خبر را بنویسید.');
        }

        if (! $this->client->isConfigured()) {
            throw new RuntimeException('سرویس هوش مصنوعی تنظیم نشده است؛ پیشنهاد سئو فعلاً ممکن نیست.');
        }

        if ($this->budget->exhausted()) {
            throw new RuntimeException('سقف هزینه‌ی روزانه‌ی هوش مصنوعی تمام شده است؛ پیشنهاد سئو تا فردا ممکن نیست.');
        }

        $provider = AiSettings::activeProvider();
        $model = AiSettings::activeModel($provider);
        $source['body'] = mb_substr(trim(strip_tags($source['body'])), 0, 6000);

        try {
            $remoteId = $this->client->submit([
                'provider' => $provider,
                'model' => $model,
                'task' => 'seo',
                'locale' => $locale === 'en' ? 'en' : 'fa',
                'source' => $source,
                'categories' => [],
                'instructions' => $this->compiler->compileStage(AiPrompts::SEO, $source),
            ]);
            $remote = $this->waiter->wait($remoteId);
        } catch (AiServiceException $exception) {
            throw new RuntimeException($exception->getMessage());
        }

        $job = $this->record($remote, $provider, $model, $remoteId);
        $this->waiter->acknowledge($remoteId);

        if ($job->status === AiJobStatus::Failed || ! is_array($remote['result'] ?? null)) {
            throw new RuntimeException('پیشنهاد سئو ساخته نشد: '.$job->error);
        }

        return $this->normalize($remote['result']);
    }

    /**
     * @param  array<string, mixed>  $remote
     */
    private function record(array $remote, string $provider, string $model, string $remoteId): AiJob
    {
        $usage = is_array($remote['usage'] ?? null) ? $remote['usage'] : [];
        $job = new AiJob;
        $job->type = AiJobType::Seo;
        $job->provider = $provider;
        $job->model = $model;
        $job->remote_id = $remoteId;
        $job->tokens_in = (int) ($usage['tokens_in'] ?? 0);
        $job->tokens_out = (int) ($usage['tokens_out'] ?? 0);
        $job->cost = number_format($this->costs->cost($model, $job->tokens_in, $job->tokens_out), 6, '.', '');

        if (($remote['status'] ?? '') === 'done' && is_array($remote['result'] ?? null)) {
            $job->status = AiJobStatus::Completed;
        } else {
            $job->status = AiJobStatus::Failed;
            $job->error = mb_substr((string) ($remote['error'] ?? 'پاسخ در مهلت مجاز نرسید.'), 0, 500);
        }

        $job->save();

        return $job;
    }

    /**
     * خروجی سرویس به شکل ثابت (متن‌ها بدون تگ و کوتاه‌شده؛ سرویس هم یک‌بار پاک‌سازی کرده است).
     *
     * @param  array<string, mixed>  $result
     * @return array{seo_title: string, seo_description: string, focus_keyword: string, slug: string, tags: list<string>, image_alt: string}
     */
    private function normalize(array $result): array
    {
        $text = fn (string $key, int $max): string => is_string($result[$key] ?? null) ? mb_substr(trim(strip_tags($result[$key])), 0, $max) : '';
        $tags = [];
        foreach (is_array($result['tags'] ?? null) ? $result['tags'] : [] as $tag) {
            if (is_string($tag) && trim($tag) !== '' && count($tags) < 5) {
                $tags[] = mb_substr(trim(strip_tags($tag)), 0, 40);
            }
        }

        return [
            'seo_title' => $text('seo_title', 255),
            'seo_description' => $text('seo_description', 500),
            'focus_keyword' => $text('focus_keyword', 100),
            'slug' => $text('slug', 120),
            'tags' => $tags,
            'image_alt' => $text('image_alt', 255),
        ];
    }
}
