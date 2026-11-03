<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Captcha\CaptchaService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::registration());
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Test User',
            'username' => 'test.user_1',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ];
    }

    public function test_registration_screen_can_be_rendered()
    {
        $response = $this->get(route('register'));

        $response->assertOk();
    }

    public function test_new_users_can_register()
    {
        $response = $this->post(route('register.store'), $this->payload());

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_registered_user_is_an_active_member_with_a_normalized_username(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->post(route('register.store'), $this->payload(['username' => 'Test.User_1']));

        $user = User::query()->where('email', 'test@example.com')->firstOrFail();
        $this->assertTrue($user->is_active);
        $this->assertSame('test.user_1', $user->username);
        $this->assertTrue($user->hasRole('member'));
        $this->assertFalse($user->hasAnyRole(['reporter', 'editor', 'chief_editor', 'super_admin']));
        $this->assertFalse($user->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_username_is_required_unique_and_must_match_the_pattern(): void
    {
        User::factory()->create(['username' => 'taken_name']);

        foreach (['', 'ab', 'has space', 'bad-dash', 'نام_فارسی', str_repeat('a', 31), 'Taken_Name'] as $username) {
            $this->post(route('register.store'), $this->payload(['username' => $username]))
                ->assertSessionHasErrors('username');
        }

        $this->assertGuest();
    }

    // ---- بدون سرویس ایمیل (EMAIL_ENABLED=false) ----

    public function test_without_email_service_the_user_is_verified_and_active_immediately(): void
    {
        config(['mail.enabled' => false]);

        $this->post(route('register.store'), $this->payload());

        $user = User::query()->where('email', 'test@example.com')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->is_active);

        // کاربر تأییدنشده به صفحه تأیید می‌رفت؛ اینجا مستقیم به داشبورد می‌رسد
        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }

    public function test_with_email_service_the_user_must_verify_the_email(): void
    {
        config(['mail.enabled' => true]);

        $this->post(route('register.store'), $this->payload());

        $this->assertNull(User::query()->where('email', 'test@example.com')->firstOrFail()->email_verified_at);
    }

    public function test_forgot_password_link_is_hidden_when_email_service_is_off(): void
    {
        config(['mail.enabled' => false]);
        $this->get(route('login'))->assertInertia(fn ($page) => $page->where('canResetPassword', false));

        config(['mail.enabled' => true]);
        $this->get(route('login'))->assertInertia(fn ($page) => $page->where('canResetPassword', true));
    }

    public function test_password_reset_and_verification_routes_are_closed_without_the_email_service(): void
    {
        config(['mail.enabled' => false]);

        $this->get('/forgot-password')->assertNotFound();
        $this->post('/forgot-password', ['email' => 'a@example.com'])->assertNotFound();
        $this->get('/reset-password/some-token')->assertNotFound();
        $this->post('/reset-password', ['token' => 't', 'email' => 'a@example.com', 'password' => 'password', 'password_confirmation' => 'password'])->assertNotFound();
        $this->actingAs(User::factory()->unverified()->create())->get('/email/verify')->assertNotFound();
        $this->post('/email/verification-notification')->assertNotFound();

        config(['mail.enabled' => true]);
        auth('web')->logout();

        $this->get('/forgot-password')->assertOk();
    }

    public function test_frontend_route_helpers_exist_whatever_the_email_switch_is(): void
    {
        // Wayfinder از روی مسیرهای ثبت‌شده فایل TypeScript می‌سازد؛ اگر این مسیرها شرطی ثبت شوند build و tsc خراب می‌شود
        foreach (['password.request', 'password.email', 'password.reset', 'password.update', 'verification.notice', 'verification.send'] as $name) {
            $this->assertTrue(Route::has($name), $name);
        }
    }

    // ---- کپچای ثبت‌نام ----

    public function test_register_screen_tells_whether_captcha_is_enabled(): void
    {
        config(['captcha.enabled' => true]);
        $this->get(route('register'))->assertInertia(fn ($page) => $page->where('captchaEnabled', true));

        config(['captcha.enabled' => false]);
        $this->get(route('register'))->assertInertia(fn ($page) => $page->where('captchaEnabled', false));
    }

    public function test_wrong_captcha_rejects_the_registration(): void
    {
        config(['captcha.enabled' => true]);
        $this->get(route('captcha.register'))->assertOk();

        $this->post(route('register.store'), $this->payload(['captcha' => '00000']))
            ->assertSessionHasErrors('captcha');

        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'test@example.com')->count());
    }

    public function test_missing_captcha_rejects_the_registration(): void
    {
        config(['captcha.enabled' => true]);

        $this->post(route('register.store'), $this->payload())->assertSessionHasErrors('captcha');
        $this->assertGuest();
    }

    public function test_correct_captcha_is_accepted_once_and_cannot_be_reused(): void
    {
        config(['captcha.enabled' => true]);
        $code = app(CaptchaService::class)->generate(CaptchaService::SCOPE_REGISTER);

        $this->post(route('register.store'), $this->payload(['captcha' => $code]))
            ->assertSessionDoesntHaveErrors();
        $this->assertAuthenticated();
        auth()->logout();

        // همان کد دوباره (حتی با ایمیل دیگر) رد می‌شود
        $this->post(route('register.store'), $this->payload([
            'username' => 'second_user',
            'email' => 'second@example.com',
            'captcha' => $code,
        ]))->assertSessionHasErrors('captcha');
    }

    public function test_expired_captcha_is_rejected(): void
    {
        config(['captcha.enabled' => true]);
        $code = app(CaptchaService::class)->generate(CaptchaService::SCOPE_REGISTER);

        $this->travel(6)->minutes();

        $this->post(route('register.store'), $this->payload(['captcha' => $code]))
            ->assertSessionHasErrors('captcha');
    }

    public function test_register_captcha_image_is_a_png_that_is_never_cached(): void
    {
        config(['captcha.enabled' => true]);

        $response = $this->get(route('captcha.register'));

        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_register_captcha_image_is_not_found_when_captcha_is_off(): void
    {
        config(['captcha.enabled' => false]);

        $this->get(route('captcha.register'))->assertNotFound();
    }

    public function test_register_captcha_is_separate_from_the_admin_login_captcha(): void
    {
        config(['captcha.enabled' => true]);
        $service = app(CaptchaService::class);
        $adminCode = $service->generate(CaptchaService::SCOPE_ADMIN_LOGIN);
        $registerCode = $service->generate(CaptchaService::SCOPE_REGISTER);

        $this->assertTrue($service->verify($adminCode, CaptchaService::SCOPE_ADMIN_LOGIN));
        $this->assertTrue($service->verify($registerCode, CaptchaService::SCOPE_REGISTER));
    }
}
