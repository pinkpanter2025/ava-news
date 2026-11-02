<?php

namespace App\Support;

/**
 * مسیر محرمانه پنل مدیریت را از config می‌خواند و قابل حدس بودنش را بررسی می‌کند.
 *
 * چرا غیرفعال کردن پنل و نه پرتاب خطا در boot: خطا در boot همه دستورهای artisan را از کار می‌اندازد
 * (composer install، package:discover، migrate در CI و نصب تازه که هنوز ADMIN_PATH ندارند).
 * غیرفعال شدن پنل همان امنیت را می‌دهد (هیچ مسیری از پنل ثبت نمی‌شود = ۴۰۴) بدون خراب کردن بقیه سیستم.
 */
final class AdminPanelPath
{
    /** مسیر امن پنل، یا null اگر مقدار خالی یا قابل حدس است */
    public static function resolve(): ?string
    {
        $path = self::normalize(config('admin.path'));

        return self::isSafe($path) ? $path : null;
    }

    public static function isSafe(string $path): bool
    {
        /** @var list<string> $forbidden */
        $forbidden = config('admin.forbidden_paths', []);

        return ! in_array(strtolower($path), $forbidden, true);
    }

    /** اسلش‌ها و فاصله‌های اضافه حذف می‌شوند تا «/admin/» هم مثل «admin» رد شود */
    private static function normalize(mixed $path): string
    {
        return is_string($path) ? trim($path, " \t\n\r\0\x0B/") : '';
    }
}
