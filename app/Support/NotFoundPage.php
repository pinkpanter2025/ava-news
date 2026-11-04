<?php

namespace App\Support;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetSiteLocale;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * پاسخ ۴۰۴ اختصاصی سایت عمومی (صفحه‌ی React با همان قالب سایت).
 *
 * چرا اینجا: آدرس ناموجود route ندارد و middleware گروه web (از جمله اشتراک props اینرشیا) برایش اجرا نمی‌شود؛
 * پس props مشترک را دستی می‌گیریم. درخواست‌های Inertia با بارگذاری کامل صفحه جواب داده می‌شوند تا
 * به‌جای پنجره‌ی خطا، همین صفحه دیده شود.
 */
final class NotFoundPage
{
    /** مسیر پنل مدیریت و Livewire همان ۴۰۴ پیش‌فرض Filament را می‌گیرند */
    public static function isAdminRequest(Request $request): bool
    {
        $adminPath = AdminPanelPath::resolve();

        return $request->is('livewire*', 'filament*') || ($adminPath !== null && $request->is($adminPath, $adminPath.'/*'));
    }

    public static function respond(Request $request): SymfonyResponse
    {
        if ($request->header('X-Inertia')) {
            return Inertia::location($request->fullUrl());
        }

        // ۴۰۴ هم زبان مسیرش را می‌گیرد (/en/... انگلیسی)
        app()->setLocale(SetSiteLocale::localeForRequest($request));
        Inertia::share(app(HandleInertiaRequests::class)->share($request));

        /** @var Response $response */
        $response = Inertia::render('site/not-found')->toResponse($request);

        return $response->setStatusCode(404);
    }
}
