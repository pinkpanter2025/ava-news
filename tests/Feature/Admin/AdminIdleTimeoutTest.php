<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\Admin\LogoutIdleAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminIdleTimeoutTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    public function test_activity_within_the_idle_limit_keeps_the_session(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->dashboardUrl())->assertOk();

        // هر درخواست، زمان را تمدید می‌کند: دو بار ۵۹ دقیقه = ۱۱۸ دقیقه بدون خروج (پیش‌فرض ۶۰ دقیقه)
        $this->travel(59)->minutes();
        $this->get($this->dashboardUrl())->assertOk();

        $this->travel(59)->minutes();
        $this->get($this->dashboardUrl())->assertOk();

        $this->assertAuthenticated('admin');
    }

    public function test_user_is_logged_out_after_the_default_sixty_minutes_of_inactivity(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->dashboardUrl())->assertOk();

        $this->travel(61)->minutes();

        $this->get($this->dashboardUrl())->assertRedirect($this->loginUrl());
        $this->assertGuest('admin');
        // session باطل شده است، پس زمان قدیمی هم باقی نمانده
        $this->assertNull(session(LogoutIdleAdmin::SESSION_KEY));
    }
}
