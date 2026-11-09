<?php

namespace App\Filament\Pages\Auth;

use App\Listeners\LogAuthenticationActivity;
use App\Models\User;
use App\Services\Auth\AdminSecurity;
use App\Services\Auth\LoginLockout;
use App\Services\Captcha\CaptchaService;
use App\Support\PersianFormat;
use App\Support\Security\StaffPasswordPolicy;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use SensitiveParameter;

/**
 * صفحه ورود پنل: ورود با ایمیل یا نام کاربری، رمز و کپچای داخلی.
 *
 * ترتیب بررسی در هر تلاش: ۱) محدودیت تلاش Filament (۵ بار در دقیقه برای هر IP)
 * ۲) کپچا ۳) رمز. چون کپچا بعد از محدودیت بررسی می‌شود، کپچای غلط هم یک تلاش حساب می‌شود
 * و نمی‌توان با کپچای غلط محدودیت را دور زد. کد دومرحله‌ای جداگانه (۵ بار برای هر کاربر) محدود می‌شود.
 */
class Login extends BaseLogin
{
    public const CAPTCHA_ERROR = 'کد امنیتی نادرست است یا منقضی شده.';

    /**
     * شناسه ورودی (ایمیل یا نام کاربری) که کپچای آن در مرحله اول درست بوده است.
     * در مرحله دوم (کد دومرحله‌ای) فقط برای همین شناسه کپچا دوباره خواسته نمی‌شود؛ اگر کسی وسط کار
     * شناسه را عوض کند، باید دوباره کپچا بدهد. Locked است تا مرورگر نتواند آن را تغییر دهد.
     */
    #[Locked]
    public ?string $captchaPassedFor = null;

    /**
     * شماره نسخه تصویر کپچا؛ بعد از هر تلاش یکی زیاد می‌شود تا آدرس تصویر عوض شود
     * و مرورگر خودش تصویر (و کد) تازه بگیرد، بدون بارگذاری مجدد صفحه.
     */
    #[Locked]
    public int $captchaVersion = 0;

