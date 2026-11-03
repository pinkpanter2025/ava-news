<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** کاربر غیرفعال نباید در سایت عمومی وارد شود یا وارد بماند */
class InactiveUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_inactive_user_cannot_log_in_with_correct_password(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest('web');
    }

    public function test_active_user_still_logs_in(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_user_deactivated_during_session_is_logged_out_on_next_request(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user, 'web');

        $user->forceFill(['is_active' => false])->save();

        $this->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest('web');
    }
}
