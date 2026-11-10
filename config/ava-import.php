<?php

/*
| ورود از بکاپ سایت قبلی (bartarnews.com، سایت خودمان): دانلود عکس خبرهای واردشده.
| این تنها استثنای قاعده‌ی «هرگز دانلود از اینترنت» است و فقط برای همین دامنه‌ی خودمان (docs/project-context.md، بخش ۹).
*/

return [

    'old_site' => [
        // فقط این میزبان‌ها مجازند (در هر ریدایرکت هم بررسی می‌شود)
        'hosts' => ['bartarnews.com', 'www.bartarnews.com'],
        'origin' => 'https://bartarnews.com',
        // آدرس واقعی خبر در سایت قبلی (SPA): شناسه‌ی خبر در بکاپ همان شناسه‌ی آدرس است
        'article_url' => '/?article={id}',
        // فاصله‌ی حداقل بین دو درخواست (میلی‌ثانیه): حداکثر ۱ درخواست در ثانیه
        'interval_ms' => (int) env('OLD_SITE_INTERVAL_MS', 1000),
        'max_bytes' => 10 * 1024 * 1024,
        'user_agent' => 'AvaNewsBot/1.0 (Ava News; fetching images of its own previous site bartarnews.com)',
        // توقف خودکار: بعد از این تعداد خطای پشت‌سرهم (۴۲۹ و ۵xx و قطع اتصال) تا چند دقیقه هیچ درخواستی نمی‌رود
        'halt_after_failures' => 10,
        'halt_minutes' => 15,
    ],
];
