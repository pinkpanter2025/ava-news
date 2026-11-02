<?php

namespace App\Console\Commands;

use App\Console\Concerns\ValidatesUsername;
use App\Models\User;
use Illuminate\Console\Command;

use function Laravel\Prompts\text;

/**
 * تنظیم یا تغییر نام کاربری یک کاربر موجود (مثلاً مدیرانی که پیش از اضافه شدن نام کاربری ساخته شده‌اند).
 * ذخیره از طریق مدل انجام می‌شود تا یکسان‌سازی به حروف کوچک و لاگ‌های مدل دور زده نشوند.
 */
class SetUsernameCommand extends Command
{
    use ValidatesUsername;

    protected $signature = 'ava:set-username
        {email? : The email of the existing user}
        {--username= : The new username (asked in the terminal if omitted)}';

    protected $description = 'Set or change the username of an existing user';

    public function handle(): int
    {
        $email = $this->argument('email');

        if (! is_string($email) || $email === '') {
            $email = text(label: 'User email', required: true);
        }

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No user found with email {$email}.");

            return self::FAILURE;
        }

        $username = $this->resolveUsername($user);

        if ($username === null) {
            return self::FAILURE;
        }

        $user->username = $username;
        $user->save();

        $this->info("Username of {$user->email} is now {$user->username}.");

        return self::SUCCESS;
    }

    /**
     * آپشن اگر داده شده باشد بدون سؤال بررسی می‌شود (برای اسکریپت‌ها)؛ در غیر این صورت تا ورود مقدار معتبر سؤال می‌شود.
     * خود کاربر از بررسی یکتایی مستثناست تا ثبت دوباره همان نام کاربری خطا ندهد.
     */
    private function resolveUsername(User $user): ?string
    {
        $option = $this->option('username');

        if (is_string($option)) {
            $error = $this->usernameError($option, $user->id);

            if ($error !== null) {
                $this->error($error);

                return null;
            }

            return $option;
        }

        return text(
            label: 'New username',
            default: (string) $user->username,
            required: true,
            validate: fn (string $value) => $this->usernameError($value, $user->id),
        );
    }
}
