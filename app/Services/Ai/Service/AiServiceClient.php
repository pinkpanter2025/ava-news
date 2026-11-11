<?php

namespace App\Services\Ai\Service;

use App\Services\Ai\AiCatalog;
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
     * وضعیت کلید ارائه‌دهنده‌ها روی سرویس (فقط تنظیم‌شده، منبع و ۴ نویسه‌ی آخر).
     *
     * @return array{providers: array<string, array{configured: bool, source: string|null, last4: string|null}>, encryption: bool}
     *
     * @throws AiServiceException
     */
    public function keys(): array
    {
        $data = $this->request('GET', '/v1/keys');

        return ['providers' => is_array($data['providers'] ?? null) ? $data['providers'] : [], 'encryption' => (bool) ($data['encryption'] ?? false)];
    }

    /**
     * ثبت کلید ارائه‌دهنده روی سرویس: کلید فقط در بدنه‌ی همین درخواست امضاشده می‌رود و در سایت ذخیره یا لاگ نمی‌شود.
     * پیام خطا همیشه فارسی و ثابت است و هرگز بدنه‌ی درخواست را شامل نمی‌شود.
     *
     * @throws AiServiceException
     */
    public function saveKey(string $provider, #[\SensitiveParameter] string $apiKey): void
    {
        // کلید API فقط با https (یا روی همین سرور) فرستاده می‌شود؛ امضای HMAC بدنه را رمزنگاری نمی‌کند و روی http شنود می‌شود
        if (! $this->transportIsSecure()) {
            throw new AiServiceException('برای ثبت کلید، آدرس سرویس هوش مصنوعی باید https باشد (یا سرویس روی همین سرور).');
        }

        $this->request('PUT', '/v1/keys/'.$provider, ['key' => $apiKey]);
    }

    /** @throws AiServiceException */
    public function deleteKey(string $provider): void
    {
        $this->request('DELETE', '/v1/keys/'.$provider);
    }

    /**
     * آزمایش اتصال یک ارائه‌دهنده با کلید فعلی (چند توکن).
     *
     * @return array{ok: bool, error: string|null}
     *
     * @throws AiServiceException
     */
    public function testKey(string $provider, string $model): array
    {
        $payload = ['model' => $model];
        // ارائه‌دهنده‌ی سفارشی: تنظیم اتصال (آدرس، احراز هویت، هدرها) همراه درخواست امضاشده می‌رود
        $spec = AiCatalog::spec($provider, $model);
        $spec !== null && $payload['custom'] = $spec;

        $data = $this->request('POST', '/v1/keys/'.$provider.'/test', $payload);

        return ['ok' => (bool) ($data['ok'] ?? false), 'error' => isset($data['error']) ? (string) $data['error'] : null];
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
        $spec = AiCatalog::spec((string) ($payload['provider'] ?? ''), (string) ($payload['model'] ?? ''));
        $spec !== null && $payload['custom'] = $spec;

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
    private function request(string $method, string $path, #[\SensitiveParameter] ?array $json = null, array $tolerated = []): array
    {
        if (! $this->isConfigured()) {
            throw new AiServiceException('آدرس یا کلید مشترک سرویس هوش مصنوعی در env تنظیم نشده است.');
        }

        // سرویس کلید کوتاه را نمی‌پذیرد؛ پیام روشن به‌جای «امضا پذیرفته نشد»
        if (strlen((string) config('automation.ai.secret')) < Signer::MIN_SECRET_LENGTH) {
            throw new AiServiceException('کلید مشترک سرویس هوش مصنوعی (AI_SERVICE_SECRET) باید حداقل ۳۲ نویسه باشد.');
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

        // خطاهای شناخته‌شده‌ی سرویس با پیام فارسی ثابت (هرگز متن خام پاسخ یا درخواست)
        $known = [
            'key_encryption_not_configured' => 'روی سرویس KEY_ENCRYPTION_SECRET تنظیم نشده است؛ ذخیره‌ی کلید ممکن نیست.',
            'invalid_key' => 'کلید واردشده معتبر نیست (حداقل ۸ نویسه، بدون فاصله).',
            'provider_not_found' => 'این ارائه‌دهنده روی سرویس مجاز نیست.',
            'provider_not_allowed' => 'این ارائه‌دهنده روی سرویس مجاز نیست.',
        ];
        $error = $response->json('error');
        if (is_string($error) && isset($known[$error])) {
            throw new AiServiceException($known[$error]);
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

    /** https، یا http فقط وقتی سرویس روی همین سرور است (loopback) */
    private function transportIsSecure(): bool
    {
        $scheme = strtolower((string) parse_url($this->baseUrl(), PHP_URL_SCHEME));
        $host = trim(strtolower((string) parse_url($this->baseUrl(), PHP_URL_HOST)), '[]');

        return $scheme === 'https' || ($scheme === 'http' && in_array($host, ['127.0.0.1', '::1', 'localhost'], true));
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('automation.ai.url'), '/');
    }
}
