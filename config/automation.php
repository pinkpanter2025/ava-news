<?php

/**
 * تنظیمات اتوماسیون فاز ۵ (قیمت، RSS، هوش مصنوعی، خبرنامه).
 * چرا اینجا: مقدارها فقط از env خوانده می‌شوند و در کد ثابت نیستند؛ موردهای مربوط به هر منبع/فید در پنل ذخیره می‌شوند.
 */
return [
    'prices' => [
        // تعداد تلاش و فاصله‌ی بین تلاش‌ها برای هر دریافت (میلی‌ثانیه)
        'attempts' => (int) env('PRICE_FETCH_ATTEMPTS', 3),
        'retry_ms' => (int) env('PRICE_FETCH_RETRY_MS', 500),
        // فاصله‌ی پیش‌فرض دریافت برای منبع تازه (دقیقه)
        'default_interval_minutes' => (int) env('PRICE_DEFAULT_INTERVAL_MINUTES', 10),
        // سقف تغییر مجاز نسبت به قیمت قبلی (درصد)؛ بیشتر از آن ذخیره نمی‌شود
        'max_change_percent' => (float) env('PRICE_MAX_CHANGE_PERCENT', 15),
        // اگر آخرین قیمت دستی در این مدت (دقیقه) ثبت شده باشد، منبع خودکار رویش نمی‌نویسد
        'manual_priority_minutes' => (int) env('PRICE_MANUAL_PRIORITY_MINUTES', 360),
    ],
];
