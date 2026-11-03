<?php

namespace App\Providers;

use App\Models\User;
use App\Services\FeatureService;
use App\Services\News\RevisionRecorder;
use App\Services\SettingService;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // singleton: یک نمونه در هر درخواست، تا حافظه «هشدار قبلاً ثبت شد» حفظ شود
        $this->app->singleton(FeatureService::class);
        $this->app->singleton(SettingService::class);
        // singleton: observer خبر و صفحه ویرایش باید یک recorder مشترک ببینند تا نسخه ذخیره با برچسب‌ها تکمیل شود
        $this->app->singleton(RevisionRecorder::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureSuperAdmin();
        $this->configureRateLimiters();
    }

    /**
     * سقف دریافت تصویر کپچای ثبت‌نام برای هر IP در دقیقه؛ دکمه «کد جدید» برای کاربر عادی کافی است
     * ولی جلوی پر کردن session و مصرف CPU (ساخت تصویر) را می‌گیرد.
     */
    protected function configureRateLimiters(): void
    {
        RateLimiter::for('register-captcha', fn (Request $request): Limit => Limit::perMinute(
            (int) config('captcha.image_requests_per_minute', 30),
        )->by((string) $request->ip()));
    }

    /**
     * مدیر کل همیشه همه دسترسی‌ها را دارد (حتی دسترسی‌هایی که بعداً اضافه می‌شوند).
     * چرا Gate::before: نیازی به همگام‌سازی دستی دسترسی‌ها با seeder نیست و
     * اجرای دوباره seeder هم چیزی را بازنویسی نمی‌کند.
     * null برگردانده می‌شود تا برای بقیه نقش‌ها بررسی عادی انجام شود.
     */
    protected function configureSuperAdmin(): void
    {
        Gate::before(fn (User $user) => $user->hasRole('super_admin') ? true : null);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
