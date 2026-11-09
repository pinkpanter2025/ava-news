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

    /** مرحله اول ورود: ایمیل (یا شناسه دلخواه) و رمز */
    private function submitPassword(User $user, string $password = 'password', ?string $login = null): Testable
    {
        return Livewire::test(Login::class)
            ->set('data.login', $login ?? $user->email)
            ->set('data.password', $password)
            ->call('authenticate');
    }

    public function test_staff_logs_in_with_email_password_and_valid_totp_code(): void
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

    public function test_staff_logs_in_with_username_case_insensitively_and_valid_totp_code(): void
    {
        $editor = $this->makePanelUser('editor', username: 'ava.editor');

        // بزرگی و کوچکی حروف مهم نیست، چون نام کاربری با حروف کوچک ذخیره و جست‌وجو می‌شود
        $component = $this->submitPassword($editor, login: 'Ava.Editor')->assertHasNoErrors();
        $this->assertGuest('admin');

        $component
            ->set('data.multiFactor.app.code', $this->currentTotpCode($editor))
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect($this->dashboardUrl());

        $this->assertAuthenticatedAs($editor, 'admin');
    }

    public function test_failure_message_is_identical_for_existing_and_unknown_accounts(): void
    {
        $editor = $this->makePanelUser('editor', username: 'known_editor');
        $member = $this->makePanelUser('member');
        $inactive = $this->makePanelUser('editor', active: false);

        $attempts = [
            [$editor, 'wrong-password', $editor->email],        // ایمیل موجود، رمز غلط
            [$editor, 'wrong-password', 'known_editor'],        // نام کاربری موجود، رمز غلط
            [$editor, 'password', 'nobody@example.com'],        // ایمیل ناموجود
            [$editor, 'password', 'unknown_user'],              // نام کاربری ناموجود
            [$member, 'password', null],                        // عضو عادی با رمز درست
        ];

        foreach ($attempts as [$user, $password, $login]) {
            $this->assertSame(
                [__('filament-panels::auth/pages/login.messages.failed')],
                $this->submitPassword($user, $password, $login)->errors()->get('data.login'),
            );
        }

        // حساب غیرفعال بعد از پایان قفل موقت IP (۵ تلاش ناموفق ← ۱۵ دقیقه)
        $this->travel(16)->minutes();
        $this->assertSame(
            [__('filament-panels::auth/pages/login.messages.failed')],
            $this->submitPassword($inactive)->errors()->get('data.login'),
        );
    }

    public function test_failed_login_with_username_logs_the_username_but_never_the_password(): void
    {
        $editor = $this->makePanelUser('editor', username: 'log_editor');

        $this->submitPassword($editor, 'wrong-secret-value', 'log_editor');

        $activity = Activity::query()->where('event', 'login_failed')->sole();

        $this->assertSame('log_editor', $activity->properties['username']);
        $this->assertSame($editor->id, $activity->subject_id);
        $this->assertStringNotContainsString('wrong-secret-value', (string) json_encode($activity->getAttributes()));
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
            $this->submitPassword($editor, 'wrong-password')->assertHasErrors(['data.login']);
        }

        // تلاش ششم به قفل موقت می‌خورد (رمز حتی بررسی نمی‌شود)
        $this->submitPassword($editor)->assertHasErrors(['data.login']);
        $this->assertGuest('admin');
        $this->assertSame(5, Activity::query()->where('event', 'login_failed')->count());
        $this->assertSame(1, Activity::query()->where('event', 'login_locked')->count());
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
            $this->submitPassword($user)->assertHasErrors(['data.login']);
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
            $this->submitPassword($editor, 'wrong-password')->assertHasErrors(['data.login']);
        }

        // تلاش ششم حتی با رمز درست رد می‌شود (به مرحله کد دومرحله‌ای هم نمی‌رسد): قفل موقت ۱۵ دقیقه
        $sixth = $this->submitPassword($editor)->assertHasErrors(['data.login']);
        $this->assertNull($sixth->get('userUndertakingMultiFactorAuthentication'));
        $this->assertStringContainsString('بسته است', (string) $sixth->errors()->first('data.login'));
        $this->assertGuest('admin');

        // یک دقیقه بعد هنوز قفل است؛ بعد از ۱۵ دقیقه دوباره مجاز
        $this->travel(61)->seconds();
        $this->assertNull($this->submitPassword($editor)->get('userUndertakingMultiFactorAuthentication'));
        $this->travel(15)->minutes();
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
            ->set('data.login', 'nobody@example.com')
            ->set('data.password', 'whatever')
            ->call('authenticate')
            ->assertHasErrors(['data.login']);

        $this->assertDatabaseHas('activity_log', [
            'log_name' => LogAuthenticationActivity::LOG_NAME,
            'event' => 'login_failed',
            'subject_id' => null,
        ]);
    }
}
