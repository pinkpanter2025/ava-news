# یادداشت‌های استقرار

## نسخه‌ی MySQL و PHP روی سرور اصلی

- **MySQL 8.4 LTS** (نه 9.x). Ubuntu 24.04 خودش MySQL 8.0 دارد؛ از مخزن رسمی MySQL نصب شود:

```
wget https://dev.mysql.com/get/mysql-apt-config_0.8.XX-1_all.deb      # آخرین نسخه از dev.mysql.com/downloads/repo/apt
echo "mysql-apt-config mysql-apt-config/enable-repo select mysql-8.4-lts" | sudo debconf-set-selections
sudo DEBIAN_FRONTEND=noninteractive dpkg -i mysql-apt-config_0.8.XX-1_all.deb
sudo apt update && sudo apt install -y mysql-server
mysql --version   # باید 8.4.x باشد
```

- GitHub Actions تست‌ها را روی MySQL 8.4 (مرجع production) و 9 (نسخه‌ی توسعه) اجرا می‌کند (matrix در `.github/workflows/tests.yml`).
- Ubuntu 24.04 فقط PHP 8.3 دارد؛ PHP 8.5 به مخزن `ppa:ondrej/php` نیاز دارد (`sudo add-apt-repository ppa:ondrej/php`). حداقل پروژه 8.3 است.
- ستون‌های مجازی، ایندکس FULLTEXT و `JSON_OVERLAPS` در 8.4 پشتیبانی می‌شوند؛ دیتابیس باید `utf8mb4` باشد.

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

## دانلود مستقیم بکاپ با nginx (رفع نهایی ۵۰۲ برای تکه‌های بسیار بزرگ)

اگر این بلوک را اضافه کنید، فایل‌های بکاپ مستقیماً از nginx سرو می‌شوند و PHP-FPM در مسیر دانلود نیست.
در `.env` سرور مقدار `BACKUP_XACCEL_PREFIX=/protected-backups` را تنظیم کنید:

```nginx
location ^~ /protected-backups/ {
    internal;
    alias /var/www/ava-news/storage/app/backups/;
}
```

`internal` دسترسی مستقیم وب به این مسیر را می‌بندد؛ فقط هدر `X-Accel-Redirect` لاراول می‌تواند nginx را وادار به سرو فایل کند.
پس از تغییر، `sudo nginx -t && sudo systemctl reload nginx` را اجرا و دانلود را آزمایش کنید.

## عیب‌یابی ۵۰۲ دانلود بکاپ

1. **PHP-FPM حین دانلود کشته می‌شود:** در `/etc/php/8.5/fpm/pool.d/*.conf` مقدار `request_terminate_timeout` را بررسی کنید. برای دانلودهای بزرگ، `BACKUP_XACCEL_PREFIX` را فعال کنید.
2. **nginx پاسخ را بافر می‌کند:** کد هدر `X-Accel-Buffering: no` را می‌فرستد؛ اگر پراکسی آن را حذف می‌کند، `fastcgi_buffering off;` را در بلوک PHP سایت اضافه کنید.
3. **پراکسی یا CDN اتصال را قطع می‌کند:** دانلود را بدون CDN یا با درخواست `Range` آزمایش کنید.
4. **لاگ‌ها را بررسی کنید:** `upstream prematurely closed` در `/var/log/nginx/error.log` معمولاً یعنی FPM وسط دانلود بسته شده؛ خطاهای لاراول در `storage/logs/laravel.log` هستند.
5. پس از تغییر `php.ini` یا تنظیمات pool، `sudo systemctl reload php8.5-fpm` را اجرا کنید.

## آپلود تکه‌های بزرگ بکاپ از پنل

