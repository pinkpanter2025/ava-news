<?php

declare(strict_types=1);

namespace AvaAi;

/**
 * نگهداری کلید API ارائه‌دهنده‌ها که مدیر از پنل سایت می‌فرستد: رمزنگاری‌شده (libsodium secretbox) در SQLite.
 *
 * کلید رمزنگاری از env سرویس (KEY_ENCRYPTION_SECRET) می‌آید و هرگز کنار داده ذخیره نمی‌شود؛ بدون آن هیچ کلیدی
 * پذیرفته نمی‌شود. کلید خام فقط هنگام درخواست به ارائه‌دهنده در حافظه رمزگشایی می‌شود و هیچ مسیر یا لاگی آن را برنمی‌گرداند؛
 * فقط وضعیت «تنظیم شده» و ۴ نویسه‌ی آخر. اگر کلید پنل نباشد، متغیر env همان ارائه‌دهنده (مثل DEEPSEEK_API_KEY) استفاده می‌شود.
 */
final class KeyVault
{
    public function __construct(
        private readonly Store $store,
        private readonly Config $config,
    ) {}

    /** آیا کلید رمزنگاری برای ذخیره‌ی کلیدها تنظیم شده است؟ */
    public function available(): bool
    {
        return strlen($this->config->get('KEY_ENCRYPTION_SECRET')) >= 16;
    }

    public function put(string $provider, #[\SensitiveParameter] string $apiKey): void
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($apiKey, $nonce, $this->secret());

        $this->store->keyPut($provider, base64_encode($nonce.$cipher), substr($apiKey, -4));
    }

    public function forget(string $provider): bool
    {
        return $this->store->keyDelete($provider);
    }

    /** رمزنگاری یک متن کوتاه (مثلاً تنظیم ارائه‌دهنده‌ی سفارشی با هدرهای اضافه) برای ماندن در صف کارها */
    public function seal(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $this->secret()));
    }

    /** @return string|null null اگر خراب است یا کلید رمزنگاری عوض شده */
    public function open(string $sealed): ?string
    {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES || ! $this->available()) {
            return null;
        }

        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->secret());

        return $plain === false ? null : $plain;
    }

    /** کلید رمزگشایی‌شده‌ی پنل؛ null اگر نیست یا رمزگشایی ممکن نیست (مثلاً تغییر KEY_ENCRYPTION_SECRET) */
    public function find(string $provider): ?string
    {
        $stored = $this->store->keyGet($provider);
        if ($stored === null || ! $this->available()) {
            return null;
        }

        $raw = base64_decode($stored['ciphertext'], true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->secret(),
        );

        return $plain === false || $plain === '' ? null : $plain;
    }

    /**
     * وضعیت بدون افشای کلید.
     *
     * @return array{configured: bool, source: string|null, last4: string|null}
     */
    public function status(string $provider, string $envKeyName): array
    {
        $stored = $this->store->keyGet($provider);
        if ($stored !== null && $this->find($provider) !== null) {
            return ['configured' => true, 'source' => 'panel', 'last4' => $stored['last4']];
        }

        $env = $this->config->get($envKeyName);

        return $env !== ''
            ? ['configured' => true, 'source' => 'env', 'last4' => substr($env, -4)]
            : ['configured' => false, 'source' => null, 'last4' => null];
    }

    private function secret(): string
    {
        return hash('sha256', 'ava-ai-service-keys|'.$this->config->get('KEY_ENCRYPTION_SECRET'), true);
    }
}
