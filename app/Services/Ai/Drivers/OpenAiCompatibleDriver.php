<?php

namespace App\Services\Ai\Drivers;

use App\Models\AiProvider;
use App\Services\Ai\AiException;
use App\Services\Ai\AiResult;
use App\Services\Ai\Contracts\AiDriver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * پایه‌ی همه‌ی ارائه‌دهنده‌هایی که API سازگار با OpenAI (chat/completions) دارند: DeepSeek، OpenAI، Gemini.
 * درایور جدید از این کلاس ارث می‌برد و فقط key، label، defaultModel و baseUrl را می‌دهد.
 *
 * آدرس پایه ثابت و داخل کد است (نه ورودی دبیر)، پس مشکل SSRF ندارد؛ کلید فقط در هدر Authorization می‌رود.
 */
abstract class OpenAiCompatibleDriver implements AiDriver
{
    /** سقف زمان کل درخواست و اتصال (ثانیه) */
    protected const TIMEOUT = 40;

    protected const CONNECT_TIMEOUT = 8;

    /** سقف طول پیام خطای ارائه‌دهنده که نشان داده می‌شود */
    private const MAX_ERROR_LENGTH = 200;

    /** آدرس پایه‌ی API بدون اسلش پایانی، مثل https://api.deepseek.com */
    abstract protected function baseUrl(): string;

    /** مسیر endpoint گفتگو نسبت به baseUrl */
    protected function chatPath(): string
    {
        return '/chat/completions';
    }

    public function chat(AiProvider $provider, string $system, string $user, int $maxTokens = 1024): AiResult
    {
        $key = $provider->plainKey();
        if ($key === null) {
            throw new AiException('کلید API این ارائه‌دهنده ثبت نشده است.');
        }

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->timeout(static::TIMEOUT)
                ->connectTimeout(static::CONNECT_TIMEOUT)
                ->post($this->baseUrl().$this->chatPath(), [
                    'model' => $provider->model,
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $user],
                    ],
                    'max_tokens' => $maxTokens,
                    'stream' => false,
                ]);
        } catch (ConnectionException) {
            throw new AiException('اتصال به سرویس '.$this->label().' ممکن نشد یا زمان پاسخ تمام شد.');
        } catch (Throwable) {
            throw new AiException('درخواست به سرویس '.$this->label().' انجام نشد.');
        }

        if (! $response->successful()) {
            throw new AiException($this->httpError($response, $key));
        }

        $text = $response->json('choices.0.message.content');
        if (! is_string($text) || trim($text) === '') {
            throw new AiException('پاسخ سرویس '.$this->label().' خالی یا نامعتبر بود.');
        }

        return new AiResult(
            text: $text,
            tokensIn: (int) $response->json('usage.prompt_tokens', 0),
            tokensOut: (int) $response->json('usage.completion_tokens', 0),
        );
    }

    /** پیام خطای فارسی بر اساس کد HTTP، با ضمیمه‌ی کوتاه پیام ارائه‌دهنده (بدون کلید) */
    protected function httpError(Response $response, string $key): string
    {
        $base = match (true) {
            $response->status() === 401 || $response->status() === 403 => 'کلید API نامعتبر است یا دسترسی ندارد.',
            $response->status() === 402 => 'اعتبار حساب کافی نیست.',
            $response->status() === 404 => 'مدل یا آدرس سرویس پیدا نشد (نام مدل را بررسی کنید).',
            $response->status() === 429 => 'سقف تعداد درخواست یا اعتبار پر شده است.',
            $response->serverError() => 'سرویس '.$this->label().' موقتاً در دسترس نیست.',
            default => 'درخواست رد شد (کد '.$response->status().').',
        };

        $detail = $response->json('error.message');

        return is_string($detail) && $detail !== ''
            ? $base.' ('.$this->safeDetail($detail, $key).')'
            : $base;
    }

    /** پیام ارائه‌دهنده را کوتاه و بدون کلید می‌کند */
    protected function safeDetail(string $detail, string $key): string
    {
        $clean = str_replace($key, '***', $detail);
        $clean = (string) preg_replace('/\s+/u', ' ', strip_tags($clean));

        return Str::limit($clean, self::MAX_ERROR_LENGTH);
    }
}
