<?php

namespace App\Filament\Pages\Auth;

use App\Listeners\LogAuthenticationActivity;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * صفحه ورود پنل.
 * محدودیت تلاش (۵ بار در دقیقه برای هر IP، و ۵ بار برای کد دومرحله‌ای هر کاربر) از خود Filament می‌آید.
 */
class Login extends BaseLogin
{
    /**
     * گزینه «مرا به خاطر بسپار» عمداً حذف شده است:
     * کوکی remember بعد از خروج خودکار ۳۰ دقیقه‌ای، کاربر را بدون رمز و کد دومرحله‌ای دوباره وارد می‌کرد.
     */
    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getEmailFormComponent(),
                $this->getPasswordFormComponent(),
            ]);
    }

    /** همان ورود Filament، به‌علاوه ثبت لاگ وقتی کد دومرحله‌ای نادرست است */
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        try {
            return parent::authenticate();
        } catch (ValidationException $exception) {
            $this->logTwoFactorFailureIfChallenged();

            throw $exception;
        }
    }

    /**
     * اگر خطای اعتبارسنجی در مرحله دوم رخ داده باشد (رمز قبلاً درست بوده)، ثبت می‌شود.
     * رمز نادرست در مرحله اول از طریق رویداد Failed لاراول جداگانه ثبت می‌شود و اینجا تکرار نمی‌شود،
     * چون Filament در آن حالت وضعیت مرحله دوم را خالی می‌کند.
     */
    private function logTwoFactorFailureIfChallenged(): void
    {
        if (blank($this->userUndertakingMultiFactorAuthentication)) {
            return;
        }

        $user = $this->getUserUndertakingMultiFactorAuthentication();

        if ($user instanceof Model) {
            app(LogAuthenticationActivity::class)->logTwoFactorFailure($user, Filament::getAuthGuard());
        }
    }
}