فرم «افزودن پشتیبان از فایل» هر تکه را تا سقف ۵۱۲ مگابایت می‌پذیرد. Livewire مسیر آپلود را با پیشوند هش‌دار می‌سازد؛ برای جلوگیری از بالا بردن سقف همه‌ی درخواست‌های سایت، Nginx فقط endpoint آپلود را سقف‌گذاری می‌کند. این بلوک را داخل `server` قرار دهید:

```nginx
location ~ "^/livewire-[a-f0-9]{8}/upload-file$" {
    client_max_body_size 520m;
    client_body_timeout 600s;
    try_files $uri $uri/ /index.php?$query_string;
}
```

در `/etc/php/8.5/fpm/conf.d/99-ava-news-large-uploads.ini`:

```ini
upload_max_filesize = 512M
post_max_size = 520M
max_input_time = 600
max_execution_time = 600
max_file_uploads = 50
```

سپس `nginx -t` را بررسی و Nginx و PHP-FPM را reload کنید. سقف Livewire در `config/livewire.php` نیز ۵۱۲ مگابایت است و URL موقت آپلود ۶۰ دقیقه اعتبار دارد. فضای آزاد `/tmp` و مسیر موقت بدنه‌ی Nginx را پیش از آپلود بررسی کنید؛ برای فایل‌های بزرگ‌تر از سقف، از «افزودن پشتیبان از مسیر سرور» استفاده کنید.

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

| کار                      | زمان                                                                                      | کاری که می‌کند                                                                             | خاموش کردن                                    |
| ------------------------ | ----------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------- | --------------------------------------------- |
| `ava:publish-scheduled`  | هر دقیقه                                                                                  | انتشار خبرهای زمان‌بندی‌شده‌ی رسیده                                                          | بدون کلید (خبر زمان‌بندی‌شده نباشد کاری نمی‌کند) |
| `ava:fetch-prices`       | هر دقیقه                                                                                  | منبع‌های قیمت سررسیده را وارد صف می‌کند                                                     | ویژگی «دریافت خودکار قیمت»                    |
| `ava:ai-pipeline`        | هر دقیقه                                                                                  | نتیجه‌ی کارهای هوش مصنوعی را می‌گیرد و خبر خام جدید را می‌فرستد                              | ویژگی «خط تولید هوش مصنوعی»                   |
| `ava:fetch-rss`          | هر ۵ دقیقه                                                                                | فیدهای RSS سررسیده را وارد صف می‌کند                                                       | ویژگی «دریافت خودکار RSS»                     |
| `ava:send-daily-digest`  | هر ساعت (فقط در ساعت تنظیم‌شده، یک‌بار در روز)                                              | خلاصه‌ی خبرهای منتشرشده‌ی همان روز برای مشترکین (با لینک لغو)؛ با EMAIL_ENABLED=false فقط لاگ | ویژگی «خلاصه‌ی روزانه‌ی خبرنامه»                 |
| `ava:backup --type=full` | هر دقیقه پرسیده می‌شود؛ ساعت و تکرار از «پنل ← پشتیبان‌گیری ← زمان‌بندی» (پیش‌فرض جمعه ۰۲:۳۰) | پشتیبان کامل: دیتابیس + همه‌ی فایل‌های آپلودی، با فهرست و بررسی سلامت                        | —                                             |
| `ava:backup --type=db`   | مثل بالا (پیش‌فرض هر شب ۰۳:۰۰)                                                              | پشتیبان سبک فقط دیتابیس                                                                   | —                                             |
| `ava:backup-clean`       | روزانه ۰۴:۰۰                                                                              | نگهداری: ۷ دیتابیس و ۴ کامل (قابل تنظیم با env)؛ فقط فایل‌های بکاپ                         | —                                             |
| `ava:prune-page-visits`  | روزانه ۰۳:۳۰                                                                              | بازدیدهای خام قدیمی‌تر از «مدت نگهداری» (پیش‌فرض ۹۰ روز)                                    | —                                             |
| `ava:prune-drafts`       | روزانه ۰۳:۴۵                                                                              | پیش‌نویس‌های خودکار رهاشده‌ی قدیمی‌تر از ۳۰ روز                                               | —                                             |

