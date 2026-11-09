<?php

namespace App\Support\Security;

use App\Rules\NotWeakPassword;
use App\Services\Users\UserService;
use Illuminate\Validation\Rules\Password;

/**
 * سیاست رمز کارکنان پنل: حداقل ۱۲ نویسه (سخت‌گیرانه‌تر از حداقل ۱۰ خواسته‌شده)، ترکیبی از حرف و عدد،
 * و نبودن در فهرست رمزهای رایج یا تکرار یک نویسه.
 *
 * چرا بدون سرویس بیرونی (مثل HIBP): سرور نباید برای هر ورود به اینترنت وصل شود و رمز (حتی هش ناقص) جایی نرود.
 * رمزهای فعلی که این قاعده را ندارند پاک نمی‌شوند؛ در ورود بعدی پرچم «تغییر اجباری رمز» می‌خورند.
 */
final class StaffPasswordPolicy
{
    public const MESSAGE = 'رمز باید حداقل '.UserService::MIN_PASSWORD_LENGTH.' نویسه، ترکیبی از حرف و عدد و غیرقابل حدس باشد (رمزهای رایج مثل password123 یا 123456789012 پذیرفته نمی‌شوند).';

    /** @var array<string, true>|null */
    private static ?array $common = null;

    /** @return list<mixed> قواعد اعتبارسنجی لاراول برای فیلد رمز (شیء قاعده، نه closure، تا فرم Filament هم بپذیرد) */
    public static function rules(): array
    {
        return [
            Password::min(UserService::MIN_PASSWORD_LENGTH)->letters()->numbers(),
            new NotWeakPassword,
        ];
    }

    /** آیا رمز کامل قاعده را دارد (برای بررسی رمز فعلی هنگام ورود) */
    public static function isCompliant(string $password): bool
    {
        return mb_strlen($password) >= UserService::MIN_PASSWORD_LENGTH
            && preg_match('/\pL/u', $password) === 1
            && preg_match('/\pN/u', $password) === 1
            && ! self::isWeak($password);
    }

    /** رمز رایج یا تکرار یک نویسه (مثل aaaa1111aaaa) */
    public static function isWeak(string $password): bool
    {
        $normalized = mb_strtolower(trim($password));

        return isset(self::common()[$normalized]) || preg_match('/(.)\1{3,}/u', $normalized) === 1 || count(array_unique(mb_str_split($normalized))) < 4;
    }

    /** @return array<string, true> */
    private static function common(): array
    {
        if (self::$common === null) {
            $lines = file(resource_path('security/common-passwords.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            self::$common = array_fill_keys(array_filter(array_map('trim', $lines), fn (string $line): bool => $line !== '' && $line[0] !== '#'), true);
        }

        return self::$common;
    }
}
