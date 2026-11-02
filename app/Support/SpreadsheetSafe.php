<?php

namespace App\Support;

/**
 * جلوگیری از CSV/Formula injection در خروجی‌های CSV و اکسل.
 *
 * چرا لازم است: سلولی که با = + - @ (یا تب/CR) شروع شود، در Excel و Sheets به‌عنوان فرمول اجرا می‌شود
 * و می‌تواند داده را بیرون بفرستد یا برنامه اجرا کند. پیشوند ' آن را به متن ساده تبدیل می‌کند.
 */
final class SpreadsheetSafe
{
    /** نویسه‌هایی که شروع فرمول حساب می‌شوند */
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    /** مقدار سلول را امن می‌کند؛ غیررشته‌ها (عدد، null) دست‌نخورده می‌مانند */
    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        return in_array($value[0], self::FORMULA_PREFIXES, true) ? "'".$value : $value;
    }

    /**
     * یک ردیف کامل را امن می‌کند.
     *
     * @param  list<mixed>  $row
     * @return list<mixed>
     */
    public static function row(array $row): array
    {
        return array_map(self::cell(...), $row);
    }
}
