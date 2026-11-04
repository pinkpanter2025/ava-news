<?php

declare(strict_types=1);

namespace AvaAi;

use AvaAi\Providers\ClaudeProvider;
use AvaAi\Providers\DeepSeekProvider;
use AvaAi\Providers\FakeProvider;
use AvaAi\Providers\GeminiProvider;
use AvaAi\Providers\Provider;
use AvaAi\Providers\ProviderException;

/**
 * برنامه‌ی سرویس: مسیردهی، احراز هویت امضاشده، محدودیت درخواست و اجرای کار.
 *
 * مسیرها: GET /v1/ping، POST /v1/jobs، GET /v1/jobs/{id}، DELETE /v1/jobs/{id}.
 * چرا pull: سرویس هرگز به سایت اصلی درخواست نمی‌زند؛ سایت کار را می‌فرستد و نتیجه را خودش می‌گیرد.
 */
final class App
{
    /** @var array<string, Provider> */
    private array $providers;

    public function __construct(
        private readonly Config $config,
        private readonly Store $store,
        private readonly Processor $processor = new Processor,
    ) {
        $this->providers = [
            'fake' => new FakeProvider,
            'deepseek' => new DeepSeekProvider($config),
            'gemini' => new GeminiProvider($config),
            'claude' => new ClaudeProvider($config),
        ];
    }

    /** @return list<string> ارائه‌دهنده‌های مجاز (از env؛ پیش‌فرض همه) */
    public function allowedProviders(): array
    {
        $configured = array_filter(array_map('trim', explode(',', $this->config->get('ALLOWED_PROVIDERS', 'fake,deepseek,gemini,claude'))));

        return array_values(array_filter(array_keys($this->providers), fn (string $name): bool => in_array($name, $configured, true)));
    }

    /**
     * @param  array<string, string>  $headers  نام هدرها با حروف کوچک
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function handle(string $method, string $pathWithQuery, array $headers, string $body, string $ip): array
    {
        $method = strtoupper($method);
        $path = (string) parse_url($pathWithQuery, PHP_URL_PATH);

        if ($this->store->hit('ip:'.$ip) > $this->config->int('RATE_LIMIT_PER_MINUTE', 120)) {
            return [429, ['error' => 'rate_limited']];
        }

        $signature = $headers[strtolower(Signer::HEADER_SIGNATURE)] ?? '';
        $nonce = $headers[strtolower(Signer::HEADER_NONCE)] ?? '';
        $verified = Signer::verify($this->config->get('SHARED_SECRET'), $headers[strtolower(Signer::HEADER_TIMESTAMP)] ?? '', $nonce, $signature, $method, $pathWithQuery, $body);

        if (! $verified || ! $this->store->consumeNonce($nonce, Signer::MAX_SKEW_SECONDS * 2)) {
            // پیام یکسان برای امضای غلط، قدیمی و تکراری تا اطلاعاتی نشت نکند
            return [401, ['error' => 'unauthorized']];
        }

        if ($method === 'GET' && $path === '/v1/ping') {
            $status = [];
            foreach ($this->allowedProviders() as $name) {
                $status[$name] = $this->providers[$name]->isConfigured();
            }

            return [200, ['ok' => true, 'providers' => $status, 'time' => time()]];
        }

        if ($method === 'POST' && $path === '/v1/jobs') {
            return $this->submit($body);
        }

        if (preg_match('#^/v1/jobs/([a-f0-9]{32})$#', $path, $match) === 1) {
            return match ($method) {
                'GET' => $this->show($match[1]),
                'DELETE' => $this->store->delete($match[1]) ? [200, ['ok' => true]] : [404, ['error' => 'not_found']],
                default => [405, ['error' => 'method_not_allowed']],
            };
        }

        return [404, ['error' => 'not_found']];
    }

    /** یک کار منتظر را برمی‌دارد و انجام می‌دهد (worker)؛ true اگر کاری بود */
    public function work(): bool
    {
        $job = $this->store->claim();
        if ($job === null) {
            return false;
        }

        $this->run($job);

        return true;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function submit(string $body): array
    {
        $data = json_decode($body, true);
        if (! is_array($data)) {
            return [422, ['error' => 'invalid_json']];
        }

        $provider = (string) ($data['provider'] ?? '');
        $model = trim((string) ($data['model'] ?? ''));

        if (! in_array($provider, $this->allowedProviders(), true)) {
            return [422, ['error' => 'provider_not_allowed']];
        }
        if ($model === '' || preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $model) !== 1) {
            return [422, ['error' => 'invalid_model']];
        }
        if (! is_array($data['source'] ?? null) || trim((string) ($data['source']['title'] ?? '')) === '') {
            return [422, ['error' => 'source_required']];
        }

        $id = $this->store->create($provider, $model, ['source' => $data['source'], 'categories' => is_array($data['categories'] ?? null) ? $data['categories'] : [], 'instructions' => is_string($data['instructions'] ?? null) ? $data['instructions'] : '']);

        // حالت درون‌خطی فقط برای توسعه‌ی ساده (fake): بدون worker جدا
        if ($this->config->bool('INLINE_PROCESSING')) {
            $job = $this->store->claim();
            if ($job !== null) {
                $this->run($job);
            }
        }

        return [202, ['id' => $id, 'status' => (string) ($this->store->find($id)['status'] ?? 'queued')]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function show(string $id): array
    {
        $job = $this->store->find($id);
        if ($job === null) {
            return [404, ['error' => 'not_found']];
        }

        $response = [
            'id' => $id,
            'status' => $job['status'],
            'provider' => $job['provider'],
            'model' => $job['model'],
            'usage' => ['tokens_in' => (int) $job['tokens_in'], 'tokens_out' => (int) $job['tokens_out']],
        ];
        if ($job['status'] === 'done') {
            $response['result'] = json_decode((string) $job['result'], true);
        }
        if ($job['status'] === 'failed') {
            $response['error'] = (string) $job['error'];
        }

        return [200, $response];
    }

    /** @param array<string, mixed> $job */
    private function run(array $job): void
    {
        $id = (string) $job['id'];

        try {
            $provider = $this->providers[(string) $job['provider']] ?? null;
            if ($provider === null) {
                throw new ProviderException('ارائه‌دهنده ناشناخته است.');
            }

            $payload = json_decode((string) $job['payload'], true);
            $output = $this->processor->process($provider, (string) $job['model'], is_array($payload) ? $payload : []);
            $this->store->complete($id, $output['result'], $output['tokens_in'], $output['tokens_out']);
        } catch (ProviderException $exception) {
            $this->store->fail($id, $exception->getMessage());
        } catch (\Throwable) {
            // خطای غیرمنتظره: جزئیات داخلی به سایت نمی‌رود
            $this->store->fail($id, 'خطای داخلی سرویس.');
        }
    }

    public function maintain(): void
    {
        $this->store->maintain($this->config->int('RESULT_RETENTION_HOURS', 24) * 3600, 900);
    }
}
