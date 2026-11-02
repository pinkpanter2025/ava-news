<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Auth\Login;
use App\Listeners\LogAuthenticationActivity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AdminLoginTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    /** مرحله اول ورود: ایمیل و رمز */
    private function submitPassword(User $user, string $password = 'password'): Testable
    {
        return Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', $password)
            ->call('authenticate');
    }

    public function test_staff_logs_in_with_password_and_valid_totp_code(): void
    {
        $editor = $this->makePanelUser('editor');

        $component = $this->submitPassword($editor)->assertHasNoErrors();

        // رمز درست به‌تنهایی کافی نیست: هنوز وارد نشده و منتظر کد دومرحله‌ای است
        $this->assertGuest('admin');
        $this->assertNotNull($component->get('userUndertakingMultiFactorAuthentication'));

        $component
            ->set('data.multiFactor.app.code', $this->currentTotpCode($editor))
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect($this->dashboardUrl());

        $this->assertAuthenticatedAs($editor, 'admin');
    }

    public function test_staff_logs_in_with_password_only_when_two_factor_is_disabled(): void
    {
        config(['admin.two_factor_required' => false]);

        // هم کاربری که کد ندارد و هم کاربری که قبلاً کد تنظیم کرده، فقط با رمز وارد می‌شوند
        foreach ([$this->makePanelUser('editor', withTwoFactor: false), $this->makePanelUser('editor')] as $editor) {
            $this->submitPassword($editor)
                ->assertHasNoErrors()
                ->assertRedirect($this->dashboardUrl());

            $this->assertAuthenticatedAs($editor, 'admin');
            auth('admin')->logout();
        }
    }

    public function test_limits_and_logging_stay_active_when_two_factor_is_disabled(): void
    {
        config(['admin.two_factor_required' => false]);
        $editor = $this->makePanelUser('editor', withTwoFactor: false);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->submitPassword($editor, 'wrong-password')->assertHasErrors(['data.email']);
        }

        $this->submitPassword($editor)->assertNotified();
        $this->assertGuest('admin');
        $this->assertSame(5, Activity::query()->where('event', 'login_failed')->count());
    }

    public function test_wrong_totp_code_is_rejected_and_logged(): void
    {
        $editor = $this->makePanelUser('editor');

        $this->submitPassword($editor)
            ->set('data.multiFactor.app.code', '000000')
            ->call('authenticate')
            ->assertHasErrors(['data.multiFactor.app.code']);

        $this->assertGuest('admin');
        $this->assertDatabaseHas('activity_log', [
            'log_name' => LogAuthenticationActivity::LOG_NAME,
            'event' => 'two_factor_failed',
            'subject_id' => $editor->id,
        ]);
    }

    public function test_member_and_inactive_staff_cannot_log_in_even_with_correct_password(): void
    {
        foreach ([$this->makePanelUser('member'), $this->makePanelUser('editor', active: false)] as $user) {
            $this->submitPassword($user)->assertHasErrors(['data.email']);
        }

        $this->assertGuest('admin');
    }

    public function test_remember_me_option_is_not_offered(): void
    {
        Livewire::test(Login::class)->assertDontSee('data.remember');
    }

    public function test_sixth_login_attempt_within_a_minute_is_rejected(): void
    {
        $editor = $this->makePanelUser('editor');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->submitPassword($editor, 'wrong-password')->assertHasErrors(['data.email']);
        }

        // تلاش ششم حتی با رمز درست رد می‌شود (به مرحله کد دومرحله‌ای هم نمی‌رسد)
        $sixth = $this->submitPassword($editor)->assertNotified();
        $this->assertNull($sixth->get('userUndertakingMultiFactorAuthentication'));
        $this->assertGuest('admin');

        // بعد از یک دقیقه دوباره مجاز است
        $this->travel(61)->seconds();
        $this->assertNotNull($this->submitPassword($editor)->get('userUndertakingMultiFactorAuthentication'));
    }

    public function test_successful_login_is_logged(): void
    {
        $editor = $this->makePanelUser('editor');

        $this->submitPassword($editor)
            ->set('data.multiFactor.app.code', $this->currentTotpCode($editor))
            ->call('authenticate');

        $activity = Activity::query()->where('log_name', LogAuthenticationActivity::LOG_NAME)
            ->where('event', 'login')->sole();

        $this->assertSame($editor->id, $activity->causer_id);
        $this->assertSame('admin', $activity->properties['guard']);
        $this->assertArrayHasKey('ip', $activity->properties->all());
    }

    public function test_failed_login_logs_email_and_ip_but_never_the_password(): void
    {
        $editor = $this->makePanelUser('editor');

        $this->submitPassword($editor, 'wrong-secret-value');

        $activity = Activity::query()->where('log_name', LogAuthenticationActivity::LOG_NAME)
            ->where('event', 'login_failed')->sole();

        $this->assertSame($editor->email, $activity->properties['email']);
        $this->assertSame('127.0.0.1', $activity->properties['ip']);
        $this->assertNull($activity->causer_id);
        $this->assertStringNotContainsString('wrong-secret-value', (string) json_encode($activity->getAttributes()));
    }

    public function test_failed_login_with_unknown_email_is_logged(): void
    {
        Livewire::test(Login::class)
            ->set('data.email', 'nobody@example.com')
            ->set('data.password', 'whatever')
            ->call('authenticate')
            ->assertHasErrors(['data.email']);

        $this->assertDatabaseHas('activity_log', [
            'log_name' => LogAuthenticationActivity::LOG_NAME,
            'event' => 'login_failed',
            'subject_id' => null,
        ]);
    }
}
