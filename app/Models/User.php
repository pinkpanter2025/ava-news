<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string|null $username
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $avatar
 * @property bool $is_active
 * @property bool $is_system
 * @property bool $must_change_password رمز موقت: کاربر باید در اولین ورود رمز خودش را بگذارد
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $app_authentication_secret
 * @property array<string>|null $app_authentication_recovery_codes
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $session_epoch با تغییر رمز یا باطل کردن نشست‌ها زیاد می‌شود؛ نشست پنل با عدد کهنه‌تر خارج می‌شود
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property Carbon|null $previous_login_at ورود پیش از ورود فعلی (برای «آخرین ورود» در پروفایل)
 * @property string|null $previous_login_ip
 */
#[Fillable(['name', 'username', 'email', 'password', 'avatar', 'is_active'])]
// IP ورودها و شماره‌ی نشست داخلی‌اند و هرگز در JSON (از جمله props سایت عمومی) نمی‌آیند
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'session_epoch', 'last_login_ip', 'previous_login_ip', 'last_login_at', 'previous_login_at'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasAvatar, MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    // HasRoles: نقش‌ها و دسترسی‌های پنل مدیریت (spatie/laravel-permission)
    // InteractsWithAppAuthentication*: ۲FA پنل؛ secret و کدهای بازیابی با cast رمزنگاری‌شده ذخیره و در خروجی JSON پنهان می‌شوند
    use HasFactory, HasRoles, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * قالب مجاز نام کاربری: فقط حروف لاتین، رقم، نقطه و زیرخط.
     * بدون @ تا فرم ورود بتواند ایمیل و نام کاربری را با وجود @ از هم تشخیص دهد.
     */
    public const USERNAME_PATTERN = '/^[A-Za-z0-9._]{3,30}$/';

    /**
     * قاعده مشترک اعتبارسنجی نام کاربری؛ هر جا نام کاربری گرفته می‌شود (دستورها، فرم‌های آینده) همین استفاده شود.
     * مقدار ورودی باید قبلاً با normalizeUsername یکسان‌سازی شده باشد تا یکتایی روی همان چیزی بررسی شود که ذخیره می‌شود.
     *
     * @return array<int, string|Unique>
     */
    public static function usernameRules(?int $ignoreUserId = null): array
    {
        return [
            'required',
            'string',
            'regex:'.self::USERNAME_PATTERN,
            Rule::unique(self::class, 'username')->ignore($ignoreUserId),
        ];
    }

    /**
     * نام کاربری همیشه با حروف کوچک ذخیره و جست‌وجو می‌شود تا admin و Admin دو حساب جدا نشوند
     * و ورود به بزرگی و کوچکی حروف حساس نباشد (مستقل از collation دیتابیس).
     */
    public static function normalizeUsername(string $username): string
    {
        return strtolower(trim($username));
    }

    /**
     * یکسان‌سازی هنگام ذخیره، تا حتی اگر جایی normalizeUsername فراموش شد، داده ناهمگون ذخیره نشود.
     *
     * @return Attribute<never, string|null>
     */
    protected function username(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value === null ? null : self::normalizeUsername($value),
        );
    }

    /**
     * نقش‌ها و دسترسی‌ها همیشه روی گارد web ساخته می‌شوند، ولی پنل با گارد admin کار می‌کند.
     * بدون این مقدار، spatie گارد جاری را می‌خواند و can() و hasRole() در پنل نتیجه اشتباه می‌دادند.
     *
     * @var string
     */
    protected $guard_name = 'web';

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
            'is_system' => 'boolean',
            'must_change_password' => 'boolean',
            'session_epoch' => 'integer',
            'last_login_at' => 'datetime',
            'previous_login_at' => 'datetime',
        ];
    }

    /** آواتار کاربر در منوی پنل؛ مسیر روی دیسک public ذخیره می‌شود */
    public function getFilamentAvatarUrl(): ?string
    {
        return $this->avatar === null || $this->avatar === '' ? null : Storage::disk('public')->url($this->avatar);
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

        // کاربر سیستمی (نویسنده‌ی خبر خودکار) هرگز وارد پنل نمی‌شود
        return $this->is_active && ! $this->is_system && $this->hasAnyRole($staffRoles);
    }
}
