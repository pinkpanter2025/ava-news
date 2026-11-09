<?php

/*
| تنظیمات امنیتی لایه‌ی HTTP (فاز ۷). مقدارها از env، کد فقط از config() می‌خواند.
*/

return [

    // آدرس proxy/بالانسر جلوی سایت (Nginx جدا، Cloudflare، ...) با کاما؛ «*» یعنی همه (فقط وقتی سرور مستقیم در دسترس نیست).
    // خالی = به هیچ proxy اعتماد نمی‌شود و IP واقعی همان REMOTE_ADDR است (امن‌ترین پیش‌فرض)
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // HSTS فقط روی production و فقط برای درخواست https فرستاده می‌شود
    'hsts' => (bool) env('SECURITY_HSTS', env('APP_ENV') === 'production'),
    'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),

    // سیاست محتوای سایت عمومی و پنل (Content-Security-Policy)؛ فقط برای عیب‌یابی خاموش شود
    'csp' => (bool) env('SECURITY_CSP', true),

];
