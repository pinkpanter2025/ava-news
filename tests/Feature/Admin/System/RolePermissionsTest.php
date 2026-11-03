<?php

namespace Tests\Feature\Admin\System;

use App\Filament\Pages\RolePermissions;
use App\Services\AdminActionException;
use App\Services\Users\RolePermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** صفحه نقش‌ها: مشاهده و ویرایش دسترسی‌ها با چک‌باکس، نقش مدیر کل قفل است */
class RolePermissionsTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    private function service(): RolePermissionService
    {
        return app(RolePermissionService::class);
    }

    public function test_only_super_admin_opens_the_page(): void
    {
        foreach (['super_admin' => true, 'chief_editor' => false, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $response = $this->actingAs($this->makePanelUser($role), 'admin')->get(RolePermissions::getUrl());
            $allowed ? $response->assertOk() : $response->assertForbidden();
        }
    }

    public function test_catalog_is_grouped_in_persian_and_hides_super_only_permissions(): void
    {
        $catalog = $this->service()->catalog();

        $this->assertSame('مشاهده', $catalog['اخبار']['news.view']);
        $this->assertSame('انتشار', $catalog['اخبار']['news.publish']);
        $this->assertSame('حذف دائمی', $catalog['اخبار']['news.force_delete']);

        $all = array_merge(...array_map('array_keys', array_values($catalog)));
        foreach (RolePermissionService::SUPER_ONLY as $hidden) {
            $this->assertNotContains($hidden, $all);
        }
    }

    public function test_editable_roles_exclude_super_admin(): void
    {
        $roles = $this->service()->editableRoles();

        $this->assertSame(['reporter', 'editor', 'chief_editor', 'member'], array_keys($roles));
        $this->assertSame('دبیر', $roles['editor']);
    }

    public function test_sync_adds_and_removes_permissions_and_takes_effect_immediately(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $reporter = $this->makePanelUser('reporter');
        $this->assertFalse($reporter->can('news.publish'));

        $result = $this->service()->sync('reporter', ['news.view', 'news.publish'], $admin);

        $this->assertContains('news.publish', $result['added']);
        $this->assertContains('news.create', $result['removed']);
        $this->assertTrue($reporter->fresh()?->can('news.publish'));
        $this->assertFalse($reporter->fresh()?->can('news.create'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'roles', 'event' => 'permissions_changed']);
    }

    public function test_unchanged_sync_logs_nothing(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $same = $this->service()->permissionsOf('editor');
        $before = DB::table('activity_log')->count();

        $result = $this->service()->sync('editor', $same, $admin);

        $this->assertSame(['added' => [], 'removed' => []], $result);
        $this->assertSame($before, DB::table('activity_log')->count());
    }

    public function test_super_admin_role_cannot_be_edited(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $before = Role::findByName('super_admin', 'web')->permissions()->count();

        try {
            $this->service()->sync('super_admin', ['news.view'], $admin);
            $this->fail('باید رد می‌شد.');
        } catch (AdminActionException) {
            $this->assertSame($before, Role::findByName('super_admin', 'web')->permissions()->count());
        }
    }

    public function test_only_super_admin_can_sync_even_with_the_permission_given_manually(): void
    {
        $chief = $this->makePanelUser('chief_editor');
        $chief->givePermissionTo('roles.manage');

        $this->expectException(AdminActionException::class);

        $this->service()->sync('reporter', ['news.view'], $chief);
    }

    public function test_unknown_and_super_only_permissions_in_the_input_are_ignored(): void
    {
        $admin = $this->makePanelUser('super_admin');

        $this->service()->sync('editor', ['news.view', 'made.up', 'ai.manage', 'roles.manage', 'system.manage', '<script>'], $admin);

        $role = Role::findByName('editor', 'web');
        $this->assertTrue($role->hasPermissionTo('news.view'));
        foreach (['ai.manage', 'roles.manage', 'system.manage'] as $superOnly) {
            $this->assertFalse($role->hasPermissionTo($superOnly));
        }
        $this->assertNull(Permission::query()->where('name', 'made.up')->first());
    }

    public function test_manually_granted_super_only_permissions_are_kept_by_the_page(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $role = Role::findByName('chief_editor', 'web');
        $role->givePermissionTo('ai.manage');

        $this->service()->sync('chief_editor', ['news.view'], $admin);

        $this->assertTrue(Role::findByName('chief_editor', 'web')->hasPermissionTo('ai.manage'));
    }

    public function test_page_loads_the_role_permissions_and_saves_checkbox_changes(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $component = Livewire::test(RolePermissions::class)
            ->assertSet('role', 'reporter')
            ->assertSet('selected', $this->service()->permissionsOf('reporter'))
            ->assertSeeHtml('data-permission="news.publish"');

        $component
            ->set('selected', ['news.view', 'news.publish'])
            ->call('save')
            ->assertNotified('دسترسی‌های نقش ذخیره شد');

        $this->assertEqualsCanonicalizing(['news.view', 'news.publish'], $this->service()->permissionsOf('reporter'));

        $component->set('role', 'editor')->assertSet('selected', $this->service()->permissionsOf('editor'));
    }

    public function test_page_shows_super_admin_read_only(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $component = Livewire::test(RolePermissions::class)->set('role', 'super_admin');

        $this->assertTrue($component->instance()->isReadOnly());
        $component->assertSee('قابل ویرایش نیست');

        $before = Role::findByName('super_admin', 'web')->permissions()->count();
        $component->set('selected', ['news.view'])->call('save')->assertNotified('ذخیره نشد');
        $this->assertSame($before, Role::findByName('super_admin', 'web')->permissions()->count());
    }

    public function test_page_save_rejects_a_forged_role_name(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(RolePermissions::class)
            ->set('role', 'no_such_role')
            ->set('selected', ['news.view'])
            ->call('save')
            ->assertNotified('ذخیره نشد');
    }
}
