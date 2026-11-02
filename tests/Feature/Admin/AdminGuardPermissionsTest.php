<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * نقش‌ها روی گارد web ساخته می‌شوند ولی پنل با گارد admin کار می‌کند؛
 * بررسی نقش و دسترسی باید در پنل هم درست جواب بدهد.
 */
class AdminGuardPermissionsTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    public function test_can_and_has_role_work_for_user_logged_into_the_panel(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        $this->assertTrue($editor->can('news.publish'));
        $this->assertTrue($editor->hasRole('editor'));
        $this->assertTrue(Gate::forUser($editor)->allows('comments.approve'));

        // دسترسی که نقش ندارد نباید داده شود
        // دبیر حذف نرم و بازگردانی دارد، ولی حذف دائمی فقط برای مدیر کل است
        $this->assertTrue($editor->can('news.delete'));
        $this->assertTrue($editor->can('news.restore'));
        $this->assertFalse($editor->can('news.force_delete'));
        $this->assertFalse($editor->can('users.update'));
        $this->assertFalse($editor->hasRole('chief_editor'));
    }

    public function test_reporter_has_only_basic_news_permissions_in_the_panel(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');

        $this->assertTrue($reporter->can('news.create'));
        $this->assertFalse($reporter->can('news.publish'));
        $this->assertFalse($reporter->can('comments.view'));
    }

    public function test_every_permission_is_resolved_on_the_web_guard_whatever_the_current_guard(): void
    {
        $chief = $this->makePanelUser('chief_editor');

        foreach (['admin', 'web'] as $guard) {
            $this->actingAs($chief, $guard);

            $this->assertTrue($chief->can('categories.update'), "can() failed on guard {$guard}");
            $this->assertTrue($chief->hasAnyRole(['chief_editor']), "hasRole failed on guard {$guard}");
        }
    }

    public function test_super_admin_has_all_permissions_in_the_panel(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $this->actingAs($admin, 'admin');

        $this->assertTrue($admin->can('users.delete'));
        $this->assertTrue($admin->can('settings.update'));
    }
}
