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

    protected $description = 'Create a super admin user (name, email and password are asked in the terminal)';

    public function handle(): int
    {
        // بدون نقش، کاربر بی‌دسترسی ساخته می‌شود؛ پس اول مطمئن می‌شویم seeder اجرا شده
        if (! Role::where('name', self::ROLE)->where('guard_name', 'web')->exists()) {
            $this->error('The super_admin role does not exist. Run php artisan db:seed first.');

            return self::FAILURE;
        }

        $name = text(
            label: 'Name',
            required: true,
            validate: fn (string $value) => mb_strlen($value) > 255 ? 'The name must not be longer than 255 characters.' : null,
        );

        $email = text(
            label: 'Email',
            required: true,
            validate: fn (string $value) => $this->validateEmail($value),
        );

        $plainPassword = password(
            label: 'Password (at least 12 characters)',
            required: true,
            validate: fn (string $value) => mb_strlen($value) < self::MIN_PASSWORD_LENGTH
                ? 'The password must be at least '.self::MIN_PASSWORD_LENGTH.' characters.'
                : null,
        );

        password(
            label: 'Confirm password',
            required: true,
            validate: fn (string $value) => $value !== $plainPassword ? 'The password confirmation does not match.' : null,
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

        $this->info("Super admin created with email {$email}.");

        return self::SUCCESS;
    }

    /** اعتبارسنجی فرمت و یکتایی ایمیل */
    private function validateEmail(string $value): ?string
    {
        $validator = Validator::make(
            ['email' => $value],
            ['email' => ['required', 'email', 'max:255', 'unique:users,email']],
            [
                'email.email' => 'The email is not valid.',
                'email.unique' => 'This email is already registered.',
                'email.max' => 'The email must not be longer than 255 characters.',
            ],
        );

        return $validator->fails() ? $validator->errors()->first('email') : null;
    }
}
