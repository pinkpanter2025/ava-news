<?php

namespace App\Providers\Filament;

use App\Enums\NewsStatus;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\MyProfile;
use App\Filament\Resources\News\NewsResource;
use App\Filament\Resources\PendingNews\PendingNewsResource;
use App\Http\Controllers\Admin\CaptchaImageController;
use App\Http\Middleware\Admin\AuthenticateAdmin;
use App\Http\Middleware\Admin\EnsureAdminTwoFactorIsEnabled;
use App\Http\Middleware\Admin\ForcePasswordChange;
use App\Http\Middleware\Admin\LogoutIdleAdmin;
use App\Http\Middleware\Admin\NoIndexAdmin;
use App\Http\Middleware\Admin\SetAdminLocale;
use App\Models\User;
use App\Support\Admin\DashboardLinks;
use App\Support\AdminPanelPath;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Enums\ThemeMode;
use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Auth\Events\Login as LoginEvent;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use PDOException;

class AdminPanelProvider extends PanelProvider
{
    /** نام پیش‌فرض اگر تنظیمات در دسترس نباشد (مثلاً دیتابیس هنوز ساخته نشده) */
    private const FALLBACK_BRAND_NAME = 'آوا نیوز';

    /** رنگ اصلی برند */
    private const PRIMARY_COLOR = '#f27420';

    /** نام محدودکننده تعداد درخواست تصویر کپچا */
    private const CAPTCHA_RATE_LIMITER = 'admin-captcha';

    /**
     * پنل فقط با مسیر محرمانه امن ثبت می‌شود؛ در غیر این صورت هیچ مسیری از پنل وجود ندارد (۴۰۴).
     * دلیل انتخاب «غیرفعال شدن» به‌جای «خطا در boot» در App\Support\AdminPanelPath توضیح داده شده است.
     */
    public function register(): void
    {
        if (AdminPanelPath::resolve() === null) {
            return;
        }

        parent::register();
    }

