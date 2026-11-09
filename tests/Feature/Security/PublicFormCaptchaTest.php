<?php

namespace Tests\Feature\Security;

use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\Captcha\CaptchaService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** بازبینی امنیتی فاز ۷: ورود عضو، فراموشی رمز و خبرنامه هم کپچا دارند؛ فراموشی رمز سقف درخواست دارد */
class PublicFormCaptchaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Cache::flush();
        config(['captcha.enabled' => true]);
    }

    /** کد درست همان‌طور که تصویر می‌سازد در نشست ذخیره می‌شود */
    private function code(string $scope): string
    {
        $this->get('/captcha/'.$scope)->assertOk();

        return app(CaptchaService::class)->generate($scope);
    }

    public function test_member_login_needs_a_valid_captcha(): void
    {
        $user = User::factory()->create(['email' => 'member@example.com', 'password' => 'a-strong-Password-1']);

        $this->post('/login', ['email' => 'member@example.com', 'password' => 'a-strong-Password-1'])->assertSessionHasErrors('captcha');
        $this->assertGuest();

        $this->post('/login', ['email' => 'member@example.com', 'password' => 'a-strong-Password-1', 'captcha' => $this->code('login')]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_wrong_captcha_never_reaches_the_password_check(): void
    {
        User::factory()->create(['email' => 'member@example.com']);

        $this->post('/login', ['email' => 'member@example.com', 'password' => 'wrong', 'captcha' => '00000'])
            ->assertSessionHasErrors('captcha')
            ->assertSessionDoesntHaveErrors('email');
    }

    public function test_newsletter_subscription_needs_a_captcha_in_both_languages(): void
    {
        $this->post('/newsletter/subscribe', ['email' => 'reader@example.com'])->assertSessionHasErrors('captcha');
        $this->post('/en/newsletter/subscribe', ['email' => 'reader@example.com'])->assertSessionHasErrors('captcha');
        $this->assertSame(0, NewsletterSubscriber::query()->count());

        $this->post('/newsletter/subscribe', ['email' => 'reader@example.com', 'captcha' => $this->code('newsletter')])->assertSessionHasNoErrors();
        $this->assertSame(1, NewsletterSubscriber::query()->count());
    }

    public function test_forgot_password_needs_a_captcha_and_is_rate_limited(): void
    {
        $this->post('/forgot-password', ['email' => 'someone@example.com'])->assertSessionHasErrors('captcha');

        foreach (range(1, 4) as $ignored) {
            $this->post('/forgot-password', ['email' => 'someone@example.com']);
        }
        // ششمین درخواست در ۱۵ دقیقه از یک IP رد می‌شود
        $this->post('/forgot-password', ['email' => 'someone@example.com'])->assertStatus(429);
    }

    public function test_captcha_images_exist_for_the_new_public_scopes_and_the_flag_is_shared(): void
    {
        foreach (['login', 'forgot', 'newsletter'] as $scope) {
            $this->get('/captcha/'.$scope)->assertOk()->assertHeader('Content-Type', 'image/png');
        }
        $this->get('/captcha/admin_login')->assertNotFound();

        $this->get('/login')->assertInertia(fn ($page) => $page->where('captchaEnabled', true));
    }
}
