<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;

/** ابزارهای مشترک تست‌های پنل: ساخت کاربر با نقش، و آدرس‌های پنل */
trait InteractsWithAdminPanel
{
    protected function setUpAdminPanel(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        // تست‌های Livewire بیرون از مسیر پنل اجرا می‌شوند، پس پنل جاری باید صریح تعیین شود
        Filament::setCurrentPanel('admin');
    }

    protected function makePanelUser(string $role, bool $active = true, ?string $username = null): User
    {
        $user = User::factory()->create(['is_active' => $active, 'username' => $username]);
        $user->assignRole($role);

        return $user;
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
