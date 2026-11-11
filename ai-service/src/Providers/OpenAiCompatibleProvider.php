<?php

declare(strict_types=1);

namespace AvaAi\Providers;

use AvaAi\Config;
use AvaAi\KeyVault;
use AvaAi\UrlSafety;

/**
 * ارائه‌دهنده‌ی سفارشی سازگار با OpenAI chat completions که مدیر کل از پنل می‌سازد (نام، آدرس پایه، احراز هویت، هدرها).
 * کلید فقط از KeyVault (رمزنگاری‌شده) می‌آید؛ هیچ متغیر env ندارد. آدرس با UrlSafety (https و فقط IP عمومی) سنجیده و پین می‌شود.
 */
final class OpenAiCompatibleProvider extends HttpProvider
{
    /** هدرهایی که مدیر نباید بتواند عوض کند (احراز هویت و ساختار درخواست را خود سرویس می‌سازد) */
    private const BLOCKED_HEADERS = ['host', 'content-length', 'content-type', 'accept', 'transfer-encoding', 'connection', 'cookie', 'proxy-authorization', 'te', 'upgrade', 'expect'];

    private const MAX_EXTRA_HEADERS = 10;

    /** کلیدهای بدنه که قالب thinking نباید عوض کند */
    private const RESERVED_KEYS = ['model', 'messages', 'max_tokens', 'response_format', 'stream', 'n', 'tools', 'tool_choice', 'functions', 'function_call'];

    /** @var (callable(string): list<string>)|null فقط برای آزمایش */
    private $resolver;

    /** @var array{host: string, port: int, ip: string, base: string}|null */
    private ?array $target = null;

    /**
     * @param  array<string, mixed>  $spec  base_url, auth_type (bearer|header), auth_header, extra_headers، timeout، thinking (null|bool)
     * @param  (callable(string): list<string>)|null  $resolver
     */
    /** @var (callable(string, array<string, string>, array<string, mixed>): array<string, mixed>)|null فقط برای آزمایش: جای درخواست واقعی curl */
    private $transport;

    /**
     * @param  array<string, mixed>  $spec
     * @param  (callable(string): list<string>)|null  $resolver
     * @param  (callable(string, array<string, string>, array<string, mixed>): array<string, mixed>)|null  $transport
     */
    public function __construct(Config $config, ?KeyVault $vault, private readonly string $providerName, private readonly array $spec, ?callable $resolver = null, ?callable $transport = null)
    {
        parent::__construct($config, $vault);
        $this->resolver = $resolver;
        $this->transport = $transport;
    }

    /** نام معتبر ارائه‌دهنده‌ی سفارشی (همان slug سایت) */
    public static function isCustomName(string $name): bool
    {
        return preg_match('/^custom-[a-z0-9]{4,30}$/', $name) === 1;
    }

    public function name(): string
    {
        return $this->providerName;
    }

    protected function keyName(): string
    {
        return '';
    }

    public function envKeyName(): string
    {
        return '';
    }

    protected function key(): string
    {
        return $this->vault?->find($this->providerName) ?? '';
    }

    protected function timeout(): int
    {
        return max(5, min(300, (int) ($this->spec['timeout'] ?? 90)));
    }

    protected function extraCurlOptions(string $url): array
    {
        $target = $this->safeTarget();

        // IP بررسی‌شده پین می‌شود؛ اتصال به IP دیگری (rebinding) ممکن نیست
        return [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.$target['ip']]];
    }

    public function complete(string $system, string $user, string $model, int $maxTokens): array
    {
        $target = $this->safeTarget();

        $payload = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'response_format' => ['type' => 'json_object'],
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        ];
        // thinking فقط برای مدلی که مدیر «پشتیبانی می‌کند» علامت زده؛ قالب پارامتر را مدیر در پنل می‌دهد (پیش‌فرض: thinking.type)
        if (is_bool($this->spec['thinking'] ?? null)) {
            $payload = $this->withThinking($payload, $this->spec['thinking']);
        }

        $url = $target['base'].'/chat/completions';
        if ($this->transport !== null) {
            if (! $this->isConfigured()) {
                throw new ProviderException('کلید API این ارائه‌دهنده روی سرویس تنظیم نشده است.');
            }

            $data = ($this->transport)($url, $this->headers(), $payload);
        } else {
            $data = $this->postJson($url, $this->headers(), $payload);
        }

        $text = $data['choices'][0]['message']['content'] ?? null;
        if (! is_string($text)) {
            throw new ProviderException('پاسخ ارائه‌دهنده ساختار مورد انتظار را ندارد.');
        }

        return ['text' => $text, 'tokens_in' => (int) ($data['usage']['prompt_tokens'] ?? 0), 'tokens_out' => (int) ($data['usage']['completion_tokens'] ?? 0)];
    }

    /**
     * پارامترهای قالب thinking را روی بدنه می‌گذارد. کلیدهای ساختاری (model، messages، …) هرگز عوض نمی‌شوند؛ قالب نامعتبر یا
     * بزرگ نادیده گرفته می‌شود و پیش‌فرض می‌آید (سرویس به قالب فرستاده‌شده‌ی سایت هم اعتماد کامل ندارد).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withThinking(array $payload, bool $enabled): array
    {
        $params = $this->spec['thinking_params'] ?? null;
        $valid = is_array($params) && $params !== [] && ! array_is_list($params) && count($params) <= 20 && strlen((string) json_encode($params)) <= 2000;

        if (! $valid) {
            $params = ['thinking' => ['type' => $enabled ? 'enabled' : 'disabled']];
        }

        foreach ($params as $key => $value) {
            if (! in_array(strtolower((string) $key), self::RESERVED_KEYS, true)) {
                $payload[(string) $key] = $value;
            }
        }

        return $payload;
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        $headers = [];

        foreach ((array) ($this->spec['extra_headers'] ?? []) as $name => $value) {
            $name = (string) $name;
            if (preg_match('/^[A-Za-z0-9-]{1,60}$/', $name) !== 1 || in_array(strtolower($name), self::BLOCKED_HEADERS, true)) {
                throw new ProviderException('نام یکی از هدرهای اضافه مجاز نیست.');
            }
            if (! is_string($value) || preg_match('/[\r\n\0]/', $value) === 1 || strlen($value) > 500) {
                throw new ProviderException('مقدار یکی از هدرهای اضافه نامعتبر است.');
            }
            if (count($headers) >= self::MAX_EXTRA_HEADERS) {
                throw new ProviderException('تعداد هدرهای اضافه بیش از حد مجاز است.');
            }
            $headers[$name] = $value;
        }

        // احراز هویت آخر نوشته می‌شود تا هدر اضافه آن را عوض نکند
        if (($this->spec['auth_type'] ?? 'bearer') === 'header') {
            $name = (string) ($this->spec['auth_header'] ?? '');
            if (preg_match('/^[A-Za-z0-9-]{1,60}$/', $name) !== 1 || in_array(strtolower($name), self::BLOCKED_HEADERS, true)) {
                throw new ProviderException('نام هدر احراز هویت مجاز نیست.');
            }
            $headers[$name] = $this->key();
        } else {
            $headers['Authorization'] = 'Bearer '.$this->key();
        }

        return $headers;
    }

    /** @return array{host: string, port: int, ip: string, base: string} */
    private function safeTarget(): array
    {
        if ($this->target === null) {
            try {
                $this->target = UrlSafety::assertSafeHttpsBase((string) ($this->spec['base_url'] ?? ''), $this->resolver);
            } catch (\InvalidArgumentException $exception) {
                throw new ProviderException($exception->getMessage());
            }
        }

        return $this->target;
    }
}
