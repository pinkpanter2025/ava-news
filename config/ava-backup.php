<?php

/*
| پشتیبان‌گیری و بازگردانی کامل سایت (دیتابیس + همه‌ی فایل‌های آپلودی) با فهرست (manifest) و بررسی سلامت.
| مقدارها از env خوانده می‌شوند ولی کد فقط config() می‌خواند (بعد از config:cache هم کار کند).
*/

return [

    // نام پوشه روی دیسک `backups` (خصوصی، بیرون از public)
    'directory' => 'ava-news',

    // پوشه‌هایی که در پشتیبان «کامل» می‌روند: کلید = پیشوند مسیر در فهرست، مقدار = مسیر روی دیسک.
    // پوشه‌ی خود پشتیبان‌ها، فایل‌های موقت و کش هرگز نیامده است.
    'sources' => [
        'public' => storage_path('app/public'),
        'private/imports' => storage_path('app/private/imports'),
    ],

    // ریشه‌ای که بازگردانی فایل‌ها در آن می‌نویسد: {ریشه}/public و {ریشه}/private/imports
    // پیش‌فرض storage/app؛ برای آزمایش روی پوشه‌ی جدا یا سرور جدید عوض می‌شود.
    'restore_root' => env('BACKUP_RESTORE_ROOT', storage_path('app')),

    // حداکثر حجم هر تکه (مگابایت). پشتیبان بزرگ‌تر به چند فایل zip کوچک‌تر تقسیم می‌شود.
    'chunk_mb' => (float) env('BACKUP_CHUNK_MB', 500),

    // مسیر داخلی nginx برای دانلود مستقیم بکاپ؛ خالی = استریم PHP-FPM.
    'xaccel_prefix' => env('BACKUP_XACCEL_PREFIX', ''),

    // سقف حجم هر فایل در فرم افزودن پشتیبان (مگابایت)؛ محدودیت واقعی PHP ممکن است کمتر باشد.
    'upload_max_mb' => (float) env('BACKUP_UPLOAD_MAX_MB', 512),

    // نگهداری: چند پشتیبان از هر نوع نگه داشته شود (جدیدترین‌ها). ava:backup-clean روزانه اجرا می‌شود.
    'keep_daily' => (int) env('BACKUP_KEEP_DAILY', 7),
    'keep_weekly' => (int) env('BACKUP_KEEP_WEEKLY', 4),
    'keep_safety' => (int) env('BACKUP_KEEP_SAFETY', 3),

    // کپی خارج از سرور (فاز ۹): بعد از هر پشتیبان موفق، فایل‌ها روی دیسک دیگر (مثلاً s3 یا ftp از config/filesystems.php) هم کپی می‌شود.
    'offsite' => [
        'enabled' => (bool) env('BACKUP_OFFSITE_ENABLED', false),
        'disk' => env('BACKUP_OFFSITE_DISK', 's3'),
        'path' => env('BACKUP_OFFSITE_PATH', 'ava-news'),
        // نگهداری کپی بیرونی (جدا از محلی): پیش‌فرض ۸ نسخه از هر نوع؛ در پنل به تعداد یا روز تغییر می‌کند
        'keep_count' => (int) env('BACKUP_OFFSITE_KEEP', 8),
        'keep_days' => (int) env('BACKUP_OFFSITE_KEEP_DAYS', 60),
    ],

    // پیش‌فرض زمان‌بندی (به‌وقت سرور): کامل هفتگی (جمعه)، فقط دیتابیس روزانه، پاک‌سازی روزانه.
    // مقدار واقعی کامل و دیتابیس را «پشتیبان‌گیری ← زمان‌بندی» در پنل تعیین می‌کند (BackupSchedule)؛ clean_at فقط از اینجاست.
    'schedule' => [
        'full_day' => 5,
        'full_at' => '02:30',
        'db_at' => '03:00',
        'clean_at' => '04:00',
    ],
];
