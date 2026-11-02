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
