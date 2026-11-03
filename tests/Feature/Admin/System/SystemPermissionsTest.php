<?php

namespace Tests\Feature\Admin\System;

use App\Filament\Pages\BackupManagement;
use App\Filament\Pages\FeatureManagement;
use App\Filament\Pages\RolePermissions;
use App\Filament\Pages\SiteSettings;
use App\Filament\Pages\StorageManagement;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\Users\MemberUserResource;
use App\Filament\Resources\Users\StaffUserResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** ماتریس دسترسی بخش «سیستم»: هر صفحه دقیقاً برای نقش‌های درست باز است و در گروه «سیستم» قرار دارد */
class SystemPermissionsTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function matrix(): array
    {
        $superOnly = ['super_admin'];

        return [
            'staff users' => [StaffUserResource::class, $superOnly],
            'members' => [MemberUserResource::class, $superOnly],
            'roles' => [RolePermissions::class, $superOnly],
            'site settings' => [SiteSettings::class, $superOnly],
            'storage' => [StorageManagement::class, $superOnly],
            'backups' => [BackupManagement::class, $superOnly],
            'features' => [FeatureManagement::class, ['super_admin', 'chief_editor']],
            'activity log' => [ActivityLogResource::class, ['super_admin', 'chief_editor']],
        ];
    }

    /** @param  list<string>  $allowedRoles */
    #[DataProvider('matrix')]
    public function test_each_system_page_is_open_only_to_its_roles(string $class, array $allowedRoles): void
    {
        foreach (['reporter', 'editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');

            $this->assertSame(in_array($role, $allowedRoles, true), $class::canAccess(), "{$class} / {$role}");
        }
    }

    #[DataProvider('matrix')]
    public function test_each_system_page_lives_in_the_system_navigation_group(string $class, array $allowedRoles): void
    {
        $this->assertNotSame([], $allowedRoles);
        $this->assertSame('سیستم', $class::getNavigationGroup());
    }
}
