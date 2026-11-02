<?php

namespace App\Providers;

use App\Models\User;
use App\Services\FeatureService;
use App\Services\News\RevisionRecorder;
use App\Services\SettingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
