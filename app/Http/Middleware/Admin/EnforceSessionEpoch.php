<?php

namespace App\Http\Middleware\Admin;

use App\Models\User;
use App\Services\Auth\AdminSessions;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * نشست پنلی که بعد از تغییر رمز، «باطل کردن نشست‌ها» یا قفل حساب کهنه شده، همین‌جا خارج می‌شود.
 * حساب غیرفعال (قفل‌شده توسط مدیر) هم با اولین درخواست بعدی خارج می‌شود، نه فقط در ورود بعدی.
 */
class EnforceSessionEpoch
{
    public function __construct(private readonly AdminSessions $sessions) {}

    /**
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if ($user instanceof User && (! $user->is_active || $this->sessions->isStale($user))) {
            Filament::auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw new AuthenticationException('Session revoked.', [Filament::getAuthGuard()], Filament::getLoginUrl());
        }

        return $next($request);
    }
}
