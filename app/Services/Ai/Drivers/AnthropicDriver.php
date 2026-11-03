<?php

namespace App\Services\Ai\Drivers;

use App\Models\AiProvider;
use App\Services\Ai\AiException;
use App\Services\Ai\AiResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Anthropic (Claude): API پیام‌ها (Messages) با قالب خودش، نه OpenAI.
 * از پایه‌ی OpenAiCompatibleDriver فقط پیام‌های خطا و تابع کمکی را به ارث می‌برد.
 */
class AnthropicDriver extends OpenAiCompatibleDriver
{
    private const VERSION = '2023-06-01';

    public function key(): string
    {
        return 'anthropic';
    }

    public function label(): string
    {
        return 'Anthropic (Claude)';
    }

    public function defaultModel(): string
    {
        return 'claude-haiku-5-5';
    }

    protected function baseUrl(): string
    {
        return 'https://api.anthropic.com/v1';
    }

    public function chat(AiProvider $provider, string $system, string $user, int $maxTokens = 1024): AiResult
    {
        $key = $provider->plainKey();
        if ($key === null) {
            throw new AiException('کلید API این ارائه‌دهنده ثبت نشده است.');
        }

        try {
            $response = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => self::VERSION])
                ->acceptJson()
                ->timeout(static::TIMEOUT)
                ->connectTimeout(static::CONNECT_TIMEOUT)
                ->post($this->baseUrl().'/messages', [
                    'model' => $provider->model,
                    'max_tokens' => $maxTokens,
                    'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $user]],
                ]);
        } catch (ConnectionException) {
            throw new AiException('اتصال به سرویس '.$this->label().' ممکن نشد یا زمان پاسخ تمام شد.');
        } catch (Throwable) {
            throw new AiException('درخواست به سرویس '.$this->label().' انجام نشد.');
        }

        if (! $response->successful()) {
            throw new AiException($this->httpError($response, $key));
        }

        $text = $response->json('content.0.text');
        if (! is_string($text) || trim($text) === '') {
            throw new AiException('پاسخ سرویس '.$this->label().' خالی یا نامعتبر بود.');
        }

        return new AiResult(
            text: $text,
            tokensIn: (int) $response->json('usage.input_tokens', 0),
            tokensOut: (int) $response->json('usage.output_tokens', 0),
        );
    }
}
