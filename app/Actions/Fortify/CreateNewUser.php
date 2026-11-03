<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Filament\Pages\Auth\Login;
use App\Models\User;
use App\Services\Captcha\CaptchaService;
use App\Support\EmailSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Spatie\Permission\Models\Role;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /** نقش پیش‌فرض عضو سایت؛ هیچ دسترسی پنلی ندارد */
    private const MEMBER_ROLE = 'member';

    public function __construct(private readonly CaptchaService $captcha) {}

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input): User
    {
        $this->ensureCaptchaIsValid($input['captcha'] ?? null);

        // نام کاربری همیشه با حروف کوچک ذخیره می‌شود؛ یکتایی روی همان مقدار نرمال‌شده سنجیده می‌شود
        if (isset($input['username'])) {
            $input['username'] = User::normalizeUsername($input['username']);
        }

        Validator::make($input, [
            ...$this->profileRules(),
            'username' => User::usernameRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input): User {
            $user = User::create([
                'name' => $input['name'],
                'username' => $input['username'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);

            // بدون سرویس ایمیل، تأیید ایمیل ممکن نیست؛ کاربر فوراً فعال می‌شود (is_active پیش‌فرض true است)
            if (! EmailSwitch::enabled()) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $user->assignRole(Role::findOrCreate(self::MEMBER_ROLE, 'web'));

            return $user;
        });
    }

    /**
     * کپچای داخلی؛ قبل از هر بررسی دیگر انجام می‌شود تا ربات‌ها با این فرم وجود ایمیل یا نام کاربری را نسنجند.
     * کد هر بار مصرف می‌شود (درست یا غلط)؛ فرم بعد از خطا تصویر تازه می‌گیرد.
     *
     * @throws ValidationException
     */
    private function ensureCaptchaIsValid(mixed $input): void
    {
        if (! $this->captcha->isEnabled()) {
            return;
        }

        if (! $this->captcha->verify(is_string($input) ? $input : null, CaptchaService::SCOPE_REGISTER)) {
            throw ValidationException::withMessages(['captcha' => Login::CAPTCHA_ERROR]);
        }
    }
}
