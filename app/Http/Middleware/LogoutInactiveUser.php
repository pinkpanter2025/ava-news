<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * کاربر غیرفعال در سایت عمومی (گارد web) نباید وارد بماند.
 * ورود با رمز در Fortify::authenticateUsing بسته شده است؛ این middleware بقیه راه‌ها را می‌بندد:
 * ورود با passkey، و کاربری که وسط session توسط مدیر غیرفعال شده است.
 */
class LogoutInactiveUser
{
    private const GUARD = 'web';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard(self::GUARD)->user();

        if ($user instanceof User && (! $user->is_active || $user->is_system)) {
            Auth::guard(self::GUARD)->logout();

            // session کامل باطل شود تا هیچ داده‌ای از کاربر غیرفعال باقی نماند
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }

        return $next($request);
    }
}
