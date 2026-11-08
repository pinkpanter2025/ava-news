# یادداشت‌های استقرار

## قفل اجرای کد در پوشه آپلودها

مسیر واقعی آپلودها `storage/app/public` است و `public/storage` فقط لینک نمادین به آن است
(با `php artisan storage:link` ساخته می‌شود؛ این دستور داده‌ای پاک نمی‌کند).

### Apache

فایل `storage/app/public/.htaccess` در گیت است و اجرای php/phtml/phar و مانند آن را خاموش می‌کند.
شرط: برای پوشه سایت، `AllowOverride` باید `Options` و `FileInfo` را اجازه بدهد (مثل `AllowOverride All` که لاراول معمولاً دارد).

### Nginx (.htaccess را نمی‌خواند، پس این بلوک‌ها لازم است)

بلوک‌های `/storage/` باید **قبل از** بلوک `location ~ \.php$` سایت باشند:

```nginx
server {
    root /var/www/ava-news/public;
    index index.php;

    # ۱) هر فایل اجرایی زیر /storage/ مستقیماً رد می‌شود
    location ~* ^/storage/.*\.(php\d?|phtml|phar|pht|phps)$ {
        deny all;
    }

    # ۲) فقط فایل ثابت سرو می‌شود؛ بدون fastcgi و بدون عبور به index.php
    location ^~ /storage/ {
        try_files $uri =404;
        add_header X-Content-Type-Options "nosniff" always;
        expires 30d;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # اجرای PHP فقط برای index.php
    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    # فایل‌های پنهان (مثل .env) بسته می‌ماند، به‌جز .well-known
    location ~ /\.(?!well-known) {
        deny all;
    }
}
```

## زمان‌بندی انتشار خبر

روی سرور باید فقط یک cron داشته باشید:

```
* * * * * cd /var/www/ava-news && php artisan schedule:run >> /dev/null 2>&1
```

دستور `ava:publish-scheduled` خودش در `routes/console.php` هر دقیقه ثبت شده است.

## زمان‌بند و صف (فاز ۵)

روی سرور اصلی این‌ها لازم است:

1. **cron** (فقط یک خط، هر دقیقه): `* * * * * cd /var/www/ava-news && php artisan schedule:run >> /dev/null 2>&1`
2. **worker صف** دائمی (supervisor یا systemd): `php artisan queue:work --tries=1 --timeout=120` (روی سرور اصلی `QUEUE_CONNECTION=redis`). بدون worker دریافت قیمت و RSS و شمارش بازدید کار نمی‌کند.
3. **سرویس هوش مصنوعی** روی سرور خارجی طبق docs/ai-service.md؛ در `.env` سایت `AI_SERVICE_URL` و `AI_SERVICE_SECRET`.

### فهرست کارهای زمان‌بندی‌شده (همه withoutOverlapping)

| کار                     | زمان                                         | کاری که می‌کند                                                                             | خاموش کردن                                    |
| ----------------------- | -------------------------------------------- | ----------------------------------------------------------------------------------------- | --------------------------------------------- |
| `ava:publish-scheduled` | هر دقیقه                                     | انتشار خبرهای زمان‌بندی‌شده‌ی رسیده                                                          | بدون کلید (خبر زمان‌بندی‌شده نباشد کاری نمی‌کند) |
| `ava:fetch-prices`      | هر دقیقه                                     | منبع‌های قیمت سررسیده را وارد صف می‌کند                                                     | ویژگی «دریافت خودکار قیمت»                    |
| `ava:ai-pipeline`       | هر دقیقه                                     | نتیجه‌ی کارهای هوش مصنوعی را می‌گیرد و خبر خام جدید را می‌فرستد                              | ویژگی «خط تولید هوش مصنوعی»                   |
| `ava:fetch-rss`         | هر ۵ دقیقه                                   | فیدهای RSS سررسیده را وارد صف می‌کند                                                       | ویژگی «دریافت خودکار RSS»                     |
| `ava:send-daily-digest` | هر ساعت (فقط در ساعت تنظیم‌شده، یک‌بار در روز) | خلاصه‌ی خبرهای منتشرشده‌ی همان روز برای مشترکین (با لینک لغو)؛ با EMAIL_ENABLED=false فقط لاگ | ویژگی «خلاصه‌ی روزانه‌ی خبرنامه»                 |
| `backup:run`            | روزانه ۰۳:۰۰                                 | پشتیبان دیتابیس و رسانه‌ها                                                                 | —                                             |
| `ava:prune-page-visits` | روزانه ۰۳:۳۰                                 | بازدیدهای خام قدیمی‌تر از «مدت نگهداری» (پیش‌فرض ۹۰ روز)                                    | —                                             |

نکته‌ها:

- **خروج خبر فوری** (پیش‌فرض بعد از ۶ ساعت) کار زمان‌بند نمی‌خواهد: `breaking_until` هنگام نمایش بررسی می‌شود و کش نوار فوری کوتاه (۶۰ ثانیه) است.
- `backup:clean` عمداً زمان‌بندی نشده (قانون حفظ داده: حذف خودکار پشتیبان ممنوع است).
- ساعت‌های روزانه‌ی پشتیبان و پاک‌سازی عمداً فرق دارند تا هم‌زمان اجرا نشوند.
- سقف هزینه‌ی روزانه‌ی هوش مصنوعی از «تنظیمات هوش مصنوعی»؛ با رسیدن به سقف فقط ارسال کار تازه تا فردا متوقف می‌شود.
- تست `tests/Feature/Console/ScheduleTest.php` اگر کاری زمان‌بندی شود و در این فهرست نیامده باشد خطا می‌دهد.

## منبع قیمت نوبیتکس

- بعد از استقرار: «ابزارها ← منابع قیمت ← منبع نوبیتکس» را باز کنید، ارزها را تیک بزنید و ذخیره کنید (برای تتر، بیت‌کوین و اتریوم پیش‌فرض آماده است).
- API عمومی و بدون توکن (`GET apiv2.nobitex.ir/market/stats`)، سقف رسمی ۲۰ درخواست در دقیقه؛ ما هر ارز را هر ۵ دقیقه یک بار می‌خوانیم. ویژگی «دریافت خودکار قیمت» (auto_prices) باید روشن باشد.
