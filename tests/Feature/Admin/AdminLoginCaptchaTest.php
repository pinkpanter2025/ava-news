<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use App\Services\Captcha\CaptchaService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * کپچای ورود پنل. کپچا در phpunit.xml خاموش است و اینجا روشن می‌شود؛
 * کد از CaptchaService::generate() گرفته می‌شود، یعنی همان متدی که تصویر را می‌سازد (منطق دور زده نمی‌شود).
 */
class AdminLoginCaptchaTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        config(['captcha.enabled' => true]);
    }

    private function captcha(): CaptchaService
    {
        return app(CaptchaService::class);
    }

    /** مرحله اول ورود با کپچا روی یک کامپوننت (تازه یا موجود) */
    private function submit(User $user, ?string $captchaCode, string $password = 'password', ?Testable $component = null): Testable
    {
        return ($component ?? Livewire::test(Login::class))
            ->set('data.login', $user->email)
            ->set('data.password', $password)
            ->set('data.captcha', $captchaCode)
            ->call('authenticate');
    }

    public function test_correct_captcha_and_password_lead_straight_to_the_dashboard(): void
    {
        $editor = $this->makePanelUser('editor', username: 'captcha_editor');

        Livewire::test(Login::class)
            ->set('data.login', 'captcha_editor')
            ->set('data.password', 'password')
            ->set('data.captcha', $this->captcha()->generate())
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect($this->dashboardUrl());

        $this->assertAuthenticatedAs($editor, 'admin');
    }

    public function test_wrong_captcha_is_rejected_on_the_captcha_field_before_password_check(): void
    {
        $editor = $this->makePanelUser('editor');
        $code = $this->captcha()->generate();
        $wrongCode = str_pad((string) (((int) $code + 1) % 100000), 5, '0', STR_PAD_LEFT);

        $component = $this->submit($editor, $wrongCode)
            ->assertHasErrors(['data.captcha'])
            ->assertHasNoErrors(['data.login']);

        $this->assertSame([Login::CAPTCHA_ERROR], $component->errors()->get('data.captcha'));
        // رمز درست بود ولی بدون کپچای معتبر وارد نمی‌شود
        $this->assertGuest('admin');
    }

    public function test_missing_captcha_is_rejected(): void
    {
        $this->submit($this->makePanelUser('editor'), null)->assertHasErrors(['data.captcha']);

        $this->assertGuest('admin');
    }

    public function test_captcha_code_is_single_use_even_after_a_failed_attempt(): void
    {
        $editor = $this->makePanelUser('editor');
        $code = $this->captcha()->generate();

        // تلاش اول با کد درست ولی رمز غلط: کد مصرف می‌شود
        $component = $this->submit($editor, $code, 'wrong-password')->assertHasErrors(['data.login']);

        // همان کد دوباره (حتی با رمز درست) رد می‌شود
        $this->submit($editor, $code, component: $component)->assertHasErrors(['data.captcha']);
        $this->assertGuest('admin');
    }

    public function test_captcha_code_cannot_be_reused_after_a_successful_login(): void
    {
        $editor = $this->makePanelUser('editor');
        $code = $this->captcha()->generate();

        $this->submit($editor, $code)->assertHasNoErrors();
        auth('admin')->logout();

        // کامپوننت تازه (مثلاً تب دیگر) با همان کد
        $this->submit($editor, $code)->assertHasErrors(['data.captcha']);
    }

    public function test_captcha_expires_after_five_minutes(): void
    {
        $editor = $this->makePanelUser('editor');
        $code = $this->captcha()->generate();

        $this->travel(5)->minutes();
        $this->travel(1)->seconds();

        $this->submit($editor, $code)->assertHasErrors(['data.captcha']);
    }

    public function test_captcha_within_five_minutes_is_accepted_and_persian_digits_work(): void
    {
        $editor = $this->makePanelUser('editor');
        $code = $this->captcha()->generate();

        $this->travel(4)->minutes();

        // کاربر با صفحه‌کلید فارسی رقم فارسی تایپ می‌کند
        $persianCode = strtr($code, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
        $this->submit($editor, $persianCode)->assertHasNoErrors();

        $this->assertAuthenticatedAs($editor, 'admin');
    }

    public function test_wrong_captcha_counts_toward_the_login_rate_limit(): void
    {
        $editor = $this->makePanelUser('editor');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->submit($editor, 'xxxxx')->assertHasErrors(['data.captcha']);
        }

        // تلاش ششم حتی با کپچا و رمز درست رد می‌شود (کپچای غلط هم تلاش ناموفق است و قفل می‌کند)
        $this->submit($editor, $this->captcha()->generate())->assertHasErrors(['data.login']);
        $this->assertGuest('admin');

        $this->travel(16)->minutes();
        $this->submit($editor, $this->captcha()->generate())->assertHasNoErrors();
        $this->assertAuthenticatedAs($editor, 'admin');
    }

    public function test_login_page_shows_captcha_image_and_new_code_button(): void
    {
        $this->get($this->loginUrl())
            ->assertOk()
            ->assertSee('کد امنیتی')
            ->assertSee('کد جدید')
            ->assertSee(Filament::getPanel('admin')->route('captcha', ['v' => 0]), false);
    }

    public function test_captcha_image_is_a_png_served_with_no_store(): void
    {
        $response = $this->get(Filament::getPanel('admin')->route('captcha'));

        $response->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith("\x89PNG", (string) $response->getContent());
    }

    public function test_captcha_image_route_lives_under_the_secret_panel_path_only(): void
    {
        $this->assertStringStartsWith(
            url(config('admin.path').'/'),
            Filament::getPanel('admin')->route('captcha'),
        );
        $this->get('/captcha')->assertNotFound();
    }

    public function test_captcha_image_returns_not_found_when_captcha_is_disabled(): void
    {
        config(['captcha.enabled' => false]);

        $this->get(Filament::getPanel('admin')->route('captcha'))->assertNotFound();
    }
}
