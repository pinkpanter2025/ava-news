<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/** ساخت مدیر کل از ترمینال (رمز هرگز در تاریخچه یا کد ذخیره نمی‌شود) */
class CreateAdminCommand extends Command
{
    private const ROLE = 'super_admin';

    private const MIN_PASSWORD_LENGTH = 12;

    protected $signature = 'ava:create-admin';

    protected $description = 'ساخت کاربر مدیر کل (نام، ایمیل و رمز از ترمینال پرسیده می‌شود)';

    public function handle(): int
    {
        // بدون نقش، کاربر بی‌دسترسی ساخته می‌شود؛ پس اول مطمئن می‌شویم seeder اجرا شده
        if (! Role::where('name', self::ROLE)->where('guard_name', 'web')->exists()) {
            $this->error('نقش super_admin وجود ندارد. ابتدا دستور php artisan db:seed را اجرا کنید.');

            return self::FAILURE;
        }

        $name = text(
            label: 'نام',
            required: true,
            validate: fn (string $value) => mb_strlen($value) > 255 ? 'نام نباید بیشتر از ۲۵۵ کاراکتر باشد.' : null,
        );

        $email = text(
            label: 'ایمیل',
            required: true,
            validate: fn (string $value) => $this->validateEmail($value),
        );

        $plainPassword = password(
            label: 'رمز عبور (حداقل ۱۲ کاراکتر)',
            required: true,
            validate: fn (string $value) => mb_strlen($value) < self::MIN_PASSWORD_LENGTH
                ? 'رمز عبور باید حداقل '.self::MIN_PASSWORD_LENGTH.' کاراکتر باشد.'
                : null,
        );

        password(
            label: 'تأیید رمز عبور',
            required: true,
            validate: fn (string $value) => $value !== $plainPassword ? 'تأیید رمز با رمز عبور یکسان نیست.' : null,
        );

        // cast مدل رمز را hash می‌کند؛ ایمیل تأییدشده فرض می‌شود چون مدیر از سرور ساخته می‌شود
        $user = new User([
            'name' => $name,
            'email' => $email,
            'password' => $plainPassword,
            'is_active' => true,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->assignRole(self::ROLE);

        $this->info("مدیر کل با ایمیل {$email} ساخته شد.");

        return self::SUCCESS;
    }

    /** اعتبارسنجی فرمت و یکتایی ایمیل */
    private function validateEmail(string $value): ?string
    {
        $validator = Validator::make(
            ['email' => $value],
            ['email' => ['required', 'email', 'max:255', 'unique:users,email']],
            [
                'email.email' => 'ایمیل معتبر نیست.',
                'email.unique' => 'این ایمیل قبلاً ثبت شده است.',
                'email.max' => 'ایمیل نباید بیشتر از ۲۵۵ کاراکتر باشد.',
            ],
        );

        return $validator->fails() ? $validator->errors()->first('email') : null;
    }
}
