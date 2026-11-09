<?php

namespace App\Providers;

use App\Models\User;
use App\Policies\ActivityPolicy;
use App\Services\Cache\SiteCache;
use App\Services\FeatureService;
use App\Services\News\RevisionRecorder;
use App\Services\Prices\EffectivePrice;
use App\Services\Seo\SeoContext;
use App\Services\SettingService;
use App\Support\AdminPanelPath;
use App\Support\Inertia\ResilientSsrGateway;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\Ssr\Gateway;
use Spatie\Activitylog\Models\Activity;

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
        // scoped: داده‌ی سئوی هر درخواست جدا باشد و بین درخواست‌ها نشت نکند
        $this->app->scoped(SeoContext::class);
        // SSR با قطع‌کن مدار: سرور node در دسترس نباشد، صفحه بی‌معطلی سمت مرورگر ساخته می‌شود
        $this->app->singleton(ResilientSsrGateway::class);
        $this->app->bind(Gateway::class, ResilientSsrGateway::class);
        // نسخه‌ی گروه‌های کش سایت در هر درخواست یک بار خوانده می‌شود (پیش‌تر برای هر کلید دوباره از کش)
        $this->app->scoped(SiteCache::class);
        // scoped: قیمت نمایشی اقلام فقط در همان درخواست حافظه می‌شود
        $this->app->scoped(EffectivePrice::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureSuperAdmin();
        $this->configureRateLimiters();
        $this->configureActivityLog();
    }

    /**
     * مدل Activity متعلق به پکیج است، پس policy آن دستی ثبت می‌شود؛
     * و آی‌پی عامل هر رویداد هنگام ثبت از درخواست جاری پر می‌شود.
     * چرا نه در کنسول: دستور artisan و صف درخواست واقعی ندارند و آی‌پی 127.0.0.1 گمراه‌کننده می‌شود.
     */
    protected function configureActivityLog(): void
    {
        Gate::policy(Activity::class, ActivityPolicy::class);

        Activity::creating(function (Activity $activity): void {
            if ($activity->getAttribute('ip_address') === null && (! app()->runningInConsole() || app()->runningUnitTests())) {
                $activity->setAttribute('ip_address', request()->ip());
            }
        });
    }

    /**
     * سقف دریافت تصویر کپچای ثبت‌نام برای هر IP در دقیقه؛ دکمه «کد جدید» برای کاربر عادی کافی است
     * ولی جلوی پر کردن session و مصرف CPU (ساخت تصویر) را می‌گیرد.
     */
    protected function configureRateLimiters(): void
    {
        // ثبت نظر و رأی: سقف کم در دقیقه برای هر آی‌پی (جلوی هرزنامه و رأی‌سازی)
        RateLimiter::for('comments', fn (Request $request): Limit => Limit::perMinute(5)->by((string) $request->ip()));
        RateLimiter::for('poll-vote', fn (Request $request): Limit => Limit::perMinute(20)->by((string) $request->ip()));

        // عضویت خبرنامه و فرم تماس: سقف کم برای هر آی‌پی (جلوی هرزنامه و بمباران ایمیل دیگران)
        RateLimiter::for('newsletter', fn (Request $request): Limit => Limit::perMinute(5)->by((string) $request->ip()));
        RateLimiter::for('contact', fn (Request $request): Limit => Limit::perMinutes(10, 3)->by((string) $request->ip()));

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
     * جلوگیری از N+1 در توسعه: بارگذاری تنبل رابطه در سایت عمومی خطا می‌دهد تا همان لحظه دیده شود.
     * چرا پنل و تست‌ها فقط لاگ می‌شوند: Filament و تست‌های فاز ۳ در جاهایی رابطه را تنبل می‌خوانند
     * و آن بخش‌ها قبلاً بازبینی شده‌اند؛ سخت‌گیری فقط برای کد تازه‌ی سایت عمومی لازم است.
     * روی سرور اصلی (production) خاموش است تا یک رابطه‌ی فراموش‌شده صفحه را از کار نیندازد.
     */
    protected function configureLazyLoading(): void
    {
        Model::preventLazyLoading(! app()->isProduction());

        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation): void {
            $adminPath = AdminPanelPath::resolve();
            $inAdmin = $adminPath !== null && request()->is($adminPath.'*', 'livewire*');

            if ($inAdmin || app()->runningUnitTests() || app()->runningInConsole()) {
                Log::warning('بارگذاری تنبل رابطه: '.$model::class.'::'.$relation);

                return;
            }

            throw new LazyLoadingViolationException($model, $relation);
        });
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

        $this->configureLazyLoading();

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
