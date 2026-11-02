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

    public function test_activity_within_thirty_minutes_keeps_the_session(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->dashboardUrl())->assertOk();

        // هر درخواست، زمان را تمدید می‌کند: دو بار ۲۹ دقیقه = ۵۸ دقیقه بدون خروج
        $this->travel(29)->minutes();
        $this->get($this->dashboardUrl())->assertOk();

        $this->travel(29)->minutes();
        $this->get($this->dashboardUrl())->assertOk();

        $this->assertAuthenticated('admin');
    }

    public function test_user_is_logged_out_after_thirty_minutes_of_inactivity(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->dashboardUrl())->assertOk();

        $this->travel(31)->minutes();

        $this->get($this->dashboardUrl())->assertRedirect($this->loginUrl());
        $this->assertGuest('admin');
        // session باطل شده است، پس زمان قدیمی هم باقی نمانده
        $this->assertNull(session(LogoutIdleAdmin::SESSION_KEY));
    }
}
