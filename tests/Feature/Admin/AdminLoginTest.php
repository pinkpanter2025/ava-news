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

    public function test_staff_logs_in_with_email_and_password_only(): void
    {
        $editor = $this->makePanelUser('editor');

        // ورود یک‌مرحله‌ای است: ایمیل + رمز (+ کپچا که در تست‌ها خاموش است) مستقیم به داشبورد می‌برد
        $this->submitPassword($editor)
            ->assertHasNoErrors()
            ->assertRedirect($this->dashboardUrl());

        $this->assertAuthenticatedAs($editor, 'admin');
    }

    public function test_staff_logs_in_with_username_case_insensitively(): void
    {
        $editor = $this->makePanelUser('editor', username: 'ava.editor');

        // بزرگی و کوچکی حروف مهم نیست، چون نام کاربری با حروف کوچک ذخیره و جست‌وجو می‌شود
        $this->submitPassword($editor, login: 'Ava.Editor')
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

    public function test_limits_and_logging_stay_active(): void
    {
        $editor = $this->makePanelUser('editor');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->submitPassword($editor, 'wrong-password')->assertHasErrors(['data.login']);
        }

        // تلاش ششم به قفل موقت می‌خورد (رمز حتی بررسی نمی‌شود)
        $this->submitPassword($editor)->assertHasErrors(['data.login']);
        $this->assertGuest('admin');
        $this->assertSame(5, Activity::query()->where('event', 'login_failed')->count());
        $this->assertSame(1, Activity::query()->where('event', 'login_locked')->count());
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

        // تلاش ششم حتی با رمز درست رد می‌شود: قفل موقت ۱۵ دقیقه
        $sixth = $this->submitPassword($editor)->assertHasErrors(['data.login']);
        $this->assertStringContainsString('بسته است', (string) $sixth->errors()->first('data.login'));
        $this->assertGuest('admin');

        // یک دقیقه بعد هنوز قفل است؛ بعد از ۱۵ دقیقه دوباره مجاز
        $this->travel(61)->seconds();
        $this->submitPassword($editor)->assertHasErrors(['data.login']);
        $this->assertGuest('admin');
        $this->travel(15)->minutes();
        $this->submitPassword($editor)->assertHasNoErrors();
        $this->assertAuthenticatedAs($editor, 'admin');
    }

    public function test_successful_login_is_logged(): void
    {
        $editor = $this->makePanelUser('editor');

        $this->submitPassword($editor);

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
