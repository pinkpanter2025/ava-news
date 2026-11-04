<?php

namespace App\Services\Ai\Service;

use AvaAi\Signer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * مشتری سرویس هوش مصنوعی مستقل (ai-service/).
 *
 * جهت ارتباط: فقط سایت به سرویس درخواست می‌زند (ارسال کار، پرسیدن نتیجه، تأیید دریافت)؛ سرویس هرگز به سایت
 * درخواست نمی‌زند. هر درخواست با HMAC و کلید مشترک (env) امضا می‌شود. کلید API ارائه‌دهنده‌ها در سایت نیست.
 */
class AiServiceClient
{
    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && (string) config('automation.ai.secret') !== '';
    }

    /**
     * @return array{ok: bool, providers: array<string, bool>}
     *
     * @throws AiServiceException
     */
    public function ping(): array
    {
        $data = $this->request('GET', '/v1/ping');

        return ['ok' => (bool) ($data['ok'] ?? false), 'providers' => is_array($data['providers'] ?? null) ? $data['providers'] : []];
    }

    /**
     * ارسال یک کار؛ شناسه‌ی کار روی سرویس را برمی‌گرداند.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws AiServiceException
     */
    public function submit(array $payload): string
    {
        $data = $this->request('POST', '/v1/jobs', $payload);
        $id = $data['id'] ?? null;

        if (! is_string($id) || preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            throw new AiServiceException('پاسخ سرویس شناسه‌ی کار ندارد.');
        }

        return $id;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AiServiceException
     */
    public function fetch(string $remoteId): array
    {
        return $this->request('GET', '/v1/jobs/'.$remoteId);
    }

    /**
     * بعد از دریافت نتیجه، سرویس آن را پاک می‌کند (متن خبر روی سرور خارجی نمی‌ماند).
     *
     * @throws AiServiceException
     */
    public function acknowledge(string $remoteId): void
    {
        $this->request('DELETE', '/v1/jobs/'.$remoteId, null, [404]);
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  list<int>  $tolerated  کدهای وضعیتی که خطا حساب نمی‌شوند
     * @return array<string, mixed>
     *
     * @throws AiServiceException
     */
    private function request(string $method, string $path, ?array $json = null, array $tolerated = []): array
    {
        if (! $this->isConfigured()) {
            throw new AiServiceException('آدرس یا کلید مشترک سرویس هوش مصنوعی در env تنظیم نشده است.');
        }

        $body = $json === null ? '' : (string) json_encode($json, JSON_UNESCAPED_UNICODE);
        $headers = Signer::headers((string) config('automation.ai.secret'), $method, $path, $body);

        try {
            $response = $this->http($headers)->send($method, $this->baseUrl().$path, $json === null ? [] : ['body' => $body]);
        } catch (ConnectionException) {
            throw new AiServiceException('سرویس هوش مصنوعی در دسترس نیست.');
        }

        if (in_array($response->status(), $tolerated, true)) {
            return [];
        }

        if ($response->status() === 401) {
            throw new AiServiceException('سرویس امضای سایت را نپذیرفت (کلید مشترک یا ساعت سرور را بررسی کنید).');
        }

        if ($response->status() === 429) {
            throw new AiServiceException('سرویس هوش مصنوعی موقتاً درخواست‌ها را محدود کرده است.');
        }

        $data = $response->json();
        if (! $response->successful() || ! is_array($data)) {
            throw new AiServiceException('سرویس هوش مصنوعی پاسخ نامعتبر داد (کد '.$response->status().').');
        }

        return $data;
    }

    /** @param array<string, string> $headers */
    private function http(array $headers): PendingRequest
    {
        return Http::withHeaders($headers)
            ->withOptions(['allow_redirects' => false])
            ->timeout(max(1, (int) config('automation.ai.timeout', 10)))
            ->acceptJson()
            ->contentType('application/json');
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('automation.ai.url'), '/');
    }
}
