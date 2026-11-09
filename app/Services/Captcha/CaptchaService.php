<?php

namespace App\Services\Captcha;

use Illuminate\Contracts\Session\Session;

/**
 * کپچای عددی یک‌بارمصرف.
 *
 * چرا این طراحی:
 * - فقط HMAC کد در session ذخیره می‌شود، نه خود کد؛ اگر داده session (مثلاً جدول sessions) لو برود، کد خوانا نیست.
 *   HMAC با کلید برنامه است، نه hash ساده، چون فضای کد ۵ رقمی کوچک است و hash ساده با امتحان ۱۰۰ هزار حالت برگشت‌پذیر بود.
 * - هر بررسی (درست یا غلط) کد را باطل می‌کند تا یک کد برای چند حدس رمز استفاده نشود.
 * - مقایسه با hash_equals تا زمان پاسخ، اطلاعاتی درباره کد لو ندهد.
 */
class CaptchaService
{
    /** حوزه پیش‌فرض: ورود پنل؛ هر حوزه کلید session جدا دارد تا کپچای ثبت‌نام و ورود پنل همدیگر را باطل نکنند */
    public const SCOPE_ADMIN_LOGIN = 'admin_login';

    /** حوزه ثبت‌نام عضو در سایت عمومی */
    public const SCOPE_REGISTER = 'register';

    /** حوزه‌ی فرم نظر و فرم تماس در سایت عمومی */
    public const SCOPE_COMMENT = 'comment';

    public const SCOPE_CONTACT = 'contact';

    /** ورود عضو، فراموشی رمز و عضویت خبرنامه در سایت عمومی (بازبینی امنیتی فاز ۷: همه‌ی فرم‌ها کپچا دارند) */
    public const SCOPE_LOGIN = 'login';

    public const SCOPE_FORGOT = 'forgot';

    public const SCOPE_NEWSLETTER = 'newsletter';

    /** حوزه‌هایی که تصویرشان از آدرس عمومی /captcha/{scope} قابل دریافت است */
    public const PUBLIC_FORM_SCOPES = [self::SCOPE_COMMENT, self::SCOPE_CONTACT, self::SCOPE_LOGIN, self::SCOPE_FORGOT, self::SCOPE_NEWSLETTER];

    public function __construct(private readonly Session $session) {}

    public function isEnabled(): bool
    {
        return (bool) config('captcha.enabled');
    }

    /**
     * ساخت کد تازه و ذخیره HMAC آن؛ کد خام فقط برای کشیدن تصویر برگردانده می‌شود.
     * تست‌ها هم کد را از همین متد می‌گیرند تا همان مسیر واقعی (ذخیره، انقضا، یک‌بارمصرفی) آزموده شود.
     */
    public function generate(string $scope = self::SCOPE_ADMIN_LOGIN): string
    {
        $code = $this->randomDigits((int) config('captcha.length', 5));

        $this->session->put($this->key($scope), [
            'hash' => $this->hash($code),
            'expires_at' => now()->addSeconds((int) config('captcha.ttl_seconds', 300))->getTimestamp(),
        ]);

        return $code;
    }

    /** بررسی کد واردشده؛ کد ذخیره‌شده در هر حالت حذف می‌شود (یک‌بارمصرف) */
    public function verify(?string $input, string $scope = self::SCOPE_ADMIN_LOGIN): bool
    {
        $stored = $this->session->pull($this->key($scope));

        if (! is_array($stored) || ! is_string($stored['hash'] ?? null) || ! is_int($stored['expires_at'] ?? null)) {
            return false;
        }

        if (now()->getTimestamp() > $stored['expires_at']) {
            return false;
        }

        $normalized = $this->normalizeInput((string) $input);

        return $normalized !== '' && hash_equals($stored['hash'], $this->hash($normalized));
    }

    /** باطل کردن کد فعلی بدون بررسی (مثلاً وقتی تلاش ورود پیش از رسیدن به بررسی کپچا متوقف شد) */
    public function forget(string $scope = self::SCOPE_ADMIN_LOGIN): void
    {
        $this->session->forget($this->key($scope));
    }

    private function key(string $scope): string
    {
        return 'captcha.'.$scope;
    }

    /** random_int امن رمزنگاری است؛ mt_rand قابل پیش‌بینی است و برای کپچا مناسب نیست */
    private function randomDigits(int $length): string
    {
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= (string) random_int(0, 9);
        }

        return $code;
    }

    /**
     * کاربر با صفحه‌کلید فارسی معمولاً رقم فارسی (۱۲۳) یا عربی (١٢٣) تایپ می‌کند؛ هر دو به رقم لاتین تبدیل می‌شوند.
     * فاصله‌ها هم حذف می‌شوند تا خطای تایپی بی‌اهمیت، ورود را رد نکند.
     */
    private function normalizeInput(string $input): string
    {
        $latin = strtr($input, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        return (string) preg_replace('/\s+/u', '', $latin);
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
