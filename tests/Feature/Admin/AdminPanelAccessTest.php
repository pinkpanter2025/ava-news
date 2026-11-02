<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPanelAccessTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    public function test_only_active_staff_can_access_the_panel(): void
    {
        $panel = Filament::getPanel('admin');

        foreach (['reporter', 'editor', 'chief_editor', 'super_admin'] as $role) {
            $this->assertTrue($this->makePanelUser($role)->canAccessPanel($panel), $role);
        }

        $this->assertFalse($this->makePanelUser('member')->canAccessPanel($panel));
        $this->assertFalse($this->makePanelUser('editor', active: false)->canAccessPanel($panel));
        $this->assertFalse(User::factory()->create(['is_active' => true])->canAccessPanel($panel));
    }

    public function test_member_gets_forbidden_on_dashboard(): void
    {
        $this->actingAs($this->makePanelUser('member'), 'admin')
            ->get($this->dashboardUrl())
            ->assertForbidden();
    }

    public function test_inactive_staff_is_logged_out_and_redirected_to_login(): void
    {
        $this->actingAs($this->makePanelUser('editor', active: false), 'admin')
            ->get($this->dashboardUrl())
            ->assertRedirect($this->loginUrl());

        $this->assertGuest('admin');
    }

    public function test_staff_deactivated_during_session_is_logged_out_on_next_request(): void
    {
        $editor = $this->makePanelUser('editor');

        $this->actingAs($editor, 'admin')->get($this->dashboardUrl())->assertOk();

        $editor->forceFill(['is_active' => false])->save();

        $this->get($this->dashboardUrl())->assertRedirect($this->loginUrl());
        $this->assertGuest('admin');
    }

    public function test_public_site_login_does_not_grant_panel_access(): void
    {
        // ورود از سایت عمومی (گارد web) نباید ورود دومرحله‌ای پنل را دور بزند
        $this->actingAs($this->makePanelUser('editor'), 'web')
            ->get($this->dashboardUrl())
            ->assertRedirect($this->loginUrl());
    }

    public function test_staff_without_two_factor_is_forced_to_set_it_up(): void
    {
        $this->actingAs($this->makePanelUser('editor', withTwoFactor: false), 'admin')
            ->get($this->dashboardUrl())
            ->assertRedirect(Filament::getPanel('admin')->getSetUpRequiredMultiFactorAuthenticationUrl());
    }

    public function test_two_factor_setup_is_not_shown_when_disabled(): void
    {
        config(['admin.two_factor_required' => false]);

        $this->actingAs($this->makePanelUser('editor', withTwoFactor: false), 'admin')
            ->get($this->dashboardUrl())
            ->assertOk();
    }

    public function test_panel_is_rendered_in_persian_and_rtl_with_local_font(): void
    {
        $response = $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->dashboardUrl());

        $response->assertOk()
            ->assertSee('lang="fa"', false)
            ->assertSee('dir="rtl"', false)
            ->assertSee(asset('fonts/vazirmatn/vazirmatn.css'), false)
            ->assertDontSee('fonts.bunny.net', false)
            ->assertDontSee('fonts.googleapis.com', false);
    }
}
