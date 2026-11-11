<?php

declare(strict_types=1);

namespace AvaAi\Providers;

use AvaAi\Config;
use AvaAi\KeyVault;

/**
 * پایه‌ی ارائه‌دهنده‌های HTTP: درخواست JSON با curl، تایم‌اوت و بدون نشت کلید در پیام خطا.
 */
abstract class HttpProvider implements Provider
{
    public function __construct(protected readonly Config $config, protected readonly ?KeyVault $vault = null) {}

    /** نام متغیر env کلید (برای وضعیت پنل) */
    public function envKeyName(): string
    {
        return $this->keyName();
    }

    /** نام متغیر env کلید API */
    abstract protected function keyName(): string;

    public function isConfigured(): bool
    {
        return $this->key() !== '';
    }

    /** زمان‌بندی درخواست (ثانیه)؛ ارائه‌دهنده‌ی سفارشی مقدار خودش را دارد */
    protected function timeout(): int
    {
        return $this->config->int('HTTP_TIMEOUT', 90);
    }

    /**
     * گزینه‌های اضافه‌ی curl برای یک آدرس (ارائه‌دهنده‌ی سفارشی IP بررسی‌شده را پین می‌کند).
     *
     * @return array<int, mixed>
     */
    protected function extraCurlOptions(string $url): array
    {
        return [];
    }

    /** کلید پنل (رمزنگاری‌شده) اولویت دارد؛ وگرنه متغیر env */
    protected function key(): string
    {
        return $this->vault?->find($this->name()) ?? $this->config->get($this->keyName());
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ProviderException
     */
    protected function postJson(string $url, array $headers, array $payload): array
    {
        if (! $this->isConfigured()) {
            throw new ProviderException('کلید API این ارائه‌دهنده روی سرویس تنظیم نشده است.');
        }

        $curl = curl_init($url);
        $lines = ['Content-Type: application/json', 'Accept: application/json'];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeout(),
            CURLOPT_FOLLOWLOCATION => false,
        ] + $this->extraCurlOptions($url));

        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if (! is_string($body)) {
            throw new ProviderException('اتصال به ارائه‌دهنده ممکن نشد یا زمان پاسخ تمام شد.');
        }

        $decoded = json_decode($body, true);

        if ($status < 200 || $status >= 300 || ! is_array($decoded)) {
            // فقط کد وضعیت؛ بدنه‌ی خطا ممکن است جزئیات حساب را داشته باشد
            throw new ProviderException('ارائه‌دهنده خطا برگرداند (کد '.$status.').');
        }

        return $decoded;
    }
}
