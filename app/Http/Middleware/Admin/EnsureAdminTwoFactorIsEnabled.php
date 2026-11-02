<?php

namespace App\Http\Middleware\Admin;

use Closure;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Illuminate\Http\Request;

/**
 * اجبار تنظیم کد دومرحله‌ای، فقط وقتی ADMIN_2FA_REQUIRED روشن است.
 * Filament این middleware را هنگام ثبت مسیرها به صفحه‌ها می‌چسباند؛ بررسی دوباره در لحظه درخواست
 * لازم است تا با route:cache یا تغییر مقدار، کاربر به صفحه تنظیم کدی که خاموش است فرستاده نشود.
 */
class EnsureAdminTwoFactorIsEnabled extends EnsureMultiFactorAuthenticationIsEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! config('admin.two_factor_required')) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
