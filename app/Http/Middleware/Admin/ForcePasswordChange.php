<?php

namespace App\Http\Middleware\Admin;

use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

/**
 * کاربری که رمز موقت دارد (must_change_password) تا رمز خودش را نگذاشته فقط به صفحه «پروفایل من» و خروج دسترسی دارد.
 *
 * چرا middleware پایدار پنل: باید روی درخواست‌های Livewire همان صفحه پروفایل (ذخیره‌ی رمز) هم اجازه بدهد و روی درخواست‌های
 * Livewire صفحه‌های دیگر ببندد؛ برای Livewire آدرس اصلی صفحه (نه آدرس /livewire/update) ملاک است.
 */
class ForcePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! $user->must_change_password) {
            return $next($request);
        }

        $panel = Filament::getCurrentOrDefaultPanel();
        $profilePath = trim((string) parse_url($panel->getProfileUrl() ?? '', PHP_URL_PATH), '/');
        $logoutPath = trim((string) parse_url($panel->getLogoutUrl(), PHP_URL_PATH), '/');
        $current = trim((string) parse_url($request->hasHeader('X-Livewire') ? Livewire::originalUrl() : $request->url(), PHP_URL_PATH), '/');

        if ($current === $profilePath || $current === $logoutPath) {
            return $next($request);
        }

        Notification::make()->warning()->title('ابتدا رمز خودتان را بگذارید')->body('رمز فعلی موقت است؛ رمز تازه‌ی حداقل ۱۲ نویسه‌ای انتخاب کنید.')->send();

        return redirect()->to((string) $panel->getProfileUrl());
    }
}
