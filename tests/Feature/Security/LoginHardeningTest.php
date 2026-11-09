<?php

namespace Tests\Feature\Security;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\MyProfile;
use App\Filament\Resources\Users\Pages\ManageStaffUsers;
use App\Models\User;
use App\Services\Auth\AdminSecurity;
use App\Services\Auth\AdminSessions;
use App\Services\Auth\LoginLockout;
use App\Services\SettingService;
use App\Support\AdminPanelPath;
use App\Support\Security\StaffPasswordPolicy;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** سخت‌سازی ورود پنل (جایگزین ۲FA): قفل پیش‌رونده، رمز قوی، لاگ و آخرین ورود، باطل کردن نشست و قفل حساب */
class LoginHardeningTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const STRONG = 'Ava-news-strong-2026';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Cache::flush();
        // تصمیم مدیر پروژه: ورود پنل بدون ۲FA
        config(['admin.two_factor_required' => false]);
    }

    private function editor(string $password = self::STRONG): User
    {
        $user = $this->makePanelUser('editor', withTwoFactor: false, username: 'editor_one');
        $user->password = $password;
        $user->save();

        return $user;
    }

    /** فراخوانی Livewire از IP آزمایشی 127.0.0.1 است؛ رفتار چند IP جدا با خود سرویس قفل آزموده می‌شود */
    private function tryLogin(string $login, string $password): Testable
    {
        return Livewire::test(Login::class)->set('data.login', $login)->set('data.password', $password)->call('authenticate');
    }

    public function test_five_failures_lock_the_account_for_fifteen_minutes_even_with_the_right_password(): void
    {
        $user = $this->editor();
        foreach (range(1, 5) as $ignored) {
            $this->tryLogin($user->email, 'wrong-password-1')->assertHasErrors(['data.login']);
        }

        $locked = $this->tryLogin($user->email, self::STRONG)->assertHasErrors(['data.login']);
        $this->assertStringContainsString('۱۵ دقیقه', (string) $locked->errors()->first('data.login'));
        $this->assertGuest('admin');
        $this->assertSame(1, Activity::query()->where('event', 'login_locked')->count());

        $this->travel(16)->minutes();
        $this->tryLogin($user->email, self::STRONG)->assertHasNoErrors();
        $this->assertAuthenticatedAs($user, 'admin');
    }

    public function test_lock_is_progressive_and_independent_of_the_ip(): void
    {
        $lockout = app(LoginLockout::class);
        foreach (range(1, 5) as $index) {
            $lockout->recordFailure('editor_one', "10.0.0.{$index}");
        }
        // قفل حساب از هر IP دیگری هم برقرار است: ۱۵ دقیقه
        $this->assertSame(15 * 60, $lockout->secondsLeft('editor_one', '10.9.9.9'));

        $this->travel(16)->minutes();
        $this->assertSame(0, $lockout->secondsLeft('editor_one', '10.9.9.9'));
        foreach (range(1, 5) as $index) {
            $lockout->recordFailure('editor_one', "10.0.1.{$index}");
        }
        // قفل دوم در ۲۴ ساعت دو برابر: ۳۰ دقیقه
        $this->assertSame(30 * 60, $lockout->secondsLeft('editor_one', '10.9.9.9'));
    }

    public function test_one_ip_trying_many_accounts_is_locked_too(): void
    {
        $lockout = app(LoginLockout::class);
        foreach (range(1, 5) as $index) {
            $lockout->recordFailure("nobody{$index}@example.com", '10.5.5.5');
        }

        // همان IP برای حساب سالم هم بسته است؛ IP دیگر آزاد
        $this->assertGreaterThan(0, $lockout->secondsLeft('editor@example.com', '10.5.5.5'));
        $this->assertSame(0, $lockout->secondsLeft('editor@example.com', '10.6.6.6'));
    }

    public function test_attempts_and_lock_duration_come_from_settings(): void
    {
        app(SettingService::class)->set(AdminSecurity::ATTEMPTS_KEY, 3);
        app(SettingService::class)->set(AdminSecurity::LOCK_KEY, 60);
        $user = $this->editor();

        foreach (range(1, 3) as $ignored) {
            $this->tryLogin($user->email, 'wrong-password-1');
        }

        $this->assertStringContainsString('۶۰ دقیقه', (string) $this->tryLogin($user->email, self::STRONG)->errors()->first('data.login'));
    }

    public function test_weak_existing_password_must_be_changed_on_next_login_and_strong_one_need_not(): void
    {
        $weak = $this->editor('password');
        $this->tryLogin($weak->email, 'password')->assertHasNoErrors();
        $this->assertTrue($weak->fresh()->must_change_password);

        auth('admin')->logout();
        $strong = $this->makePanelUser('editor', withTwoFactor: false);
        $strong->password = self::STRONG;
        $strong->save();
        $this->tryLogin($strong->email, self::STRONG)->assertHasNoErrors();
        $this->assertFalse($strong->fresh()->must_change_password);
    }

    public function test_password_policy_rejects_short_unmixed_and_common_passwords(): void
    {
        foreach (['Short-1', 'onlyletterslongenough', '123456789012345', 'password1234', 'aaaa1111bbbb', 'Qwertyuiop123'] as $bad) {
            $this->assertFalse(StaffPasswordPolicy::isCompliant($bad), $bad);
        }
        $this->assertTrue(StaffPasswordPolicy::isCompliant(self::STRONG));

        $user = $this->editor();
        $this->actingAs($user, 'admin');
        Livewire::test(MyProfile::class)
            ->fillForm(['password' => 'password1234', 'passwordConfirmation' => 'password1234', 'currentPassword' => self::STRONG])
            ->call('save')
            ->assertHasFormErrors(['password']);
    }

    public function test_successful_and_failed_logins_are_logged_with_ip_and_profile_shows_previous_login(): void
    {
        $user = $this->editor();
        $this->tryLogin($user->email, 'wrong-password-1');
        $this->tryLogin($user->email, self::STRONG)->assertHasNoErrors();
        auth('admin')->logout();
        $this->travel(1)->hours();
        $this->tryLogin($user->email, self::STRONG)->assertHasNoErrors();

        $this->assertSame(1, Activity::query()->where('event', 'login_failed')->count());
        $this->assertSame(2, Activity::query()->where('event', 'login')->count());
        $fresh = $user->fresh();
        $this->assertNotNull($fresh->last_login_ip);
        $this->assertNotNull($fresh->previous_login_at);
        $this->assertTrue($fresh->last_login_at->gt($fresh->previous_login_at));
        $this->assertNotNull(Activity::query()->where('event', 'login_failed')->firstOrFail()->getAttribute('ip_address'));

        $this->actingAs($fresh, 'admin');
        Livewire::test(MyProfile::class)->assertSee('آخرین ورود قبلی')->assertSee((string) $fresh->previous_login_ip);
    }

    public function test_changing_own_password_closes_other_sessions_but_keeps_the_current_one(): void
    {
        $user = $this->editor();
        $this->actingAs($user, 'admin');
        app(AdminSessions::class)->remember($user);

        Livewire::test(MyProfile::class)
            ->fillForm(['password' => 'Brand-new-pass-2026', 'passwordConfirmation' => 'Brand-new-pass-2026', 'currentPassword' => self::STRONG])
            ->call('save')
            ->assertHasNoFormErrors();

        // همین نشست هم‌گام شده و می‌ماند
        $this->get($this->dashboardUrl())->assertOk();
        // نشست دیگری با شماره‌ی قدیمی خارج می‌شود
        $this->withSession([AdminSessions::SESSION_KEY => 0])->get($this->dashboardUrl())->assertRedirect($this->loginUrl());
        $this->assertGuest('admin');
    }

    public function test_super_admin_can_revoke_sessions_lock_and_unlock_a_user(): void
    {
        $admin = $this->makePanelUser('super_admin', withTwoFactor: false);
        $target = $this->editor();
        $this->actingAs($admin, 'admin');

        Livewire::test(ManageStaffUsers::class)->callAction(TestAction::make('revokeSessions')->table($target))->assertNotified('نشست‌های کاربر باطل شد');
        $this->assertSame(1, $target->fresh()->session_epoch);

        // قفل ورود بعد از تلاش ناموفق و برداشتن آن توسط مدیر کل
        $lockout = app(LoginLockout::class);
        foreach (range(1, 5) as $index) {
            $lockout->recordFailure((string) $target->email, "10.2.2.{$index}");
        }
        Livewire::test(ManageStaffUsers::class)->callAction(TestAction::make('unlockLogin')->table($target))->assertNotified('قفل ورود برداشته شد');
        $this->assertSame(0, $lockout->secondsLeft((string) $target->email, '10.3.3.3'));

        // قفل حساب: نشست باز همین حالا بسته می‌شود
        $this->actingAs($admin, 'admin');
        Livewire::test(ManageStaffUsers::class)->callAction(TestAction::make('toggleActive')->table($target));
        $this->assertFalse($target->fresh()->is_active);
        $this->actingAs($target->fresh(), 'admin')->get($this->dashboardUrl())->assertRedirect($this->loginUrl());
    }

    public function test_default_admin_path_is_still_404(): void
    {
        $this->get('/admin')->assertNotFound();
        $this->get('/admin/login')->assertNotFound();
        $this->get('/'.trim((string) AdminPanelPath::resolve(), '/').'/login')->assertOk();
    }
}