نکته‌ها:

- **خروج خبر فوری** (پیش‌فرض بعد از ۶ ساعت) کار زمان‌بند نمی‌خواهد: `breaking_until` هنگام نمایش بررسی می‌شود و کش نوار فوری کوتاه (۶۰ ثانیه) است.
- نگهداری (`ava:backup-clean`) فقط فایل‌های خود بکاپ‌ها را با سقف قابل تنظیم پاک می‌کند (از هر نوع دست‌کم یکی می‌ماند)، هرگز فایل‌های آپلودی را. راهنمای کامل بکاپ و بازگردانی روی سرور جدید: `docs/backup-restore.md`.
- ساعت‌های روزانه‌ی پشتیبان و پاک‌سازی عمداً فرق دارند تا هم‌زمان اجرا نشوند.
- سقف هزینه‌ی روزانه‌ی هوش مصنوعی از «تنظیمات هوش مصنوعی»؛ با رسیدن به سقف فقط ارسال کار تازه تا فردا متوقف می‌شود.
- تست `tests/Feature/Console/ScheduleTest.php` اگر کاری زمان‌بندی شود و در این فهرست نیامده باشد خطا می‌دهد.

## منبع قیمت نوبیتکس

- بعد از استقرار: «ابزارها ← منابع قیمت ← منبع نوبیتکس» را باز کنید، ارزها را تیک بزنید و ذخیره کنید (برای تتر، بیت‌کوین و اتریوم پیش‌فرض آماده است).
- API عمومی و بدون توکن (`GET apiv2.nobitex.ir/market/stats`)، سقف رسمی ۲۰ درخواست در دقیقه؛ ما هر ارز را هر ۵ دقیقه یک بار می‌خوانیم. ویژگی «دریافت خودکار قیمت» (auto_prices) باید روشن باشد.

## سئو و سرعت (فاز ۶)

### Redis روی سرور اصلی (در توسعه همان `database` می‌ماند)

در `.env` سرور اصلی:

```
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
# اگر Redis رمز دارد (حتماً رمز بگذارید یا فقط روی 127.0.0.1 گوش بدهد):
REDIS_PASSWORD=
# جدا کردن پایگاه‌ها تا پاک کردن کش صف و نشست را خراب نکند
REDIS_DB=0
REDIS_CACHE_DB=1
```

- افزونه‌ی `php-redis` باید نصب باشد (`php -m | grep redis`).
- در `redis.conf`: `maxmemory 512mb` و `maxmemory-policy allkeys-lru` (کش کامل صفحه و نقشه‌ها با TTL خودشان تمام می‌شوند).
- بعد از تغییر `.env`: `php artisan config:cache` و راه‌اندازی دوباره‌ی worker صف.
- نشست‌های فعلی (database) با تغییر درایور بی‌اعتبار می‌شوند؛ مدیران یک بار دوباره وارد می‌شوند.

### کش کامل صفحه برای مهمان‌ها

- از «مدیریت ویژگی‌ها ← سئو و سرعت ← کش کامل صفحه برای مهمان‌ها» روشن/خاموش می‌شود.
- فقط GET مهمان؛ عضو و کارمند هرگز کش نمی‌خوانند. هر انتشار یا ویرایش خبر/دسته/منو/تبلیغ/قیمت و هر تغییر تنظیمات و ویژگی، همه‌ی صفحه‌ها را خودکار بی‌اعتبار می‌کند (TTL پیش‌فرض ۱۰ دقیقه).
- هدر پاسخ `X-Page-Cache` مقدار `HIT`، `MISS` یا `BYPASS` دارد؛ برای عیب‌یابی `curl -I https://سایت/`.
- صفحه‌ی خبری که نظرسنجی دارد کش نمی‌شود (وضعیت رأی هر بازدیدکننده فرق دارد).

