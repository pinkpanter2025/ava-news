<?php

namespace App\Console\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Validator;

/**
 * اعتبارسنجی نام کاربری در دستورهای ترمینال با پیام انگلیسی.
 * قاعده اصلی در مدل User است؛ این trait فقط آن را اجرا و پیام خوانا برمی‌گرداند تا دو دستور کد تکراری نداشته باشند.
 */
trait ValidatesUsername
{
    /** خروجی null یعنی معتبر؛ در غیر این صورت متن خطا برای نمایش در ترمینال */
    protected function usernameError(string $value, ?int $ignoreUserId = null): ?string
    {
        $validator = Validator::make(
            ['username' => User::normalizeUsername($value)],
            ['username' => User::usernameRules($ignoreUserId)],
            [
                'username.required' => 'The username is required.',
                'username.regex' => 'The username must be 3 to 30 characters: English letters, digits, dot (.) or underscore (_).',
                'username.unique' => 'This username is already taken.',
            ],
        );

        return $validator->fails() ? $validator->errors()->first('username') : null;
    }
}
