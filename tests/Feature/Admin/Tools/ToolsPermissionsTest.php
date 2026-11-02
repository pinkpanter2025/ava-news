<?php

namespace Tests\Feature\Admin\Tools;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** نگاشت دسترسی‌های نظرها، نظرسنجی، پیام تماس، صفحات، منوها، خبرنامه و تبلیغات به نقش‌ها (seeder و migration داده‌ای) */
class ToolsPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_11_02_160000_add_tools_and_content_permissions.php';

    /** دسترسی‌های دبیر به بالا */
    private const EDITOR_PERMISSIONS = [
        'comments.reply', 'comments.delete',
        'polls.view', 'polls.create', 'polls.update', 'polls.delete',
        'contact_messages.view', 'contact_messages.reply',
        'pages.view', 'pages.create', 'pages.update', 'pages.delete', 'pages.restore',
        'menus.view', 'menus.update',
        'newsletter.view', 'newsletter.create', 'newsletter.delete', 'newsletter.export',
        'ads.view', 'ads.update',
    ];

    /** @return list<string> */
    private function permissionsOf(string $role): array
    {
        return Role::findByName($role, 'web')->permissions->pluck('name')->sort()->values()->all();
    }

    public function test_seeder_maps_permissions_to_roles(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->assertSame([], array_values(array_diff(self::EDITOR_PERMISSIONS, $this->permissionsOf($role))), $role);
        }

        // حذف پیام تماس فقط مدیر کل
        $this->assertContains('contact_messages.delete', $this->permissionsOf('super_admin'));
        $this->assertNotContains('contact_messages.delete', $this->permissionsOf('chief_editor'));
        $this->assertNotContains('contact_messages.delete', $this->permissionsOf('editor'));

        // خبرنگار و عضو هیچ‌کدام را ندارند
        $pattern = '/^(comments\.(reply|delete|approve|view)|polls|contact_messages|pages|menus|newsletter|ads)/';
        $this->assertSame([], array_values(array_filter($this->permissionsOf('reporter'), fn (string $p): bool => preg_match($pattern, $p) === 1)));
        $this->assertSame([], $this->permissionsOf('member'));
    }

    public function test_data_migration_adds_permissions_idempotently_without_removing_anything(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        // شبیه‌سازی دیتابیس فعلی: دسترسی‌های این فاز وجود ندارد و دسترسی دستی مدیر نباید از بین برود
        foreach (['editor', 'chief_editor', 'super_admin'] as $roleName) {
            Role::findByName($roleName, 'web')->revokePermissionTo(self::EDITOR_PERMISSIONS);
        }
        Role::findByName('chief_editor', 'web')->givePermissionTo('comments.delete'); // وضعیت قبلی سردبیر
        Permission::findOrCreate('custom.manual', 'web');
        Role::findByName('editor', 'web')->givePermissionTo('custom.manual');
        Permission::findByName('contact_messages.delete', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $migration = require database_path('migrations/'.self::MIGRATION);
        $migration->up();
        $afterFirst = ['editor' => $this->permissionsOf('editor'), 'chief' => $this->permissionsOf('chief_editor'), 'super' => $this->permissionsOf('super_admin')];
        $migration->up();

        $this->assertSame($afterFirst, ['editor' => $this->permissionsOf('editor'), 'chief' => $this->permissionsOf('chief_editor'), 'super' => $this->permissionsOf('super_admin')]);
        $this->assertContains('custom.manual', $this->permissionsOf('editor'));
        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->assertSame([], array_values(array_diff(self::EDITOR_PERMISSIONS, $this->permissionsOf($role))), $role);
        }
        $this->assertContains('contact_messages.delete', $this->permissionsOf('super_admin'));
        $this->assertNotContains('contact_messages.delete', $this->permissionsOf('editor'));
        // خبرنگار از این migration هیچ دسترسی نمی‌گیرد
        $this->assertSame([], array_values(array_intersect(self::EDITOR_PERMISSIONS, $this->permissionsOf('reporter'))));
    }
}