### نقشه سایت، robots و RSS

- آدرس‌ها: `/sitemap.xml` (فهرست)، `/sitemap-news-{n}.xml`، `/sitemap-categories.xml`، `/sitemap-tags.xml`، `/sitemap-pages.xml`، `/sitemap-google-news.xml` (۴۸ ساعت اخیر)، `/robots.txt`، `/rss.xml`، `/rss/category/{نامک}.xml` و نسخه‌ی انگلیسی زیر `/en`.
- فایل ثابت `public/robots.txt` حذف شده؛ nginx نباید برایش `location` جدا داشته باشد وگرنه نسخه‌ی پویا نمی‌رسد.
- آدرس پنل عمداً در robots.txt نیست (آدرس محرمانه لو می‌رود)؛ پنل با هدر `X-Robots-Tag: noindex` محافظت می‌شود.
- نقشه‌ی سایت را در Google Search Console و Bing Webmaster ثبت کنید (`/sitemap.xml`)، و نقشه‌ی Google News را در Publisher Center.

### جستجوی سریع (FULLTEXT)

- migration `add_fulltext_search_to_news_table` دو ستون ذخیره‌شده (`search_title`, `search_lead`) و ایندکس FULLTEXT می‌سازد. **جدول `news` را یک بار بازسازی می‌کند**؛ روی سرور پرداده در ساعت کم‌ترافیک اجرا شود.
- واژه‌ی کوتاه‌تر از ۳ نویسه در FULLTEXT نیست (`innodb_ft_min_token_size`)؛ برای آن حالت جستجو به LIKE روی همان دو ستون برمی‌گردد. اگر می‌خواهید واژه‌های ۲ نویسه‌ای هم در ایندکس باشند: در `my.cnf` مقدار `innodb_ft_min_token_size=2` بگذارید، MySQL را راه‌اندازی مجدد کنید و `OPTIMIZE TABLE news;` بزنید.
- روی Meilisearch (`SCOUT_DRIVER=meilisearch`) این مسیر استفاده نمی‌شود.

### تبدیل تصاویر قدیمی (نسخه‌های جدید و واترمارک)

```
php artisan ava:regenerate-images --only-missing        # در صف (worker لازم است)
php artisan ava:regenerate-images --sync --limit=50     # همین‌جا، برای آزمایش
```

فایل‌های قدیمی پاک یا بازنویسی نمی‌شوند؛ نسخه‌های جدید کنارشان با نام `-{عرض}.webp` ساخته می‌شود. اگر واترمارک را روشن/تغییر دادید، دستور را بدون `--only-missing` اجرا کنید.

### Nginx: فشرده‌سازی و هدرهای کش فایل‌های ثابت

داخل `server { ... }` (کنار بلوک‌های بخش اول):

```nginx
# فشرده‌سازی متن (gzip همیشه در دسترس است؛ اگر ماژول brotli نصب است آن را هم روشن کنید)
gzip on;
gzip_comp_level 5;
gzip_min_length 1024;
gzip_vary on;
gzip_types text/plain text/css text/xml application/xml application/json application/javascript text/javascript image/svg+xml application/rss+xml font/woff2;
# brotli on; brotli_comp_level 5; brotli_types text/plain text/css text/xml application/xml application/json application/javascript text/javascript image/svg+xml application/rss+xml;

# فایل‌های ساخته‌شده‌ی Vite نام هش‌دار دارند؛ یک سال و تغییرناپذیر
location ^~ /build/assets/ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=31536000, immutable" always;
    access_log off;
}

# فونت وزیرمتن (فایل ثابت خودمان)
location ^~ /fonts/ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=31536000, immutable" always;
    add_header Access-Control-Allow-Origin "*" always;
    access_log off;
}

# favicon و آیکون‌ها
location ~* ^/(favicon\.ico|favicon\.svg|apple-touch-icon\.png)$ {
    try_files $uri =404;
    add_header Cache-Control "public, max-age=604800" always;
}
```

