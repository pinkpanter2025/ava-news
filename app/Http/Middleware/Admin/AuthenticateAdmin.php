<?php

namespace App\Http\Middleware\Admin;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;

/**
 * احراز هویت پنل با یک قدم اضافه: کاربری که در میانه session غیرفعال شده، کامل خارج می‌شود.
 *
 * چرا: Filament خودش در هر درخواست canAccessPanel را بررسی می‌کند ولی فقط خطای ۴۰۳ می‌دهد
 * و session معتبر می‌ماند. کاربر غیرفعال نباید هیچ session فعالی داشته باشد.
 * کاربر فعالی که فقط نقش پنل ندارد همان ۴۰۳ را می‌گیرد (رفتار پیش‌فرض Filament).
 */
class AuthenticateAdmin extends Authenticate
{
    /**
     * @param  array<string>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        $user = Filament::auth()->user();

        if ($user instanceof User && ! $user->is_active) {
            Filament::auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            // بعد از خروج، Authenticate والد کاربر را به صفحه ورود هدایت می‌کند
        }

        parent::authenticate($request, $guards);
    }
}
