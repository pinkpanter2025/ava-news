<?php

namespace Tests\Feature\Admin\Content;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** نگاشت دسترسی‌های مدیریت دسته، برچسب، اسلایدر و رسانه به نقش‌ها (seeder و migration داده‌ای) */
class ContentPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_11_02_150100_add_content_management_permissions.php';

    /** @return list<string> */
    private function permissionsOf(string $role): array
    {
        return Role::findByName($role, 'web')->permissions->pluck('name')->sort()->values()->all();
    }

    public function test_seeder_maps_new_permissions_to_roles(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $editorOnly = ['categories.create', 'categories.update', 'categories.delete', 'categories.restore',
            'tags.view', 'tags.create', 'tags.update', 'tags.delete', 'tags.merge',
            'slider.view', 'slider.create', 'slider.update', 'slider.delete', 'media.delete'];

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->assertEqualsCanonicalizing([], array_diff($editorOnly, $this->permissionsOf($role)), $role);
        }

        // خبرنگار فقط آپلود و دیدن/ویرایش رسانه خودش (محدودیت مالکیت در policy)
        $reporter = $this->permissionsOf('reporter');
        $this->assertEqualsCanonicalizing(['media.view', 'media.create', 'media.update'], array_values(array_filter($reporter, fn (string $p): bool => str_starts_with($p, 'media.'))));
        $this->assertSame([], array_values(array_filter($reporter, fn (string $p): bool => preg_match('/^(categories|tags|slider)\./', $p) === 1)));

        // حذف دائمی دسته فقط مدیر کل
        $this->assertContains('categories.force_delete', $this->permissionsOf('super_admin'));
        $this->assertNotContains('categories.force_delete', $this->permissionsOf('chief_editor'));
        $this->assertNotContains('categories.force_delete', $this->permissionsOf('editor'));
        $this->assertSame([], $this->permissionsOf('member'));
    }

    public function test_data_migration_adds_permissions_to_existing_roles_idempotently_without_removing_anything(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        // شبیه‌سازی دیتابیس فعلی: دبیر قبل از این فاز؛ دسترسی دستی مدیر هم نباید از بین برود
        $editor = Role::findByName('editor', 'web');
        $editor->revokePermissionTo(['tags.merge', 'slider.view', 'media.delete']);
        Permission::findOrCreate('custom.manual', 'web');
        $editor->givePermissionTo('custom.manual');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $migration = require database_path('migrations/'.self::MIGRATION);
        $migration->up();
        $migration->up();

        $permissions = $this->permissionsOf('editor');
        foreach (['tags.merge', 'slider.view', 'media.delete', 'custom.manual', 'news.publish'] as $name) {
            $this->assertContains($name, $permissions);
        }
        $this->assertSame(count($permissions), count(array_unique($permissions)));
    }
}
