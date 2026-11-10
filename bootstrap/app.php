<?php

use App\Http\Middleware\EnforceMemberFeatures;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HandleRedirectsAndNotFound;
use App\Http\Middleware\LogoutInactiveUser;
use App\Http\Middleware\RedirectLegacyArticleUrl;
use App\Http\Middleware\RequireFormCaptcha;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustProxies;
use App\Support\NotFoundPage;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // سراسری، چون آدرس ۴۰۴ هیچ route ای ندارد و middleware گروه web برایش اجرا نمی‌شود
        $middleware->append(HandleRedirectsAndNotFound::class);
        // هدرهای امنیتی (CSP، HSTS، ...) برای همه‌ی پاسخ‌ها، از جمله ۴۰۴ و پنل
        $middleware->append(SecurityHeaders::class);
        // proxyهای مورد اعتماد از config (TRUSTED_PROXIES)، نه ثابت در کد
        $middleware->replace(Illuminate\Http\Middleware\TrustProxies::class, TrustProxies::class);

        $middleware->web(append: [
            // اول از همه، تا کاربر غیرفعال قبل از ساخت props اینرشیا خارج شود
            LogoutInactiveUser::class,
            EnforceMemberFeatures::class,
            // لینک قدیمی /?article={شناسه} (سایت قبلی bartarnews.com) ← آدرس تازه‌ی خبر
            RedirectLegacyArticleUrl::class,
            HandleAppearance::class,
            // کپچای فرم‌های Fortify و خبرنامه (بعد از شروع نشست، پیش از کنترلر)
            RequireFormCaptcha::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // صفحه‌ی ۴۰۴ اختصاصی سایت عمومی؛ پنل مدیریت، JSON و درخواست‌های غیر GET همان پاسخ پیش‌فرض را می‌گیرند
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (! $request->isMethod('GET') || $request->expectsJson() || NotFoundPage::isAdminRequest($request)) {
                return null;
            }

            return NotFoundPage::respond($request);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
