<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Http\Middleware\Admin\AuthenticateAdmin;
use App\Http\Middleware\Admin\EnsureAdminTwoFactorIsEnabled;
use App\Http\Middleware\Admin\LogoutIdleAdmin;
use App\Http\Middleware\Admin\SetAdminLocale;
use App\Support\AdminPanelPath;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Auth\Events\Login as LoginEvent;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use PDOException;

class AdminPanelProvider extends PanelProvider
{
    /** نام پیش‌فرض اگر تنظیمات در دسترس نباشد (مثلاً دیتابیس هنوز ساخته نشده) */
    private const FALLBACK_BRAND_NAME = 'آوا نیوز';

    /** رنگ اصلی برند */
    private const PRIMARY_COLOR = '#f27420';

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
            // با ADMIN_2FA_REQUIRED روشن/خاموش می‌شود؛ وقتی خاموش است هیچ روش دومرحله‌ای ثبت نمی‌شود،
            // پس ورود فقط با ایمیل و رمز است و صفحه تنظیم کد هم نمایش داده نمی‌شود.
            // Closure است تا مقدار config در لحظه درخواست خوانده شود، نه فقط یک بار هنگام ساخت پنل.
            ->multiFactorAuthentication(
                fn (): array => self::isTwoFactorRequired() ? [AppAuthentication::make()->recoverable()] : [],
                isRequired: fn (): bool => self::isTwoFactorRequired(),
            )
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureAdminTwoFactorIsEnabled::class)
            ->brandName(fn (): string => $this->brandName())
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
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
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
            ->middleware([SetAdminLocale::class], isPersistent: true)
            ->authMiddleware([
                AuthenticateAdmin::class,
                LogoutIdleAdmin::class,
            ], isPersistent: true);
    }

    private static function isTwoFactorRequired(): bool
    {
        return (bool) config('admin.two_factor_required');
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