    public function boot(): void
    {
        if (AdminPanelPath::resolve() === null) {
            $this->warnAboutDisabledPanel();

            return;
        }

        // هر تصویر کپچا یک نوشتن در session است؛ سقف برای هر IP جلوی پر کردن جدول sessions را می‌گیرد
        RateLimiter::for(self::CAPTCHA_RATE_LIMITER, fn (Request $request): Limit => Limit::perMinute(
            (int) config('captcha.image_requests_per_minute', 30),
        )->by((string) $request->ip()));

        // کارت «منتظر تأیید» داشبورد: دبیر به بالا به صف تأیید می‌روند و خبرنگار (که صف ندارد) به فهرست
        // خبرهای خودش با فیلتر «منتظر تأیید». Closure است تا آدرس برای هر کاربر در لحظه نمایش ساخته شود.
        DashboardLinks::registerPendingNewsUrl(function (): ?string {
            $user = Filament::auth()->user();

            if (! $user instanceof User) {
                return null;
            }

            if (PendingNewsResource::canAccess()) {
                return PendingNewsResource::getUrl();
            }

            return NewsResource::canViewAny()
                ? NewsResource::getUrl('index', ['filters' => ['status' => ['value' => NewsStatus::Pending->value]]])
                : null;
        });

        // ورود تازه به پنل، شمارنده بی‌فعالیتی را از نو شروع کند (نه از مقدار قدیمی همان session)
        Event::listen(LoginEvent::class, function (LoginEvent $event): void {
            if ($event->guard === config('admin.guard')) {
                LogoutIdleAdmin::markActive();
            }
        });
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path((string) AdminPanelPath::resolve())
            ->authGuard((string) config('admin.guard'))
            ->login(Login::class)
            ->profile(MyProfile::class)
            // با ADMIN_2FA_REQUIRED روشن/خاموش می‌شود؛ وقتی خاموش است هیچ روش دومرحله‌ای ثبت نمی‌شود،
            // پس ورود فقط با ایمیل و رمز است و صفحه تنظیم کد هم نمایش داده نمی‌شود.
            // Closure است تا مقدار config در لحظه درخواست خوانده شود، نه فقط یک بار هنگام ساخت پنل.
            ->multiFactorAuthentication(
                fn (): array => self::isTwoFactorRequired() ? [AppAuthentication::make()->recoverable()] : [],
                isRequired: fn (): bool => self::isTwoFactorRequired(),
            )
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureAdminTwoFactorIsEnabled::class)
            ->brandName(fn (): string => $this->brandName())
            ->brandLogo(fn (): HtmlString => $this->brandLogo())
            // ارتفاع بلندترین میله موج (۳۶px)
            ->brandLogoHeight('2.25rem')
            // حالت روشن پیش‌فرض؛ دکمه تغییر حالت در منوی کاربر باقی است
            ->defaultThemeMode(ThemeMode::Light)
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.admin.brand-styles'))
            // تصویر کپچای صفحه ورود: داخل مسیر محرمانه پنل تا مسیر عمومی تازه‌ای ساخته نشود
            ->routes(function (): void {
                Route::get('captcha', CaptchaImageController::class)
                    ->middleware('throttle:'.self::CAPTCHA_RATE_LIMITER)
                    ->name('captcha');
            })
            ->colors([
                'primary' => Color::hex(self::PRIMARY_COLOR),
            ])
            // فونت از فایل‌های خود پروژه؛ provider محلی تا هیچ درخواستی به سرویس فونت بیرونی نرود
            ->font(
                'Vazirmatn',
                url: fn (): string => asset('fonts/vazirmatn/vazirmatn.css'),
                provider: LocalFontProvider::class,
                preload: fn (): array => [asset('fonts/vazirmatn/Vazirmatn-Variable.woff2')],
            )
            ->navigationGroups([
                NavigationGroup::make('محتوا'),
                NavigationGroup::make('ابزارها'),
                NavigationGroup::make('سیستم'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            // ویجت معرفی Filament (لینک به سایت و گیت‌هاب Filament) عمداً حذف شده؛ برای مدیر سایت بی‌کاربرد است
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // پایدار (persistent): روی درخواست‌های Livewire پنل هم اجرا شوند، نه فقط بار اول صفحه
            ->middleware([SetAdminLocale::class, NoIndexAdmin::class], isPersistent: true)
            ->authMiddleware([
                AuthenticateAdmin::class,
                LogoutIdleAdmin::class,
                ForcePasswordChange::class,
            ], isPersistent: true);
    }

    private static function isTwoFactorRequired(): bool
    {
        return (bool) config('admin.two_factor_required');
    }

    /**
     * لوگوی HTML/CSS (بدون فایل تصویر): کلمه اول نام سرمه‌ای و باقی نارنجی؛ اگر نام یک کلمه باشد کل آن سرمه‌ای است.
     * escape متن در خود view با {{ }} انجام می‌شود.
     */
    private function brandLogo(): HtmlString
    {
        $parts = preg_split('/\s+/u', trim($this->brandName()), 2) ?: [];

        return new HtmlString(view('filament.admin.brand-logo', [
            'firstWord' => $parts[0] ?? self::FALLBACK_BRAND_NAME,
            'restOfName' => $parts[1] ?? '',
        ])->render());
    }

    /** نام فارسی سایت از تنظیمات؛ بستن دیتابیس (مثل composer install) نباید پنل را خراب کند */
    private function brandName(): string
    {
        try {
            $name = setting('site_name');
        } catch (QueryException|PDOException) {
            return self::FALLBACK_BRAND_NAME;
        }

        $persianName = is_array($name) ? ($name['fa'] ?? null) : $name;

        return is_string($persianName) && $persianName !== '' ? $persianName : self::FALLBACK_BRAND_NAME;
    }

    /** فقط در درخواست‌های وب هشدار می‌دهد تا دستورهای artisan و CI پر از هشدار نشوند */
    private function warnAboutDisabledPanel(): void
    {
        if ($this->app->runningInConsole()) {
            return;
        }

        Log::warning('Admin panel is disabled: ADMIN_PATH is empty or guessable. Set a random value in .env.');
    }
}
