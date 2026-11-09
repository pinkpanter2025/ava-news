<?php

namespace App\Http\Middleware;

use App\Services\Captcha\CaptchaService;
use App\Services\FeatureService;
use App\Services\Seo\PageMeta;
use App\Services\SettingService;
use App\Services\Site\SiteShell;
use App\Support\PublicSettings;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // ویژگی‌ها و تنظیمات عمومی از کش خوانده می‌شوند؛ پس کوئری اضافه نمی‌زنند
            'features' => app(FeatureService::class)->all(),
            // فرم‌های عمومی (ورود، فراموشی رمز، خبرنامه) با همین پرچم فیلد کپچا را نشان می‌دهند
            'captchaEnabled' => app(CaptchaService::class)->isEnabled(),
            'settings' => PublicSettings::from(app(SettingService::class)),
            // قالب مشترک سایت (نوارها، منوها، تاریخ)؛ تنبل و کش‌شده تا فقط صفحه‌های Inertia هزینه‌اش را بدهند
            'site' => fn (): array => app(SiteShell::class)->forLocale(app()->getLocale() === 'en' ? 'en' : 'fa'),
            // متای سئو پس از اجرای کنترلر ساخته می‌شود (closure تنبل)؛ کنترلر فقط نوع صفحه و داده‌اش را ثبت کرده است
            'seo' => fn (): array => app(PageMeta::class)->resolve($request),
        ];
    }
}
