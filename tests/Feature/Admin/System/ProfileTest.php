<?php

namespace Tests\Feature\Admin\System;

use App\Filament\Pages\Auth\MyProfile;
use App\Models\User;
use App\Services\Users\UserService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** «پروفایل من»: نام، نام کاربری، آواتار، تغییر رمز با رمز فعلی، رمز موقت اجباری */
class ProfileTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    private function profileUrl(): string
    {
        return (string) Filament::getPanel('admin')->getProfileUrl();
    }

    public function test_every_panel_role_can_open_the_profile(): void
    {
        foreach (['reporter', 'editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin')->get($this->profileUrl())->assertOk();
        }
    }

    public function test_profile_updates_name_and_username_only(): void
    {
        $user = $this->makePanelUser('reporter');
        $this->actingAs($user, 'admin');
        $email = $user->email;

        Livewire::test(MyProfile::class)
            ->fillForm(['name' => 'نام تازه', 'username' => 'My.New.Name'])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $user->fresh();
        $this->assertSame(['نام تازه', 'my.new.name', $email], [$fresh?->name, $fresh?->username, $fresh?->email]);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'users', 'event' => 'profile_updated']);
    }

    public function test_email_cannot_be_changed_from_the_profile(): void
    {
        $user = $this->makePanelUser('reporter');
        $this->actingAs($user, 'admin');
        $original = $user->email;

        Livewire::test(MyProfile::class)
            ->set('data.email', 'attacker@example.com')
            ->call('save');

        $this->assertSame($original, $user->fresh()?->email);
    }

    public function test_username_must_be_valid_and_unique(): void
    {
        User::factory()->create(['username' => 'taken.name']);
        $this->actingAs($this->makePanelUser('reporter'), 'admin');

        foreach (['Taken.Name', 'ab', 'bad name!', str_repeat('a', 31)] as $username) {
            Livewire::test(MyProfile::class)->fillForm(['username' => $username])->call('save')->assertHasFormErrors(['username']);
        }
    }

    public function test_role_and_active_state_cannot_be_changed_through_the_profile(): void
    {
        $user = $this->makePanelUser('reporter');
        $this->actingAs($user, 'admin');

        Livewire::test(MyProfile::class)
            ->set('data.role', 'super_admin')
            ->set('data.is_active', false)
            ->set('data.must_change_password', true)
            ->call('save');

        $fresh = $user->fresh();
        $this->assertTrue($fresh?->hasRole('reporter') && ! $fresh->hasRole('super_admin'));
        $this->assertTrue($fresh?->is_active);
        $this->assertFalse($fresh?->must_change_password);
    }

    // ---- رمز ----

    public function test_password_change_needs_the_current_password_and_min_12_characters(): void
    {
        $user = $this->makePanelUser('reporter');
        $this->actingAs($user, 'admin');
        $old = $user->password;

        // رمز فعلی غلط
        Livewire::test(MyProfile::class)
            ->fillForm(['password' => 'A-Brand-New-Pass-1', 'passwordConfirmation' => 'A-Brand-New-Pass-1', 'currentPassword' => 'wrong-current'])
            ->call('save')->assertHasFormErrors(['currentPassword']);

        // رمز کوتاه
        Livewire::test(MyProfile::class)
            ->fillForm(['password' => 'short1', 'passwordConfirmation' => 'short1', 'currentPassword' => 'password'])
            ->call('save')->assertHasFormErrors(['password']);

        // تکرار رمز نمی‌خواند
        Livewire::test(MyProfile::class)
            ->fillForm(['password' => 'A-Brand-New-Pass-1', 'passwordConfirmation' => 'different-pass-12', 'currentPassword' => 'password'])
            ->call('save')->assertHasFormErrors(['password']);

        $this->assertSame($old, $user->fresh()?->password);

        // درست
        Livewire::test(MyProfile::class)
            ->fillForm(['password' => 'A-Brand-New-Pass-1', 'passwordConfirmation' => 'A-Brand-New-Pass-1', 'currentPassword' => 'password'])
            ->call('save')->assertHasNoFormErrors();

        $this->assertTrue(Hash::check('A-Brand-New-Pass-1', (string) $user->fresh()?->password));
        $logs = (string) json_encode(DB::table('activity_log')->where('log_name', 'users')->get()->all());
        $this->assertStringContainsString('password_changed', $logs);
        $this->assertStringNotContainsString('A-Brand-New-Pass', $logs);
    }

    public function test_password_stays_unchanged_when_the_field_is_empty(): void
    {
        $user = $this->makePanelUser('reporter');
        $this->actingAs($user, 'admin');
        $old = $user->password;

        Livewire::test(MyProfile::class)->fillForm(['name' => 'فقط نام'])->call('save')->assertHasNoFormErrors();

        $this->assertSame($old, $user->fresh()?->password);
    }

    // ---- رمز موقت اجباری ----

    public function test_user_with_a_temporary_password_is_sent_to_the_profile_until_he_changes_it(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $user = $this->makePanelUser('editor');
        app(UserService::class)->setTemporaryPassword($user, 'Temp-Pass-12345', $admin);
        $user->refresh();
        $this->assertTrue($user->must_change_password);

        $this->actingAs($user, 'admin');

        // هر صفحه‌ی دیگر به پروفایل برمی‌گردد
        $this->get($this->dashboardUrl())->assertRedirect($this->profileUrl());
        // خود پروفایل باز است
        $this->get($this->profileUrl())->assertOk();

        Livewire::test(MyProfile::class)
            ->fillForm(['password' => 'My-Own-Strong-Pass-1', 'passwordConfirmation' => 'My-Own-Strong-Pass-1', 'currentPassword' => 'Temp-Pass-12345'])
            ->call('save')->assertHasNoFormErrors();

        $this->assertFalse($user->fresh()?->must_change_password);
        // درخواست تازه با نشست تازه: حالا همه‌ی صفحه‌ها باز است
        $this->flushSession();
        $this->actingAs($user->fresh() ?? $user, 'admin')->get($this->dashboardUrl())->assertOk();
    }

    public function test_changing_other_fields_does_not_clear_the_temporary_password_flag(): void
    {
        $user = $this->makePanelUser('editor');
        $user->forceFill(['must_change_password' => true])->save();
        $this->actingAs($user, 'admin');

        Livewire::test(MyProfile::class)->fillForm(['name' => 'نام دیگر'])->call('save');

        $this->assertTrue($user->fresh()?->must_change_password);
    }

    public function test_two_factor_management_appears_only_when_it_is_on(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');

        config(['admin.two_factor_required' => true]);
        $this->assertTrue(Filament::getPanel('admin')->hasMultiFactorAuthentication());

        config(['admin.two_factor_required' => false]);
        $this->assertFalse(Filament::getPanel('admin')->hasMultiFactorAuthentication());
    }

    public function test_avatar_path_from_the_browser_must_be_a_known_media(): void
    {
        $user = $this->makePanelUser('reporter');
        $this->actingAs($user, 'admin');

        Livewire::test(MyProfile::class)
            ->set('data.avatar', ['x' => 'media/2026/not-ours.webp'])
            ->call('save');

        $this->assertNotSame('media/2026/not-ours.webp', $user->fresh()?->avatar);
    }
}