    /**
     * گزینه «مرا به خاطر بسپار» عمداً حذف شده است:
     * کوکی remember بعد از خروج خودکار ۳۰ دقیقه‌ای، کاربر را بدون رمز و کد دومرحله‌ای دوباره وارد می‌کرد.
     */
    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getLoginFormComponent(),
                $this->getPasswordFormComponent(),
                $this->getCaptchaFormComponent(),
            ]);
    }

    /**
     * همان ورود Filament، به‌علاوه:
     * - قفل موقت پیش‌رونده برای هر حساب و هر IP (پیش‌فرض ۵ تلاش ← ۱۵ دقیقه)؛ در زمان قفل حتی رمز درست هم پذیرفته نمی‌شود؛
     * - رمز فعلیِ ضعیف (پیش از سیاست تازه) پاک نمی‌شود ولی پرچم «تغییر اجباری رمز» می‌خورد؛
     * - ثبت لاگ کد دومرحله‌ای نادرست و باطل کردن کپچا بعد از هر تلاش.
     */
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $wasInSecondStep = $this->isInMultiFactorStep();
        $login = trim((string) ($this->data['login'] ?? ''));
        $password = (string) ($this->data['password'] ?? '');
        $ip = (string) request()->ip();
        $lockout = app(LoginLockout::class);
        $secondsLeft = $lockout->secondsLeft($login, $ip);

        try {
            if ($secondsLeft > 0) {
                throw ValidationException::withMessages(['data.login' => self::lockedMessage($secondsLeft)]);
            }

            $response = parent::authenticate();
        } catch (ValidationException $exception) {
            $this->logTwoFactorFailureIfChallenged();
            // تلاش در زمان قفل دوباره شمرده نمی‌شود (قفل را بی‌پایان تمدید نکند)
            if ($secondsLeft === 0) {
                $this->recordFailedAttempt($lockout, $login, $ip);
            }

            throw $exception;
        } finally {
            // در مرحله دوم که هنوز منتظر کد است، کپچایی نمایش داده نمی‌شود و نباید عوض شود
            if (! ($wasInSecondStep && $this->isInMultiFactorStep())) {
                $this->resetCaptcha();
            }
        }

        $user = Filament::auth()->user();
        if ($user instanceof User) {
            $lockout->clearAccount($login);
            // رمز قدیمیِ خارج از سیاست تازه: در همین ورود به صفحه‌ی تغییر رمز فرستاده می‌شود
            if ($password !== '' && ! StaffPasswordPolicy::isCompliant($password) && ! $user->must_change_password) {
                $user->forceFill(['must_change_password' => true])->saveQuietly();
            }
        }

        return $response;
    }

    /** پیام قفل (بدون لو دادن وجود حساب؛ برای هر شناسه‌ی واردشده یکسان است) */
    public static function lockedMessage(int $secondsLeft): string
    {
        $minutes = max(1, (int) ceil($secondsLeft / 60));

        return 'به‌دلیل تلاش‌های ناموفق پشت‌سرهم، ورود تا '.PersianFormat::number($minutes).' دقیقه‌ی دیگر بسته است.';
    }

    private function recordFailedAttempt(LoginLockout $lockout, string $login, string $ip): void
    {
        if ($login === '' && $ip === '') {
            return;
        }

        if ($lockout->recordFailure($login, $ip)) {
            activity(LogAuthenticationActivity::LOG_NAME)
                ->event('login_locked')
                ->causedByAnonymous()
                ->withProperties(['ip' => $ip, 'login' => mb_substr($login, 0, 191), 'minutes' => app(AdminSecurity::class)->lockMinutes()])
                ->log('login_locked');
        }
    }

    /**
     * تشخیص خودکار: اگر @ دارد ایمیل است، وگرنه نام کاربری (نام کاربری طبق قاعده مدل @ ندارد).
     * کپچا اینجا بررسی می‌شود چون Filament این متد را بعد از محدودیت تلاش و قبل از بررسی رمز صدا می‌زند.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        $login = trim((string) ($data['login'] ?? ''));

        $this->ensureCaptchaIsValid($login, $data['captcha'] ?? null);

        $identifier = str_contains($login, '@')
            ? ['email' => $login]
            : ['username' => User::normalizeUsername($login)];

        return $identifier + ['password' => $data['password'] ?? ''];
    }

    /**
     * برای ایمیل یا نام کاربری ناموجود، کاربر غیرفعال، عضو عادی و رمز غلط دقیقاً همین یک پیام نمایش داده می‌شود
     * تا نتوان فهمید حسابی وجود دارد یا نه. فقط کلید فیلد عوض شده (فیلد ایمیل به login تغییر کرده است).
     */
    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.login' => __('filament-panels::auth/pages/login.messages.failed'),
        ]);
    }

    protected function getLoginFormComponent(): Component
    {
        return TextInput::make('login')
            ->label('ایمیل یا نام کاربری')
            ->required()
            ->maxLength(255)
            ->autocomplete('username')
            ->autofocus()
            ->extraInputAttributes(['dir' => 'ltr']);
    }

    protected function getCaptchaFormComponent(): Component
    {
        return TextInput::make('captcha')
            ->label('کد امنیتی')
            ->visible(fn (): bool => app(CaptchaService::class)->isEnabled())
            // در مرحله دوم فرم اول پنهان است ولی دوباره اعتبارسنجی می‌شود؛ آنجا کپچا لازم نیست
            ->required(fn (): bool => ! $this->isInMultiFactorStep())
            ->maxLength(10)
            ->autocomplete(false)
            ->inputMode('numeric')
            ->extraInputAttributes(['dir' => 'ltr'])
            ->aboveContent(fn (): HtmlString => new HtmlString(view('filament.admin.captcha-image', [
                'imageUrl' => Filament::getCurrentOrDefaultPanel()->route('captcha', ['v' => $this->captchaVersion]),
            ])->render()));
    }

    /**
     * در مرحله دوم، فقط اگر شناسه همان شناسه‌ای باشد که کپچای آن قبلاً درست بوده، کپچا لازم نیست.
     * در غیر این صورت به مرحله اول برمی‌گردیم تا بدون کپچای معتبر به مرحله کد دومرحله‌ای نرسد.
     */
    private function ensureCaptchaIsValid(string $login, mixed $input): void
    {
        $captcha = app(CaptchaService::class);

        if (! $captcha->isEnabled()) {
            return;
        }

        if ($this->isInMultiFactorStep() && is_string($this->captchaPassedFor) && hash_equals($this->captchaPassedFor, $login)) {
            return;
        }

        if (! $captcha->verify(is_string($input) ? $input : null)) {
            $this->userUndertakingMultiFactorAuthentication = null;
            $this->captchaPassedFor = null;

            throw ValidationException::withMessages(['data.captcha' => self::CAPTCHA_ERROR]);
        }

        $this->captchaPassedFor = $login;
    }

    /** کد فعلی باطل، فیلد خالی و تصویر تازه می‌شود؛ تا هر کد فقط برای یک تلاش ورود قابل استفاده باشد */
    private function resetCaptcha(): void
    {
        app(CaptchaService::class)->forget();

        $this->captchaVersion++;
        $this->data = [...($this->data ?? []), 'captcha' => null];

        // خطای ورود یعنی مرحله اول دوباره نمایش داده می‌شود؛ شناسه تأییدشده دیگر معتبر نیست
        if (! $this->isInMultiFactorStep()) {
            $this->captchaPassedFor = null;
        }
    }

    private function isInMultiFactorStep(): bool
    {
        return filled($this->userUndertakingMultiFactorAuthentication);
    }

    /**
     * اگر خطای اعتبارسنجی در مرحله دوم رخ داده باشد (رمز قبلاً درست بوده)، ثبت می‌شود.
     * رمز نادرست در مرحله اول از طریق رویداد Failed لاراول جداگانه ثبت می‌شود و اینجا تکرار نمی‌شود،
     * چون Filament در آن حالت وضعیت مرحله دوم را خالی می‌کند.
     */
    private function logTwoFactorFailureIfChallenged(): void
    {
        if (! $this->isInMultiFactorStep()) {
            return;
        }

        $user = $this->getUserUndertakingMultiFactorAuthentication();

        if ($user instanceof Model) {
            app(LogAuthenticationActivity::class)->logTwoFactorFailure($user, Filament::getAuthGuard());
        }
    }
}
