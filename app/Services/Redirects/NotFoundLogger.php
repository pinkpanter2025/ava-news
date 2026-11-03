<?php

namespace App\Services\Redirects;

use App\Models\NotFoundLog;
use App\Support\RedirectPath;
use Illuminate\Support\Facades\DB;

/**
 * ثبت آدرس‌های ۴۰۴ با شمارنده (هر آدرس یک ردیف).
 *
 * محافظ‌ها (چون هر ربات اسکن‌کننده می‌تواند میلیون‌ها آدرس تصادفی بفرستد):
 * - سقف تعداد ردیف: بعد از MAX_ROWS آدرس تازه ثبت نمی‌شود، فقط شمارنده‌ی آدرس‌های موجود بالا می‌رود.
 * - فقط مسیر (بدون query) و فقط UTF-8 معتبر و کوتاه‌تر از سقف ذخیره می‌شود.
 * - پیشوندهای سیستمی و مسیر محرمانه‌ی پنل هرگز ثبت نمی‌شوند (آدرس پنل در لاگ نیاید).
 */
class NotFoundLogger
{
    /** سقف تعداد آدرس‌های یکتای ثبت‌شده */
    public const MAX_ROWS = 5000;

    public function record(string $rawPath): void
    {
        $path = RedirectPath::normalize($rawPath);

        if ($path === '/' || ! RedirectPath::isStorable($path) || RedirectPath::isReserved($path)) {
            return;
        }

        $updated = NotFoundLog::query()->where('path', $path)->update([
            'hits' => DB::raw('hits + 1'),
            'last_seen_at' => now(),
            'updated_at' => now(),
        ]);

        if ($updated > 0 || NotFoundLog::query()->count() >= self::MAX_ROWS) {
            return;
        }

        // insertOrIgnore: دو درخواست هم‌زمان برای یک آدرس تازه خطای یکتایی نمی‌دهند
        NotFoundLog::query()->insertOrIgnore([
            'path' => $path,
            'hits' => 1,
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
