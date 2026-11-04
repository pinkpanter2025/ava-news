<?php

namespace App\Http\Middleware;

use App\Services\FeatureService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * اجرای کلیدهای «ثبت‌نام اعضا» (member_registration) و «ورود اعضا» (member_login) در سایت عمومی.
 *
 * - ثبت‌نام خاموش: مسیر ثبت‌نام پیام می‌دهد. خاموش بودن ورود یعنی ثبت‌نام هم بسته است.
 * - ورود خاموش: مسیرهای عضو پیام می‌دهند و نشست عضو واردشده (فقط گارد web) باطل می‌شود؛
 *   پس فرم نظر و بقیه‌ی بخش‌ها خودکار به حالت مهمان برمی‌گردند.
 * چرا فقط گارد web و بدون باطل‌کردن کل session: ورود پنل مدیریت (گارد admin) و کارکنان به این دو کلید وابسته نیست.
 */
class EnforceMemberFeatures
{
    /** مسیرهای ثبت‌نام */
    private const REGISTRATION_PATHS = ['register', 'captcha/register'];

    /** مسیرهای بخش اعضا (ورود، بازیابی رمز، تأیید ایمیل، پروفایل، ذخیره‌ها) */
    private const MEMBER_PATHS = ['login', 'forgot-password', 'reset-password', 'reset-password/*', 'email/*', 'two-factor-challenge', 'user/*', 'profile', 'profile/*', 'saved'];

    public function __construct(private readonly FeatureService $features) {}

    public function handle(Request $request, Closure $next): Response
    {
        $loginOpen = $this->features->isEnabled('member_login');
        $registrationOpen = $loginOpen && $this->features->isEnabled('member_registration');

        if (! $loginOpen && Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }

        if (! $registrationOpen && $request->is(...self::REGISTRATION_PATHS)) {
            return $this->blocked($request, $loginOpen ? 'ثبت‌نام موقتاً غیرفعال است' : 'ورود و ثبت‌نام موقتاً غیرفعال است');
        }

        if (! $loginOpen && ($request->is(...self::MEMBER_PATHS) || $request->routeIs('news.bookmark'))) {
            return $this->blocked($request, 'ورود و بخش اعضا موقتاً غیرفعال است');
        }

        return $next($request);
    }

    /** صفحه‌ی پیام برای مرورگر؛ برای ارسال‌های غیر GET فقط ۴۰۳ ساده */
    private function blocked(Request $request, string $message): Response
    {
        if (! $request->isMethod('GET')) {
            abort(403, $message);
        }

        /** @var \Illuminate\Http\Response $response */
        $response = Inertia::render('site/message', ['title' => $message, 'text' => 'لطفاً بعداً دوباره تلاش کنید.'])->toResponse($request);

        return $response->setStatusCode(403);
    }
}
