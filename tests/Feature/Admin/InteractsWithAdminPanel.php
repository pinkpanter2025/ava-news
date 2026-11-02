<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;

/** ابزارهای مشترک تست‌های پنل: ساخت کاربر با نقش و ۲FA، و آدرس‌های پنل */
trait InteractsWithAdminPanel
{
    protected function setUpAdminPanel(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        // تست‌های Livewire بیرون از مسیر پنل اجرا می‌شوند، پس پنل جاری باید صریح تعیین شود
        Filament::setCurrentPanel('admin');
    }

    protected function makePanelUser(string $role, bool $active = true, bool $withTwoFactor = true, ?string $username = null): User
    {
        $user = User::factory()->create(['is_active' => $active, 'username' => $username]);
        $user->assignRole($role);

        if ($withTwoFactor) {
            $user->saveAppAuthenticationSecret(AppAuthentication::make()->generateSecret());
        }

        return $user;
    }

    /** کد TOTP معتبر همین لحظه، دقیقاً مثل اپلیکیشن احراز هویت */
    protected function currentTotpCode(User $user): string
    {
        return AppAuthentication::make()->getCurrentCode($user);
    }

    protected function dashboardUrl(): string
    {
        return (string) Filament::getPanel('admin')->getUrl();
    }

    protected function loginUrl(): string
    {
        return (string) Filament::getPanel('admin')->getLoginUrl();
    }
}
