<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * شناسه‌ی گمنام بازدیدکننده از آی‌پی + مرورگر + نمک روزانه.
 *
 * چرا نمک روزانه: نمک از (تاریخ روز + کلید برنامه) ساخته می‌شود و جایی ذخیره نمی‌شود؛
 * پس هش هر روز عوض می‌شود و نمی‌توان بازدیدکننده را روزها دنبال کرد، و آی‌پی خام هرگز ذخیره نمی‌شود.
 */
final class VisitorHash
{
    public static function make(string $ip, string $userAgent, CarbonInterface $at): string
    {
        $salt = hash_hmac('sha256', $at->format('Y-m-d'), (string) config('app.key'));

        return hash_hmac('sha256', $ip.'|'.$userAgent, $salt);
    }
}
