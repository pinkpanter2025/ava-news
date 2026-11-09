<?php

namespace App\Http\Middleware;

use App\Services\Captcha\CaptchaService;
use App\Support\SiteText;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * کپچا (و برای فراموشی رمز، سقف درخواست) روی فرم‌هایی که کنترلرشان مال بسته‌ی Fortify است یا کپچای خودشان را ندارند.
 *
 * چرا middleware: مسیرهای ورود و فراموشی رمز را Fortify می‌سازد و کنترلرشان قابل ویرایش نیست؛ این لایه پیش از آن‌ها
 * کپچا را می‌سنجد. نام مسیر ← حوزه‌ی کپچا. کپچای غلط یعنی خطای اعتبارسنجی فیلد captcha و بازگشت به همان فرم.
 */
class RequireFormCaptcha
{
    /** @var array<string, string> نام مسیر ← حوزه‌ی کپچا */
    private const ROUTES = [
        'login.store' => CaptchaService::SCOPE_LOGIN,
        'password.email' => CaptchaService::SCOPE_FORGOT,
        'newsletter.subscribe' => CaptchaService::SCOPE_NEWSLETTER,
        'en.newsletter.subscribe' => CaptchaService::SCOPE_NEWSLETTER,
    ];

    /** درخواست لینک بازیابی رمز: حداکثر ۵ بار در ۱۵ دقیقه برای هر IP (جلوی بمباران ایمیل) */
    private const FORGOT_MAX_ATTEMPTS = 5;

    private const FORGOT_DECAY_SECONDS = 900;

    public function __construct(private readonly CaptchaService $captcha) {}

    public function handle(Request $request, Closure $next): Response
    {
        $scope = $request->isMethod('POST') ? (self::ROUTES[(string) $request->route()?->getName()] ?? null) : null;
        if ($scope === null) {
            return $next($request);
        }

        if ($scope === CaptchaService::SCOPE_FORGOT) {
            $key = 'forgot-password:'.$request->ip();
            abort_if(RateLimiter::tooManyAttempts($key, self::FORGOT_MAX_ATTEMPTS), 429);
            RateLimiter::hit($key, self::FORGOT_DECAY_SECONDS);
        }

        if ($this->captcha->isEnabled()) {
            $input = $request->input('captcha');
            // verify کد را در هر حالت مصرف می‌کند؛ تلاش بعدی کد تازه می‌خواهد
            if (! $this->captcha->verify(is_string($input) ? $input : null, $scope)) {
                throw ValidationException::withMessages(['captcha' => SiteText::pick('کد امنیتی درست نیست.', 'The security code is incorrect.')]);
            }
        }

        return $next($request);
    }
}
