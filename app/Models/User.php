<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $avatar
 * @property bool $is_active
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $app_authentication_secret
 * @property array<string>|null $app_authentication_recovery_codes
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'avatar', 'is_active'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    // HasRoles: نقش‌ها و دسترسی‌های پنل مدیریت (spatie/laravel-permission)
    // InteractsWithAppAuthentication*: ۲FA پنل؛ secret و کدهای بازیابی با cast رمزنگاری‌شده ذخیره و در خروجی JSON پنهان می‌شوند
    use HasFactory, HasRoles, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * همان پیش‌فرض ستون دیتابیس؛ بدون این، شیء تازه‌ساخته‌شده is_active=null دارد
     * و تا خواندن دوباره از دیتابیس، غیرفعال حساب می‌شود.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_active' => 'boolean', // کاربر غیرفعال اجازه ورود ندارد
        ];
    }

    /**
     * فقط کارکنان فعال وارد پنل می‌شوند.
     * Filament این متد را هم هنگام ورود و هم در هر درخواست پنل صدا می‌زند،
     * پس غیرفعال کردن یا گرفتن نقش، از درخواست بعدی اثر دارد.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        /** @var list<string> $staffRoles */
        $staffRoles = config('admin.staff_roles', []);

        return $this->is_active && $this->hasAnyRole($staffRoles);
    }
}
