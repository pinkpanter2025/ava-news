<?php

declare(strict_types=1);

namespace AvaAi;

/**
 * تنظیمات سرویس از env (فایل ai-service/.env یا متغیرهای محیط).
 *
 * چرا خودمان بخوانیم: سرویس عمداً بدون فریم‌ورک و بدون وابستگی است؛ کلیدهای ارائه‌دهنده فقط اینجا (سرور خارجی) هستند
 * و هرگز به سایت اصلی نمی‌روند.
 */
final class Config
{
    /** @var array<string, string> */
    private array $values;

    /** @param array<string, string> $values */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function fromEnvironment(string $baseDir): self
    {
        $values = [];
        $file = $baseDir.'/.env';

        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || ! str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $values[trim($key)] = trim($value, " \t\"'");
            }
        }

        // متغیر محیطی واقعی بر فایل اولویت دارد
        foreach (array_keys($values) as $key) {
            $env = getenv($key);
            if ($env !== false) {
                $values[$key] = $env;
            }
        }

        return new self($values);
    }

    public function get(string $key, string $default = ''): string
    {
        return $this->values[$key] ?? (getenv($key) !== false ? (string) getenv($key) : $default);
    }

    public function int(string $key, int $default): int
    {
        $value = $this->get($key, '');

        return is_numeric($value) ? (int) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = strtolower($this->get($key, ''));

        return $value === '' ? $default : in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}
