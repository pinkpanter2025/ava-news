<?php

namespace App\Services\Backup;

use App\Services\SettingService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * رمز، کلید خصوصی و رمز کلید SFTP: با کلید برنامه (APP_KEY) رمزنگاری‌شده در جدول تنظیمات.
 * هیچ مسیر نمایش یا لاگی مقدار را برنمی‌گرداند؛ فرم پنل فقط «تنظیم شده / نشده» می‌بیند.
 */
class SftpSecrets
{
    public const KEY = 'backup_sftp_secrets';

    public const FIELDS = ['password', 'private_key', 'passphrase'];

    public function __construct(private readonly SettingService $settings) {}

    /** @return array<string, bool> کدام مقدارها تنظیم شده‌اند */
    public function status(): array
    {
        $stored = $this->stored();

        return array_map(fn (string $field): bool => $this->get($field) !== null && isset($stored[$field]), array_combine(self::FIELDS, self::FIELDS));
    }

    public function get(string $field): ?string
    {
        $cipher = $this->stored()[$field] ?? null;
        if (! in_array($field, self::FIELDS, true) || ! is_string($cipher) || $cipher === '') {
            return null;
        }

        try {
            return Crypt::decryptString($cipher);
        } catch (DecryptException) {
            // APP_KEY عوض شده: مقدار خوانده نمی‌شود و باید دوباره وارد شود
            return null;
        }
    }

    /** مقدار خالی یعنی «بدون تغییر»؛ برای حذف از forget استفاده کنید */
    public function set(string $field, #[\SensitiveParameter] ?string $value): void
    {
        if (! in_array($field, self::FIELDS, true) || $value === null || trim($value) === '') {
            return;
        }

        $stored = $this->stored();
        $stored[$field] = Crypt::encryptString($field === 'private_key' ? str_replace("\r\n", "\n", trim($value))."\n" : $value);
        $this->settings->set(self::KEY, $stored);
    }

    public function forget(string $field): void
    {
        $stored = $this->stored();
        unset($stored[$field]);
        $this->settings->set(self::KEY, $stored);
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        $stored = $this->settings->get(self::KEY);

        return is_array($stored) ? $stored : [];
    }
}
