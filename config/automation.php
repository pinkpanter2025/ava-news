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

    'ai' => [
        // سرویس هوش مصنوعی مستقل (ai-service/)؛ آدرس و کلید مشترک فقط از env. کلید ارائه‌دهنده‌ها فقط روی خود سرویس است.
        'url' => env('AI_SERVICE_URL', ''),
        'secret' => env('AI_SERVICE_SECRET', ''),
        'timeout' => (int) env('AI_SERVICE_TIMEOUT', 10),
        // حداکثر انتظار (ثانیه) برای نتیجه‌ی «آزمایش روی خبر نمونه» و «پیشنهاد سئو»
        'sample_wait_seconds' => (int) env('AI_SAMPLE_WAIT_SECONDS', 25),
        // تعداد خبر خامی که در هر دقیقه به سرویس فرستاده می‌شود و سقف نتیجه‌ی گرفته‌شده در هر اجرا
        'batch_size' => (int) env('AI_PIPELINE_BATCH', 5),
        'collect_limit' => (int) env('AI_PIPELINE_COLLECT_LIMIT', 20),
        // مهلت یک کار (دقیقه) و سقف تلاش برای هر خبر خام
        'job_timeout_minutes' => (int) env('AI_JOB_TIMEOUT_MINUTES', 120),
        'max_attempts' => (int) env('AI_JOB_MAX_ATTEMPTS', 3),
        // ارائه‌دهنده‌ی پیش‌فرض تا مدیر در «تنظیمات هوش مصنوعی» انتخاب کند (توسعه: fake)
        'default_provider' => env('AI_SERVICE_PROVIDER', 'fake'),
        // قیمت پیش‌فرض هر مدل (دلار به ازای یک میلیون توکن ورودی/خروجی)؛ تقریبی است و باید از «تنظیمات هوش مصنوعی»
        // با قیمت واقعی ارائه‌دهنده به‌روز شود (تنظیم ai_prices بر این مقدار اولویت دارد)
        'prices' => [
            'fake-1' => ['in' => 0, 'out' => 0],
            'deepseek-chat' => ['in' => 0.27, 'out' => 1.10],
            'deepseek-reasoner' => ['in' => 0.55, 'out' => 2.19],
            'gemini-2.5-flash' => ['in' => 0.30, 'out' => 2.50],
            'gemini-2.5-pro' => ['in' => 1.25, 'out' => 10.00],
            'claude-haiku-5-5' => ['in' => 1.00, 'out' => 5.00],
            'claude-sonnet-5-5' => ['in' => 3.00, 'out' => 15.00],
            'claude-opus-5-5' => ['in' => 15.00, 'out' => 75.00],
        ],
        // مدل‌های قابل انتخاب در پنل برای هر ارائه‌دهنده (اولی پیش‌فرض است)
        'models' => [
            'fake' => ['fake-1'],
            'deepseek' => ['deepseek-chat', 'deepseek-reasoner'],
            'gemini' => ['gemini-2.5-flash', 'gemini-2.5-pro'],
            'claude' => ['claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-opus-5-5'],
        ],
    ],

    'rss' => [
        // سقف آیتم خوانده‌شده از هر فید در هر دریافت
        'max_items' => (int) env('RSS_MAX_ITEMS', 50),
        // تیتر شبیه با آیتم‌های این چند روز اخیر مقایسه می‌شود (آستانه‌ی شباهت: تنظیم پنل rss_title_similarity)
        'duplicate_window_days' => (int) env('RSS_DUPLICATE_WINDOW_DAYS', 3),
    ],
];