- بلوک `/storage/` همان بخش اول است (۳۰ روز)؛ تصاویر نام تصادفی دارند و تغییر نمی‌کنند، پس می‌توان `immutable` هم گذاشت.
- `robots.txt` و `sitemap*.xml` و `rss*.xml` را به PHP بدهید (بلوک `location /` همین کار را می‌کند).

## امنیت (فاز ۷)

### .env سرور اصلی

```
APP_ENV=production
APP_DEBUG=false
LOG_LEVEL=warning
# اگر Nginx/بالانسر جدا جلوی PHP است، IP آن (با کاما). خالی = به هیچ proxy اعتماد نمی‌شود
TRUSTED_PROXIES=
# کوکی نشست در production خودکار Secure است؛ فقط اگر سایت هنوز https ندارد صریحاً false بگذارید (توصیه نمی‌شود)
# SESSION_SECURE_COOKIE=true
# HSTS در production و https خودکار روشن است. قبل از روشن ماندن مطمئن شوید همه‌ی زیردامنه‌ها https دارند
# SECURITY_HSTS=true
```

- هدرهای امنیتی (CSP، HSTS، nosniff، Referrer-Policy، Permissions-Policy، X-Frame-Options) را خود برنامه می‌فرستد؛ در Nginx دوباره اضافه نکنید (تکرار CSP یعنی سخت‌ترین ترکیب و خراب شدن صفحه).
- تبلیغ کدی از آدرس `/ad-frame/{کلید}` با CSP و sandbox خودش بارگذاری می‌شود؛ برای این مسیر هم هدر جدا نگذارید.

### ai-service

در `ai-service/.env` سرور خارجی:

```
# فقط IP سرور سایت اصلی
ALLOWED_IPS=
# اگر پشت Nginx است: IP آن و هدر IP واقعی
TRUSTED_PROXIES=
CLIENT_IP_HEADER=X-Forwarded-For
```

## چک‌لیست استقرار روی سرور اصلی (کارهای مدیر پروژه، از گزارش فاز ۷)

- [ ] `.env` سایت: `APP_ENV=production` و `APP_DEBUG=false` و `LOG_LEVEL=warning`.
- [ ] `.env` سایت: `TRUSTED_PROXIES` برابر IP همان Nginx یا بالانسری که جلوی PHP است (خالی اگر چنین چیزی نیست).
- [ ] کوکی نشست امن: سایت با https باز شود؛ `SESSION_SECURE_COOKIE` را خالی بگذارید (در production خودکار روشن است).
- [ ] HSTS: پیش از روشن ماندن، همه‌ی زیردامنه‌ها https داشته باشند (`SECURITY_HSTS`؛ پیش‌فرض در production روشن).
- [ ] `ai-service/.env`: `ALLOWED_IPS` برابر IP سرور سایت؛ اگر پشت Nginx است `TRUSTED_PROXIES` و `CLIENT_IP_HEADER`.
- [ ] زمان‌بند لاراول (`schedule:run` هر دقیقه با cron) و worker صف روشن باشد؛ کارها در جدول «فهرست کارهای زمان‌بندی‌شده» بالا (از جمله `ava:prune-drafts` ساعت ۰۳:۴۵).
- [ ] سرور SSR (`php artisan inertia:start-ssr` با supervisor) روشن بماند؛ اگر بیفتد سایت کار می‌کند ولی صفحه سمت مرورگر ساخته می‌شود.
- [ ] تست بار k6 با همان سناریوی `docs/load-test-phase7.md` روی آدرس واقعی سایت تکرار شود.
- [ ] به کارکنانی که رمز ضعیف دارند خبر بدهید: در ورود بعدی باید رمز را عوض کنند (حداقل ۱۲ نویسه، حرف و عدد).
