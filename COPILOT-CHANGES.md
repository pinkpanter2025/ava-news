# COPILOT-CHANGES.md — دستورالعمل کامل تغییرات پروژه ava-news

> تاریخ بازبینی: ۲۰۲۶-۱۲-۱۴ — بازبینی کامل کد توسط عامل تحلیل (کل بک‌اند Laravel، پنل Filament، فرانت React/Inertia، سیستم بکاپ).
> این فایل، فهرست «نهایی و مورد تأیید مالک پروژه» تغییرات است. Copilot باید همه‌ی بخش‌ها را به‌ترتیب اجرا کند.
> هر بخش: مسیر فایل، توضیح مشکل، و کد دقیق برای ساخت/جایگزینی.

---

## نحوه‌ی استفاده (برای مالک پروژه)

1. این فایل را در **ریشه‌ی پروژه** کپی کنید (کنار `composer.json`) با همان نام `COPILOT-CHANGES.md`.
2. در VSCode، Copilot Chat را باز کنید و این پرامپت را بدهید:

```text
@copilot فایل COPILOT-CHANGES.md در ریشه‌ی پروژه را کامل بخوان. این سند، فهرست دقیق و تأییدشده‌ی تغییرات از مالک پروژه است.

خواسته‌ها به ترتیب اولویت:
۱) بخش ۱: رفع کامل خطای ۵۰۲ در دانلود تکه‌های بکاپ (کد کامل در سند است؛ همان را بساز).
۲) بخش ۲: ساخت بخش «بازگردانی» واضح در پنل با قابلیت افزودن هر نوع پشتیبان از بیرون (آپلود فایل، مسیر سرور).
۳) بخش‌های ۳ و ۴ و ۵: رفع باگ‌های پنل مدیریت، بک‌اند سایت و فرانت‌اند، دقیقاً با همان قطعه‌کدهای سند.
۴) بخش ۶: ساخت تست‌های جدید، اجرای کل تست‌ها، اجرای «composer ci:check».

قوانین اجرا:
- کدها را دقیقاً با محتوای بلوک‌های کد سند بساز/جایگزین کن؛ نام متدها و کلاس‌ها همین باشد.
- هر کد جدید کامنت فارسی «چرایی» داشته باشد و سبک کد فعلی پروژه را ادامه دهد (Pint / Prettier / ESLint).
- migration جدید ساخته نشود (هیچ‌کدام از این تغییرات به migration نیاز ندارد)؛ هیچ دستوری که داده را پاک می‌کند اجرا نشود.
- تغییر ویژگی‌ها/تنظیمات فقط از طریق مدل (save) یا سرویس‌های FeatureService و SettingService.
- بعد از اعمال همه‌ی بخش‌ها: کل تست‌ها سبز شود، «composer ci:check» سبز شود.
- سپس commit (پیام فارسی، اشاره به این سند) و push به main — مالک پروژه صریحاً اجازه‌ی commit و push را داده است.
- بعد از push، نتیجه‌ی GitHub Actions را با gh بررسی کن و قرمز را رفع کن.
- در پایان: بعد از سبز شدن CI، از مالک بخواه «git pull» را روی سیستمش اجرا کند (یا خودت با اجازه‌ی او انجام بده) تا تغییرات هم روی سیستم محلی اعمال شود.
- در پایان خلاصه‌ی کوتاه بده: فایل‌های تغییرکرده، وضعیت تست‌ها و CI، و کارهای دستی سرور (بخش ۱-۸ و ۱-۹).
```

3. بعد از سبز شدن CI در گیت‌هاب، روی سیستم خودتان: `git pull` تا تغییرات محلی هم اعمال شود.

---

## قانون کلی برای Copilot (همه‌ی بخش‌ها)

- فقط کاری که سند می‌گوید؛ قابلیت اضافه نساز.
- همه‌ی متن‌های کاربریِ تازه، فارسی است.
- هر تغییری که رفتار عمومی سایت را عوض می‌کند، باید تستش (فصل ۶) هم ساخته شود.
- فایل‌های زیر را قبل از ویرایش کامل بخوانید تا سبک پروژه حفظ شود: `CLAUDE.md`، فایل هدف، و تست‌های هم‌مسیر آن.

---

# بخش ۱ — رفع کامل خطای ۵۰۲ در دانلود تکه‌های بکاپ

## ۱-۱) چرا خطای ۵۰۲ داده می‌شود؟

دانلود فعلی از `BackupDownloadController` با `Storage::download()` انجام می‌شود. برای تکه‌های چند صد مگابایتی، این پاسخ از PHP-FPM عبور می‌کند و در این حالت‌ها nginx با «502 Bad Gateway» جواب می‌دهد:

- PHP-FPM وسط دانلود کشته می‌شود (`request_terminate_timeout` یا `max_execution_time`).
- پاسخ در بافر nginx یا یک پراکسی/CDN می‌نشیند و اتصال قطع می‌شود.
- خروجی فشرده (zlib) یا بافر خروجی PHP حجم پاسخ را جمع می‌کند.
- اگر دانلود قطع شود، مرورگر باید از صفر شروع کند (پشتیبانی از «ادامه‌ی دانلود» وجود ندارد).

راه‌حل در ۴ لایه (همه در این بخش):
1. استریم دستی تکه‌به‌تکه با `flush()` در هر تکه + برداشتن سقف زمانی PHP + هدرهای ضدبافر.
2. پشتیبانی از هدر `Range` (ادامه‌ی دانلود نیمه‌کاره، دانلود مقطعی).
3. اختیاری: `X-Accel-Redirect` برای اینکه nginx فایل را مستقیم بدهد و PHP اصلاً در مسیر دانلود نباشد (پایدارترین حالت برای فایل‌های بسیار بزرگ).
4. چک‌لیست تنظیمات سرور (۱-۸) و nginx (۱-۷).

## ۱-۲) فایل جدید: `app/Services/Backup/BackupDownloader.php`

فایل تازه بسازید با محتوای کامل زیر:

```php
<?php

namespace App\Services\Backup;

use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * دانلود جریانی پشتیبان — رفع خطای ۵۰۲ دانلود تکه‌های بزرگ.
 *
 * چرایی: پاسخ استاندارد دانلود از PHP-FPM عبور می‌کند و برای تکه‌های چند صد مگابایتی،
 * بافر nginx/پراکسی یا کشته‌شدن worker وسط راه، nginx را به «502 Bad Gateway» می‌رساند.
 * این سرویس دانلود را مقاوم می‌کند:
 * ۱) هر تکه‌ی خوانده‌شده بلافاصله flush می‌شود تا پاسخ همیشه «زنده» بماند و در بافر ننشیند؛
 * ۲) سقف زمانی PHP برداشته می‌شود تا دانلود طولانی کشته نشود؛
 * ۳) هدر X-Accel-Buffering: no یعنی nginx حین این پاسخ بافر نکند؛
 * ۴) هدر Range پشتیبانی می‌شود تا دانلود نیمه‌کاره ادامه پیدا کند و از صفر شروع نشود؛
 * ۵) اگر nginx مسیر داخلی بکاپ داشته باشد (config «xaccel_prefix»)، فایل مستقیم از nginx سرو
 *    می‌شود و PHP اصلاً در مسیر دانلود نیست — پایدارترین حالت برای فایل‌های بسیار بزرگ.
 */
class BackupDownloader
{
    /** حجم هر تکه‌ی خواندن از دیسک (۱ مگابایت؛ بیشتر فقط رمز می‌گیرد، سریع‌تر نمی‌شود) */
    private const CHUNK_BYTES = 1024 * 1024;

    /**
     * پاسخ دانلود یک تکه (یا تکه‌ی اول وقتی part خالی است).
     * فقط برای درخواست مستقیم GET مرورگر (نه Livewire)؛ مسیر nginx داخلی را هم در نظر می‌گیرد.
     */
    public function response(Request $request, string $name, string $part = ''): Response
    {
        [$file, $path, $size, $partial] = $this->prepare($request, $name, $part);
        $headers = $this->headers($file, $size, $partial);

        // اگر nginx بلوک داخلی بکاپ دارد و درخواست «ادامه‌ی دانلود» نیست،
        // فایل را nginx مستقیم از دیسک می‌دهد؛ فقط نشانی داخلی را در هدر می‌گذاریم.
        $xaccel = rtrim((string) config('ava-backup.xaccel_prefix', ''), '/');
        if ($xaccel !== '' && ! $partial) {
            return response('', 200, $headers + ['X-Accel-Redirect' => $xaccel.'/'.$path]);
        }

        return $this->stream($path, $size, $partial);
    }

    /**
     * پاسخ دانلود همیشه‌جریانی (برای متد Livewire هم کار می‌کند؛ Livewire پاسخ AJAX را
     * با Blob به دانلود تبدیل می‌کند، پس مسیر nginx داخلی آنجا معنا ندارد).
     */
    public function stream(string $path, int $size, bool $partial, ?string $file = null): StreamedResponse
    {
        [$from, $to] = $this->rangeBounds(request(), $size);
        $partial = $from !== 0 || $to !== $size - 1;
        $headers = $file !== null ? $this->headers($file, $size, $partial) : [];
        if ($partial) {
            $headers['Content-Range'] = 'bytes '.$from.'-'.$to.'/'.$size;
        }

        return response()->stream(function () use ($path, $from, $to): void {
            // دانلود بزرگ نباید به سقف زمانی معمول PHP بخورد و نیمه‌کاره قطع شود
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            // فشرده‌سازی خروجی برای zip بی‌فایده است و فقط بافر می‌سازد
            @ini_set('zlib.output_compression', '0');
            // همه‌ی لایه‌های بافر خروجی خالی و بسته شوند تا echo بلافاصله به nginx برسد
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }

            $stream = Storage::disk(BackupCatalog::DISK)->readStream($path);
            if (! is_resource($stream)) {
                return; // نادر؛ وجود فایل پیش‌تر سنجیده شده است
            }

            try {
                // رد شدن از بایت‌های پیش از شروعِ بازه‌ی درخواستی (ادامه‌ی دانلود)
                $skipped = 0;
                while ($skipped < $from && ! feof($stream)) {
                    $chunk = fread($stream, min(self::CHUNK_BYTES, $from - $skipped));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $skipped += strlen($chunk);
                }

                $remaining = $to - $from + 1;
                while ($remaining > 0 && ! feof($stream)) {
                    $chunk = fread($stream, min(self::CHUNK_BYTES, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    // هر تکه بلافاصله بیرون برود؛ نشستن در بافر = قطع اتصال در nginx/پراکسی (۵۰۲)
                    flush();
                    $remaining -= strlen($chunk);
                }
            } finally {
                fclose($stream);
            }
        }, $partial ? 206 : 200, $headers);
    }

    /**
     * نام و مسیر تکه را از فهرست واقعی پشتیبان می‌سازد (مسیر مرورگر اثری ندارد) و بازه‌ی Range را می‌خواند.
     *
     * @return array{0: string, 1: string, 2: int, 3: bool} نام فایل، مسیر روی دیسک، حجم کل، «بازه‌ای است؟»
     */
    private function prepare(Request $request, string $name, string $part): array
    {
        $catalog = app(BackupCatalog::class);
        $set = $catalog->find($name);
        abort_if($set === null, 404);

        $file = $part !== '' ? $part : basename($catalog->diskPath($name));
        abort_unless(
            basename($file) === $file
                && str_ends_with(strtolower($file), '.zip')
                && in_array($file, $set['parts'], true),
            404,
        );

        $disk = Storage::disk(BackupCatalog::DISK);
        $path = BackupCatalog::DIRECTORY.'/'.$file;
        abort_unless($disk->exists($path), 404);

        $size = (int) $disk->size($path);
        [$from, $to] = $this->rangeBounds($request, $size);

        // لاگ دانلود فقط یک‌بار و همین‌جا (متد stream بدون دانش پشتیبان صدا زده می‌شود)
        activity('backups')
            ->causedBy(Filament::auth()->user())
            ->event('backup_downloaded')
            ->withProperties(['backup' => $name, 'part' => $file])
            ->log('دانلود پشتیبان');

        return [$file, $path, $size, $from !== 0 || $to !== $size - 1];
    }

    /** @return array<string, string> هدرهای مشترک دانلود */
    private function headers(string $file, int $size, bool $partial): array
    {
        [$from, $to] = $this->rangeBounds(request(), $size);

        return [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) ($to - $from + 1),
            'Content-Disposition' => 'attachment; filename="'.$file.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            // مرورگر می‌تواند دانلود قطع‌شده را ادامه دهد
            'Accept-Ranges' => 'bytes',
            // مهم‌ترین هدر ضد۵۰۲: nginx حین این پاسخ بافر نکند
            'X-Accel-Buffering' => 'no',
        ];
    }

    /**
     * بازه‌ی درخواستی از هدر Range (فقط تک‌بازه)؛ بدون هدر یا نامعتبر = کل فایل.
     *
     * @return array{0: int, 1: int} بایت شروع و پایان (شامل)
     */
    private function rangeBounds(Request $request, int $size): array
    {
        $header = trim((string) $request->header('Range', ''));
        if ($size < 1 || preg_match('/^bytes=(\d*)-(\d*)$/i', $header, $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return [0, $size - 1];
        }

        $from = $m[1] !== '' ? (int) $m[1] : max(0, $size - (int) $m[2]);
        $to = $m[2] !== '' ? min((int) $m[2], $size - 1) : $size - 1;
        if ($from > $to || $from >= $size) {
            abort(416); // بازه‌ی بیرون از فایل؛ مرورگر دانلود را از نو می‌خواهد
        }

        return [$from, $to];
    }
}
```

**نکته‌ی ساختاری مهم**: چون `headers()` و `rangeBounds()` دوبار صدا زده می‌شوند، اگر Copilot تشخیص داد این فراخوانی دوباره با `request()` داخل سرویس ناسازگار است، ساده‌سازی مجاز است: `headers()` را با پارامتر `array{0:int,1:int} $bounds` صدا بزنید تا یک‌بار محاسبه شود. منطق نباید عوض شود.

## ۱-۳) بازنویسی `app/Http/Controllers/Admin/BackupDownloadController.php`

کل محتوای فایل را با این جایگزین کنید:

```php
<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\BackupManagement;
use App\Services\Backup\BackupDownloader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * دانلود مستقیم تکه‌های پشتیبان از یک مسیر GET احراز هویت‌شده.
 * چرایی: دانلود از پاسخ Livewire برای فایل‌های بزرگ در AJAX جمع می‌شود؛ مسیر GET جدا
 * به nginx اجازه می‌دهد پاسخ جریانی را درست سرو کند (رفع ۵۰۲) و منطق استریم هم در
 * BackupDownloader متمرکز است تا کنترلر و پنل یکی باشند.
 */
class BackupDownloadController
{
    public function __construct(private readonly BackupDownloader $downloader) {}

    public function __invoke(Request $request, string $name, ?string $part = null): Response
    {
        abort_unless(BackupManagement::canAccess(), 403);

        return $this->downloader->response($request, $name, (string) $part);
    }
}
```

(کدهای قبلی کنترلر — بررسی مسیر، لاگ، هدرها — همه داخل `BackupDownloader` تکرار شده‌اند؛ پس فقط همین دو خط کار می‌کند.)

## ۱-۴) به‌روزرسانی متد `download()` در `app/Filament/Pages/BackupManagement.php`

متد فعلی `download(string $name, string $part = '')` (حدود خط ۶۲۵ تا ۶۴۴) را با این جایگزین کنید:

```php
    /** @param string $part نام یک تکه از پشتیبان چندتکه‌ای؛ خالی = تکه‌ی اول */
    public function download(string $name, string $part = ''): ?StreamedResponse
    {
        abort_unless(self::canAccess(), 403);

        $catalog = app(BackupCatalog::class);
        $set = $catalog->find($name);

        // تکه فقط از فهرست واقعی همان پشتیبان پذیرفته می‌شود (مسیرنمای مرورگر اثری ندارد)
        if ($set === null || ($part !== '' && ! in_array($part, $set['parts'], true))) {
            Notification::make()->danger()->title('این پشتیبان پیدا نشد')->send();

            return null;
        }

        $file = $part !== '' ? $part : basename($catalog->diskPath($name));

        // دانلود جریانی مقاوم (رفع ۵۰۲)؛ برای Livewire مسیر nginx داخلی معنا ندارد پس مستقیم استریم می‌کنیم
        $disk = app(BackupDownloader::class);
        $path = BackupCatalog::DIRECTORY.'/'.$file;
        $size = (int) Storage::disk(BackupCatalog::DISK)->size($path);

        activity('backups')->causedBy(Filament::auth()->user())->event('backup_downloaded')->withProperties(['backup' => $name, 'part' => $file])->log('دانلود پشتیبان');

        return $disk->stream($path, $size, false, $file);
    }
```

و این `use` را به بالای همان فایل اضافه کنید (اگر نیست):

```php
use App\Services\Backup\BackupDownloader;
```

(تست فعلی `tests/Feature/Backup/BackupPanelAndRestoreServiceTest.php` که `$page->download(...)` را صدا می‌زند بدون تغییر سبز می‌ماند.)

## ۱-۵) تنظیم جدید در `config/ava-backup.php`

این کلید را داخل آرایه‌ی برگشتی فایل اضافه کنید (مثلاً بعد از `'chunk_mb'`):

```php
    // مسیر داخلی nginx برای سروِ مستقیم بکاپ بدون عبور از PHP (X-Accel-Redirect).
    // خالی = خاموش (دانلود با استریم PHP). راه‌اندازی: بلوک nginx در docs/deploy-notes.md (بخش ۱-۷ همین سند).
    'xaccel_prefix' => env('BACKUP_XACCEL_PREFIX', ''),
```

و در `.env.example` بعد از بلاک‌های بکاپ موجود این خط را اضافه کنید:

```dotenv
# مسیر داخلی nginx برای دانلود مستقیم بکاپ (X-Accel-Redirect)؛ خالی = خاموش. مثال: /protected-backups
BACKUP_XACCEL_PREFIX=
```

## ۱-۶) تغییری در دانلود برای تست‌ها لازم نیست

تست فعلی `test_panel_actions_dispatch_typed_backup_verification_and_validate_downloads` بدون تغییر سبز می‌ماند (رفتار متد `download()` صفحه حفظ شده است).


## ۱-۷) nginx اختیاری ولی توصیه‌شده: دانلود مستقیم بدون PHP (X-Accel-Redirect)

در `docs/deploy-notes.md` بعد از بلوک nginx موجود این بخش را اضافه کنید:

```markdown
## دانلود مستقیم بکاپ با nginx (رفع نهایی ۵۰۲ برای تکه‌های بسیار بزرگ)

اگر این بلوک را اضافه کنید، فایل‌های بکاپ مستقیماً از nginx سرو می‌شوند و PHP-FPM در مسیر دانلود نیست؛
دانلود چند گیگابایتی هم قطع نمی‌شود. در `.env` سرور: `BACKUP_XACCEL_PREFIX=/protected-backups`

location ^~ /protected-backups/ {
    internal;                      # فقط از طریق هدر X-Accel-Redirect قابل دسترسی است؛ مستقیم ۴۰۴ می‌دهد
    alias /var/www/ava-news/storage/app/backups/;   # مسیر واقعی دیسک «backups» (با اسلش پایانی)
}

نکته: `internal` یعنی این مسیر از وب باز نمی‌شود؛ فقط وقتی Laravel هدر X-Accel-Redirect بدهد nginx فایل را می‌دهد.
بعد از تغییر، `sudo nginx -t && sudo systemctl reload nginx` و یک بار دانلود را تست کنید.
```

## ۱-۸) چک‌لیست سرور (اگر بعد از این تغییرات باز هم ۵۰۲ دیدید)

این موارد را در `docs/deploy-notes.md` به‌صورت یک بخش «عیب‌یابی ۵۰۲ دانلود» اضافه کنید:

```markdown
## عیب‌یابی ۵۰۲ دانلود بکاپ (به‌ترتیب احتمال)

1. **PHP-FPM حین دانلود کشته می‌شود**: در pool فایل‌های سرور
   (`/etc/php/8.5/fpm/pool.d/*.conf`) مقدار `request_terminate_timeout` را بررسی کنید؛
   اگر عددی دارد (مثلاً 300)، دانلودهای بلندتر از آن کشته می‌شوند. راه‌حل درست: فعال‌کردن
   `BACKUP_XACCEL_PREFIX` (بخش بالا) تا دانلود از PHP خارج شود.
2. **nginx حین پاسخ بافر می‌کند**: هدر `X-Accel-Buffering: no` در کد هست؛ اگر فایروال/CDN
   آن را حذف می‌کند، در بلوک php سایت `fastcgi_buffering off;` اضافه کنید.
3. **پراکسی/CDN بین کاربر و سرور** (Cloudflare و مانندش): پاسخ‌های بزرگ/طولانی را زودتر قطع
   می‌کنند. دانلود را از دامنه‌ی بدون CDN یا با `Range` امتحان کنید (کد پشتیبانی می‌کند).
4. **log ها را ببینید**: در `/var/log/nginx/error.log` عبارت
   «upstream prematurely closed» یعنی FPM وسط دانلود مرده (بند ۱).
   خطای Laravel در `storage/logs/laravel.log`.
5. بعد از تغییر php.ini یا pool: `sudo systemctl reload php8.5-fpm`.
```

## ۱-۹) تست جدید برای دانلود

در `tests/Feature/Backup/` فایل جدید `BackupDownloadStreamingTest.php` بسازید (الگوی setUp را از `BackupPanelAndRestoreServiceTest.php` کپی کنید: `InteractsWithAdminPanel`، `Storage::fake(BackupCatalog::DISK)`، mock کردن `DatabaseDumper` و `PostRestoreTasks`، و ساخت پشتیبان با `app(SiteBackupBuilder::class)->build('db')`). سه تست:

```php
public function test_download_streams_with_anti_buffer_headers(): void
{
    $name = app(SiteBackupBuilder::class)->build('db');
    $admin = $this->adminUser(); // همان راهی که تست‌های فعلی پنل با آن مدیر کل می‌سازند (trait InteractsWithAdminPanel)

    $response = $this->actingAs($admin)
        ->get(route('filament.admin.backups.download', ['name' => $name, 'part' => $name.'.zip']));

    $response->assertOk()
        ->assertHeader('X-Accel-Buffering', 'no')
        ->assertHeader('Accept-Ranges', 'bytes')
        ->assertHeader('Content-Type', 'application/zip');
    // محتوای zip باید واقعاً در پاسخ باشد (استریم از دیسک)
    $this->assertGreaterThan(0, strlen($response->getContent() ?? ''));
}

public function test_download_supports_range_requests(): void
{
    $name = app(SiteBackupBuilder::class)->build('db');
    $size = Storage::disk(BackupCatalog::DISK)->size(BackupCatalog::DIRECTORY.'/'.$name.'.zip');
    $admin = $this->adminUser();

    $response = $this->actingAs($admin)
        ->withHeaders(['Range' => 'bytes=0-99'])
        ->get(route('filament.admin.backups.download', ['name' => $name, 'part' => $name.'.zip']));

    $response->assertStatus(206)
        ->assertHeader('Content-Range', 'bytes 0-99/'.$size);
    $this->assertSame(100, strlen($response->getContent() ?? ''));
}

public function test_download_rejects_unknown_part_and_guest(): void
{
    $name = app(SiteBackupBuilder::class)->build('db');

    $this->get(route('filament.admin.backups.download', ['name' => $name, 'part' => 'other.zip']))
        ->assertForbidden(); // مهمان: کنترل دسترسی پنل قبل از همه‌چیز

    $admin = $this->adminUser();
    $this->actingAs($admin)
        ->get(route('filament.admin.backups.download', ['name' => $name, 'part' => 'nope.zip']))
        ->assertNotFound();
}
```

(اگر نام متد ساخت کاربر مدیر کل در trait چیز دیگری است — مثلاً `createSuperAdmin()` — همان را به‌کار ببرید؛ منطق تست نباید تغییر کند.)

---

# بخش ۲ — بخش واضحِ «بازگردانی» + بازگردانی هر نوع پشتیبان

وضعیت فعلی: بازگردانی فقط یک دکمه‌ی قرمز کنار هر ردیف در تب «پشتیبان‌ها»ست و هیچ راهی برای
بازگرداندن پشتیبان‌های بیرون از سرور (فایل دانلودشده روی رایانه، نسخه‌ی روی S3/FTP/SFTP،
یا فایلی که با SFTP روی سرور گذاشته شده) از پنل نیست؛ فقط دستور artisan دارد.
این بخش: (الف) تب مستقل و شفاف «بازگردانی» با راهنمای کامل، (ب) افزودن پشتیبان بیرونی به
فهرست از دو راه — آپلود فایل از رایانه، و مسیر فایل روی سرور — با همان سرویس امن
`BackupIngest` که تست دارد.

## ۲-۱) تغییرات `app/Filament/Pages/BackupManagement.php`

### الف) تب جدید

متد `showTab` را با این جایگزین کنید:

```php
    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, ['schedule', 'destinations', 'restore'], true) ? $tab : 'backups';
    }
```

در متد `startRestore` بعد از `$this->confirmWord = '';` این خط را اضافه کنید تا صفحه خودکار به تب بازگردانی برود:

```php
        $this->tab = 'restore';
```

### ب) نشانگر «بازگردانی در حال اجرا»

این متد را به کلاس اضافه کنید:

```php
    /** آیا بازگردانی هم‌اکنون در صف در حال اجراست؟ (بنر وضعیت؛ پر و خالی‌اش با RestoreDatabaseJob) */
    public function restoreRunning(): bool
    {
        return (bool) Cache::get('ava:backup:restore-running');
    }
```

### ج) افزودن پشتیبان بیرونی — دو اکشن + انتخاب تکه‌ی اول

این متدها را به کلاس اضافه کنید (و `use` های زیر را به بالای فایل بیفزایید):

```php
use App\Services\Backup\BackupIngest;
use Filament\Forms\Components\FileUpload;
use RuntimeException;
use ZipArchive;
```

```php
    /** @return list<\Filament\Actions\Action> دکمه‌های بالای صفحه: افزودن پشتیبان بیرونی به فهرست */
    protected function getHeaderActions(): array
    {
        return [
            $this->uploadBackupsAction(),
            $this->ingestPathAction(),
        ];
    }

    /**
     * افزودن پشتیبان از فایل‌های رایانه: zipِ کامل یا همه‌ی تکه‌های یک پشتیبان با هم.
     * سقف حجم واقعی به تنظیمات PHP سرور بستگی دارد؛ برای فایل‌های بزرگ‌تر از آن،
     * «افزودن از مسیر سرور» (ingestPathAction) است.
     */
    public function uploadBackupsAction(): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('uploadBackups')
            ->label('افزودن پشتیبان از فایل')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->modalHeading('افزودن پشتیبان از فایل‌های رایانه')
            ->modalDescription('فایل zip پشتیبان یا همه‌ی تکه‌های آن (part01 تا آخر) را با هم انتخاب کنید. برای فایل‌های بزرگ‌تر از سقف آپلود سرور، از «افزودن پشتیبان از مسیر سرور» استفاده کنید.')
            ->schema([
                FileUpload::make('files')
                    ->label('فایل‌های پشتیبان (zip)')
                    ->multiple()
                    ->minFiles(1)
                    ->maxFiles(50)
                    ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed'])
                    ->disk(BackupCatalog::DISK)
                    ->directory('incoming')
                    ->visibility('private')
                    // سقف Filament به کیلوبایت است؛ مقدار از تنظیمات می‌آید تا با سقف واقعی سرور یکی باشد
                    ->maxSize((int) config('ava-backup.upload_max_mb', 512) * 1024)
                    ->helperText('مثال: ava-news-full-2026-12-01-02-30-00.zip و همه‌ی partهایش. فایل‌ها بعد از ثبت موفق از اینجا پاک می‌شوند.')
                    ->required(),
            ])
            ->action(function (array $data): void {
                abort_unless(self::canAccess(), 403);

                $disk = Storage::disk(BackupCatalog::DISK);
                $paths = array_map(fn (string $relative): string => $disk->path($relative), array_values((array) ($data['files'] ?? [])));
                $source = $this->pickIngestSource($paths);

                if ($source === null) {
                    Notification::make()->danger()->title('تکه‌ی اول پشتیبان پیدا نشد')
                        ->body('فایل انتخابی فهرست (manifest) ندارد یا نخستین تکه بین انتخاب‌ها نیست؛ همه‌ی تکه‌ها را با هم انتخاب کنید.')->send();

                    return;
                }

                $name = $this->ingest($source);

                if ($name !== null) {
                    // فایل‌های آپلودی دیگر لازم نیست؛ نسخه‌ی واقعی در فهرست پشتیبان‌ها کپی شده است
                    foreach ($paths as $path) {
                        @unlink($path);
                    }
                }
            });
    }

    /** افزودن پشتیبان از مسیر سرور (برای تکه‌های چندصد مگابایتی که با SFTP گذاشته شده‌اند) */
    public function ingestPathAction(): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('ingestPath')
            ->label('افزودن پشتیبان از مسیر سرور')
            ->icon(Heroicon::OutlinedFolderOpen)
            ->color('gray')
            ->modalHeading('افزودن پشتیبان از مسیر سرور')
            ->modalDescription('مسیر کامل فایل zip را بنویسید؛ برای پشتیبان چندتکه مسیر «تکه‌ی اول» و با همه‌ی تکه‌ها در همان پوشه. مثال: /root/backups/ava-news-full-2026-12-01-02-30-00.zip')
            ->schema([
                \Filament\Forms\Components\TextInput::make('path')
                    ->label('مسیر فایل روی سرور')
                    ->required()
                    ->maxLength(500)
                    ->extraInputAttributes(['dir' => 'ltr', 'autocomplete' => 'off']),
            ])
            ->action(function (array $data): void {
                abort_unless(self::canAccess(), 403);

                $path = trim((string) ($data['path'] ?? ''));
                $real = realpath($path);

                // فایل زیر public از وب در دسترس است؛ پشتیبان هرگز نباید آنجا باشد
                if ($real === false || ! is_file($real) || ! str_ends_with(strtolower($real), '.zip') || str_starts_with($real, public_path())) {
                    Notification::make()->danger()->title('فایل پیدا نشد یا مجاز نیست')
                        ->body('مسیر را بررسی کنید؛ فایل باید zip باشد و بهتر است بیرون از پوشه‌ی public باشد.')->send();

                    return;
                }

                $this->ingest($real);
            });
    }

    /**
     * ثبت پشتیبان بیرونی در فهرست با BackupIngest و پیام نتیجه.
     *
     * @return string|null نام پشتیبان در صورت موفقیت
     */
    private function ingest(string $source): ?string
    {
        try {
            $name = app(BackupIngest::class)->register($source);
        } catch (RuntimeException $exception) {
            Notification::make()->danger()->title('ثبت پشتیبان انجام نشد')->body($exception->getMessage())->send();

            return null;
        }

        activity('backups')->causedBy(Filament::auth()->user())->event('backup_ingested')->withProperties(['backup' => $name])->log('ثبت پشتیبان بیرونی در فهرست');
        Notification::make()->success()->title('پشتیبان ثبت شد')->body('«'.$name.'» اکنون در تب «بازگردانی» موجود است.')->send();

        return $name;
    }

    /**
     * برگزیدن فایلی که «نخستین تکه» یا خود zip کامل است: تکه‌ی اول در manifest پشتیبان.
     *
     * @param  list<string>  $paths
     */
    private function pickIngestSource(array $paths): ?string
    {
        foreach ($paths as $path) {
            if (! is_file($path) || ! str_ends_with(strtolower($path), '.zip')) {
                continue;
            }

            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                continue;
            }

            $json = $zip->getFromName('manifest.json');
            $zip->close();

            $manifest = is_string($json) ? json_decode($json, true) : null;
            $first = is_array($manifest) ? (string) (($manifest['parts'] ?? [])[0] ?? '') : '';

            if ($first !== '' && basename($path) === $first) {
                return $path;
            }
        }

        return null;
    }
```

### د) تنظیم سقف آپلود در `config/ava-backup.php`

کنار کلید `xaccel_prefix` (بخش ۱-۵) این کلید را هم اضافه کنید:

```php
    // سقف حجم هر فایل در فرم «افزودن پشتیبان از فایل» پنل (مگابایت). سقف واقعی PHP (upload_max_filesize)
    // می‌تواند کمتر باشد؛ در آن حالت خطای آپلود پنل، مقدارهای php.ini را نشان می‌دهد.
    'upload_max_mb' => (float) env('BACKUP_UPLOAD_MAX_MB', 512),
```

## ۲-۲) تغییرات `RestoreDatabaseJob` (`app/Jobs/RestoreDatabaseJob.php`)

کل محتوای `handle` را با این جایگزین کنید (و `use Illuminate\Support\Facades\Cache;` را اضافه کنید):

```php
    public function handle(RestoreService $service): void
    {
        // نشانگر «بازگردانی در حال اجراست» برای بنر صفحه‌ی پنل؛ پس از پایان (حتی با خطا) برداشته می‌شود
        Cache::put('ava:backup:restore-running', true, now()->addHours(3));

        try {
            try {
                $service->restore($this->backupName, $this->userId);
            } catch (AdminActionException) {
                // پیام و لاگ را خود سرویس ثبت کرده است؛ job با خطا تمام نمی‌شود تا تکرار نشود
            }
        } finally {
            Cache::forget('ava:backup:restore-running');
        }
    }
```

## ۲-۳) تغییرات نمای `resources/views/filament/admin/pages/backup-management.blade.php`

تغییرها به‌ترتیب:

**الف) نوار تب‌ها**: یک دکمه‌ی چهارم با رنگ هشدار اضافه کنید (بعد از دکمه‌ی «مقصدها»):

```blade
<button type="button" wire:click="showTab('restore')" class="fi-btn ..." style="{{ $tab === 'restore' ? 'background:#dc2626;color:#fff;' : '' }}" data-tab="restore">بازگردانی</button>
```

(اگر استفاده از کامپوننت دکمه راحت‌تر است: `<x-filament::button wire:click="showTab('restore')" :color="$tab === 'restore' ? 'danger' : 'gray'" size="sm" data-tab="restore">بازگردانی</x-filament::button>`)

**ب) بنر «بازگردانی در حال اجرا»** — بالای هر دو تبِ «پشتیبان‌ها» و «بازگردانی» (فقط یک‌بار، قبل از `@if ($tab === 'schedule')`) اضافه کنید:

```blade
@if ($this->restoreRunning())
    <div style="border:2px solid #d97706;border-radius:.5rem;padding:.75rem 1rem;background:rgba(217,119,6,.08);" data-restore-running>
        <strong>بازگردانی هم‌اکنون در حال اجراست.</strong>
        تا پایان، سایت می‌تواند کند شود و داده‌ها در حال جایگزینی‌اند. این صفحه را نبندید؛ گزارش پایین همین تب پس از پایان تازه می‌شود.
    </div>
@endif
```

**ج) محتوای تب «بازگردانی»** — بعد از بلوک `@elseif ($tab === 'destinations') ... @endif` و **قبل از** `@else` (تب پشتیبان‌ها) این بخش را اضافه کنید؛ و **بلوک تأیید بازگردانی و «گزارش آخرین بازگردانی» را از انتهای فایل به داخل همین تب منتقل کنید** (این دو بلوک الان بیرون از شرط تب‌ها رندر می‌شوند و باید فقط در تب بازگردانی دیده شوند):

```blade
        @elseif ($tab === 'restore')
        <div style="display:grid;gap:1rem;" data-restore-tab>
            <p style="opacity:.85;">
                بازگردانی، داده‌ی فعلی را با محتوای پشتیبان جایگزین می‌کند: <strong>دیتابیس</strong> همیشه برمی‌گردد و در پشتیبان
                «کامل» یا «تغییرات»، <strong>همه‌ی فایل‌ها</strong> (تصویرها، رسانه‌ها، لوگو و…) هم برمی‌گردند.
                پیش از شروع، خودِ سایت یک <strong>پشتیبان ایمنی</strong> می‌گیرد و اگر بازگردانی خراب شود همان برمی‌گردد.
                اجرا در صف است؛ worker صف باید روشن باشد. پشتیبان خراب بازگردانده نمی‌شود.
            </p>

            <fieldset wire:poll.15s style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;">
                <legend style="font-weight:700;padding:0 .5rem;">پشتیبان‌های قابل بازگردانی</legend>
                @forelse ($this->backups() as $backup)
                    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem;padding:.5rem 0;border-bottom:1px solid rgba(128,128,128,.15);" data-restore-row="{{ $backup['name'] }}">
                        <div>
                            <strong dir="ltr">{{ $backup['name'] }}</strong>
                            <div style="opacity:.75;font-size:.85rem;">
                                {{ $backup['type_label'] }} — {{ $backup['date'] }} — <span dir="ltr">{{ $backup['size'] }}</span>
                                @if ($backup['base'] !== null) — بر پایه‌ی کامل: <span dir="ltr">{{ $backup['base'] }}</span> @endif
                            </div>
                            <div style="font-size:.85rem;" data-restore-health="{{ $backup['health'] }}">
                                سلامت: <strong style="color:{{ $backup['health'] === 'healthy' ? '#16a34a' : ($backup['health'] === 'damaged' ? '#dc2626' : 'inherit') }};">{{ $backup['health_label'] }}</strong>
                            </div>
                        </div>
                        <x-filament::button wire:click="startRestore('{{ $backup['name'] }}')" color="danger" size="sm">
                            {{ $backup['legacy'] || $backup['type'] === 'db' ? 'بازگردانی دیتابیس' : 'بازگردانی کامل' }}
                        </x-filament::button>
                    </div>
                @empty
                    <p style="opacity:.8;">هنوز پشتیبانی ثبت نشده است. با دکمه‌های بالای صفحه («افزودن پشتیبان از فایل» یا «از مسیر سرور») می‌توانید پشتیبان بیرونی را ثبت کنید.</p>
                @endforelse
            </fieldset>

            {{-- بلوک تأیید بازگردانی (همان fieldset فعلی با شرط $restoreTarget !== '') اینجا قرار می‌گیرد --}}
            @if ($restoreTarget !== '')
                ... [محتویات فعلی fieldset تأیید را بدون تغییر منتقل کنید]
            @endif

            {{-- بلوک «گزارش آخرین بازگردانی» (متغیر $report) هم به همین تب منتقل شود --}}
            @if ($report !== null)
                ... [محتویات فعلی fieldset گزارش را بدون تغییر منتقل کنید]
            @endif
        </div>
```

**د) توضیح دو خطی زیر دکمه‌های «افزودن پشتیبان»**: زیر خروجی `<x-filament-actions::modals />` نیازی به چیزی نیست؛ خود اکشن‌ها بالا صفحه رندر می‌شوند.

**هـ) چیزهایی که حذف/جابه‌جا می‌شوند**: فقط «جابه‌جایی» دو بلوک تأیید و گزارش به تب بازگردانی؛ دکمه‌ی «بازگردانی» کنار هر ردیف در تب «پشتیبان‌ها» سر جایش می‌ماند (کلیک روی آن، کاربر را با `$this->tab = 'restore'` به تب بازگردانی می‌برد).

## ۲-۴) تست‌های بخش ۲

در `tests/Feature/Backup/BackupPanelAndRestoreServiceTest.php` (یا فایل جدید `BackupRestoreTabTest.php` با همان setUp) این دو تست را اضافه کنید:

```php
public function test_ingest_from_server_path_registers_backup_in_panel_list(): void
{
    // یک پشتیبان می‌سازیم، فایلش را بیرون از دیسک بکاپ می‌گذاریم و با مسیر ثبتش می‌کنیم
    $name = app(SiteBackupBuilder::class)->build('db');
    $disk = Storage::disk(BackupCatalog::DISK);
    $external = $this->sandbox.'/external';
    File::ensureDirectoryExists($external);
    File::copy($disk->path(BackupCatalog::DIRECTORY.'/'.$name.'.zip'), $external.'/'.$name.'.zip');
    // از فهرست حذفش می‌کنیم تا «ثبت بیرونی» واقعاً آزموده شود
    $disk->delete(BackupCatalog::DIRECTORY.'/'.$name.'.zip');
    $disk->delete(BackupCatalog::DIRECTORY.'/'.$name.'.meta.json');
    $disk->delete(BackupCatalog::DIRECTORY.'/'.$name.'.manifest.json');

    Livewire::test(BackupManagement::class)
        ->callAction('ingestPath', data: ['path' => $external.'/'.$name.'.zip'])
        ->assertNotified('پشتیبان ثبت شد');

    $this->assertTrue(app(BackupCatalog::class)->exists($name));
}

public function test_ingest_rejects_paths_under_public_directory(): void
{
    Livewire::test(BackupManagement::class)
        ->callAction('ingestPath', data: ['path' => public_path('nope.zip')])
        ->assertNotified();

    $this->assertGuestLogHasNoIngest(); // ساده‌تر: فقط مطمئن شوید فهرست تغییری نکرده است
}
```

(تست دوم را ساده‌تر کنید: بعد از فراخوانی، `app(BackupCatalog::class)->names()` باید بدون تغییر باشد؛ متد کمکی الکی مثل `assertGuestLogHasNoIngest` نسازید.)

تست بنر «در حال اجرا»:

```php
public function test_restore_running_flag_is_set_while_job_executes(): void
{
    Cache::put('ava:backup:restore-running', true, now()->addMinutes(5));
    Livewire::test(BackupManagement::class)->assertSee('بازگردانی هم‌اکنون در حال اجراست');
    Cache::forget('ava:backup:restore-running');
    Livewire::test(BackupManagement::class)->assertDontSee('بازگردانی هم‌اکنون در حال اجراست');
}
```

(در صورت نیاز `use Illuminate\Support\Facades\Cache;` اضافه شود.)


# بخش ۳ — رفع باگ‌های پنل مدیریت

## ۳-۱) دکمه‌ی مدادی خبر در فهرست، مودال ویرایش خراب باز می‌کند (مهم)

**فایل:** `app/Filament/Resources/News/Tables/NewsTable.php` — خط حدود ۶۳.

**مشکل:** `EditAction::make()->iconButton()` بدون `->url()`. مودال از رکوردِ جدول پر می‌شود که (الف) فقط `LIST_COLUMNS` را خوانده (بدون `lead`، `body`، فیلدهای سئو، تصویر)، (ب) فیلد ترجمه‌پذیر `title` را رشته‌ی زبان فعلی می‌دهد نه آرایه‌ی `title.fa/title.en`. نتیجه: همه‌ی فیلدهای لازم خالی‌اند و ذخیره همیشه در اعتبارسنجی می‌ماند.

**رفع:** مدادی باید به صفحه‌ی ویرایش کامل برود (همان کاری که کلیک روی ردیف می‌کند):

```php
->recordActions([
    EditAction::make()->iconButton()->tooltip('ویرایش خبر')
        ->url(fn (News $record): string => NewsResource::getUrl('edit', ['record' => $record])),
    // بقیه‌ی اکشن‌ها بدون تغییر...
```

## ۳-۲) همان باگ در فهرست «صفحه‌های ثابت» (مهم)

**فایل:** `app/Filament/Resources/Pages/PageResource.php` — خط حدود ۱۵۹ (داخل `ListPages`).

**مشکل:** دو لایه: `EditAction::make()` بدون url، و کوئری فهرست با `->select(['id','title','slug','is_active','updated_at','deleted_at'])` که `body` و فیلدهای سئو را نمی‌خواند. مودال همیشه خالی و ذخیره ناموفق.

**رفع:** همان الگوی ۳-۱:

```php
EditAction::make()
    ->url(fn (Page $record): string => PageResource::getUrl('edit', ['record' => $record])),
```

(اگر `EditAction` داخل کلاس دیگری مثل `ListPages.php` تعریف شده، همان‌جا اصلاح شود؛ `Page` مدل است.)

## ۳-۳) دکمه‌ی «ویرایش آیتم‌ها» در فهرست منوها

**فایل:** `app/Filament/Resources/Menus/MenuResource.php` — خط حدود ۱۰۰.

**مشکل:** فرمِ اکشن به شکل `title.fa/title.en` است ولی `attributesToArray` فقط ترجمه‌ی زبان فعلی می‌دهد → عنوان خالی → ذخیره ناموفق.

**رفع:** ترجمه‌ها را قبل از پر شدن مودال بده (همان کاری که `EditMenu::mutateFormDataBeforeFill` می‌کند):

```php
->recordActions([
    EditAction::make()->label('ویرایش آیتم‌ها')
        ->mutateRecordDataUsing(fn (array $data, Menu $record): array => ['title' => $record->getTranslations('title')] + $data),
])
```

## ۳-۴) کوئری اضافه به‌ازای هر ردیف در «لاگ ۴۰۴» (N+1)

**فایل:** `app/Filament/Resources/NotFoundLogs/NotFoundLogResource.php` — خط حدود ۸۴ و ۱۲۴.

**مشکل:** ستون `has_redirect` و شرط نمایش اکشن «ساخت ریدایرکت»، هر دو به‌ازای هر ردیف یک کوئری `exists()` جدا اجرا می‌کنند (تا ۱۰۰ کوئری اضافه در هر رندر).

**رفع:** یک زیرکوئری در کوئری اصلی صفحه، و خواندن مقدارش در ستون و اکشن:

```php
->modifyQueryUsing(fn (Builder $query): Builder => $query->addSelect([
    // «آیا برای همین مسیر ریدایرکت هست؟» با یک زیرکوئری به‌ازای کل صفحه، نه یک کوئری به‌ازای هر ردیف
    'redirect_exists' => Redirect::query()->selectRaw('count(*)')->whereColumn('from_path', 'not_found_logs.path'),
]))
```

ستون:

```php
TextColumn::make('has_redirect')
    ->label('ریدایرکت')
    ->badge()
    ->state(fn (NotFoundLog $record): string => ((int) $record->getAttribute('redirect_exists')) > 0 ? 'دارد' : 'ندارد')
    ->color(fn (string $state): string => $state === 'دارد' ? 'success' : 'gray'),
```

و در `createRedirectAction` شرط `visible`:

```php
->visible(function (NotFoundLog $record): bool {
    $user = Filament::auth()->user();

    return $user instanceof User && $user->can('create', Redirect::class)
        && ((int) $record->getAttribute('redirect_exists')) === 0;
})
```

(اگر `NotFoundLogResource` از قبل `modifyQueryUsing` دارد، فقط `addSelect` را به آن اضافه کنید. دقت کنید بعد از «ساخت ریدایرکت» جدول دوباره رندر می‌شود و مقدار تازه می‌شود.)

## ۳-۵) بار غیرضروری رکورد «موضوع» در لاگ فعالیت‌ها

**فایل:** `app/Filament/Resources/ActivityLogs/ActivityLogResource.php` — خط حدود ۷۵.

**مشکل:** `->with(['causer', 'subject'])` کل مدل موضوع (مثلاً خبر با کل `body`) را برای هر ردیف لود می‌کند، در حالی که فقط اکشن نادر «بازگردانی جایگزینی متن» به آن نیاز دارد.

**رفع:** `subject` را از eager-load بردارید و داخل اکشن revert (حدود خط ۱۶۲) با `$record->loadMissing('subject')` لود کنید. `->with('causer')` می‌ماند.

## ۳-۶) کوئری دوباره در ویجت‌های نمودار داشبورد

**فایل‌ها:** `app/Filament/Widgets/VisitsChartWidget.php` (خط ~۳۹) و `app/Filament/Widgets/CategoryShareChartWidget.php` (خط ~۳۸).

**مشکل:** `getDescription()` و `getData()` هر دو سری داده را جداگانه حساب می‌کنند (دو کوئری سنگین به‌ازای هر رندر).

**رفع:** نتیجه را در یک پراپرتی کش کنید:

```php
/** کش داده‌ی نمودار در طول یک رندر (بدون آن، توضیح و داده هر کدام جدا کوئری می‌زنند) */
private ?array $seriesCache = null;

private function series(): array
{
    return $this->seriesCache ??= /* همان بدنه‌ی فعلی */;
}
```

و در `CategoryShareChartWidget` همین کار با `categoryShare()`.

---

# بخش ۴ — رفع باگ‌های بک‌اند سایت

## ۴-۱) تغییر نامک نسخه‌ی انگلیسی خبر، ریدایرکت ۳۰۱ اشتباه می‌سازد (مهم)

**فایل‌ها:** `app/Services/Redirects/RedirectService.php` (متد `handleSlugChange`، حدود خط ۸۲) و `app/Observers/NewsObserver.php` (حدود خط ۱۳۳).

**مشکل:** هر دو زبان با مسیر بدون پیشوند `/news/{id}/{slug}` ثبت می‌شوند؛ یعنی (الف) آدرس قدیمی واقعیِ انگلیسی `/en/news/{id}/{old}` هیچ ریدایرکتی نمی‌گیرد و ۴۰۴ می‌شود، (ب) یک ردیف غلط با ساختار فارسی ساخته می‌شود، (ج) اگر نامک fa و en قبلی یکی بود، ردیفِ فارسی بازنویسی می‌شود (مسیر مبدأ UNIQUE است) و لینک‌های فارسی دوپاره می‌شوند.

**رفع:** پیشوند زبان را به متد بدهید:

در `RedirectService.php`:

```php
    /**
     * ریدایرکت ۳۰۱ خودکار هنگام تغییر نامک خبر منتشرشده.
     * پیشوند زبان چون آدرس انگلیسی زیر /en است وگرنه ریدایرکتِ غلط برای هر دو زبان ثبت می‌شد.
     */
    public function handleSlugChange(News $news, string $oldSlug, string $newSlug, string $prefix = ''): ?Redirect
    {
        $oldSlug = trim($oldSlug);
        $newSlug = trim($newSlug);

        if ($oldSlug === '' || $newSlug === '' || $oldSlug === $newSlug) {
            return null;
        }

        return $this->handlePathChange($prefix.'/news/'.$news->getKey().'/'.$oldSlug, $prefix.'/news/'.$news->getKey().'/'.$newSlug);
    }
```

در `NewsObserver.php`:

```php
        foreach (['fa', 'en'] as $locale) {
            // آدرس انگلیسی زیر /en است؛ بدون پیشوند، ریدایرکت هر دو زبان روی یک مسیرِ اشتباه می‌افتاد
            $this->redirects->handleSlugChange($news, (string) ($old[$locale] ?? ''), $news->getTranslation('slug', $locale, false), $locale === 'en' ? '/en' : '');
        }
```

(`RedirectPath::normalize` مسیر `/en/...` را دست‌نخورده استاندارد می‌کند؛ تغییر دیگری لازم نیست.)

## ۴-۲) نوار «خبر فوری» از دسته‌های غیرقابل‌نمایش خبر می‌آورد (لینک ۴۰۴)

**فایل:** `app/Services/Site/SiteShell.php` — متد `breaking()` (حدود خط ۸۳).

**مشکل:** کوئری فقط `breakingActive()` است و فیلتر «دسته‌ی عمومی‌نمایان» ندارد؛ بقیه‌ی سطوح سایت (خانه، فهرست‌ها، نقشه، خود صفحه‌ی خبر) دسته‌های غیرفعال/دارای والدِ غیرفعال را فیلتر می‌کنند. نتیجه: خبری از دسته‌ی خاموش‌شده در نوار بالای همه‌ی صفحات می‌ماند و کلیک رویش ۴۰۴ می‌شود.

**رفع:** قبل از `->when($locale === 'en', ...)` این خط را اضافه کنید:

```php
            return News::query()
                ->breakingActive()
                // خبرِ دسته‌ی خاموش یا دارای والدِ خاموش در صفحه‌ی خودش ۴۰۴ می‌شود؛ در نوار فوری هم نباید بیاید
                ->whereIn('category_id', Category::query()->publiclyVisible()->select('id'))
                ->when($locale === 'en', fn ($query) => $query->where('en_enabled', true))
```

(مدل `Category` از قبل در همین فایل استفاده شده؛ import در صورت نیاز اضافه شود. نتیجه در کش ۲ دقیقه‌ای است، پس هزینه‌ی کوئری مهم نیست.)

## ۴-۳) لینک منو به زیردسته‌ای که والدش خاموش است، ۴۰۴ می‌دهد

**فایل:** `app/Services/Site/SiteShell.php` — داخل `itemUrl`، خط `match` حدود ۲۵۹.

**مشکل:** فقط `$target->is_active` چک می‌شود؛ ولی «قابل‌نمایش بودن» دسته شامل فعال بودن والد هم هست.

**رفع:** از متد آماده‌ی مدل استفاده کنید:

```php
        return match (true) {
            // isPubliclyVisible خود والد را هم می‌سنجد؛ فقط is_active زیردسته‌ی پشتِ دسته‌ی خاموش را ۴۰۴ می‌کرد
            $target instanceof Category => $target->isPubliclyVisible() ? $this->prefix($locale).'/category/'.rawurlencode($this->localized($target, 'slug', $locale)) : null,
            $target instanceof Page => $this->prefix($locale).'/page/'.rawurlencode($this->localized($target, 'slug', $locale)),
            default => null,
        };
```

## ۴-۴) کلید ویژگی «زمان آخرین به‌روزرسانی» هیچ اثری ندارد

**فایل:** `app/Services/Site/SiteShell.php` — در `forLocale()`، خط `'last_updated' => $this->lastUpdated($locale),`.

**مشکل:** در «مدیریت ویژگی‌ها» این قابلیت کلید دارد و خاموش/روشن می‌شود، ولی کد بی‌قید همیشه مقدار می‌دهد و هدر همیشه نشانش می‌دهد — قانون «هر قابلیت از مدیریت ویژگی‌ها خاموش شود» در همین مورد نقض است.

**رفع:**

```php
            // کلید «مدیریت ویژگی‌ها» باید واقعاً خاموش‌کننده باشد؛ بی‌قید بودنش کلید را بی‌اثر می‌کرد
            'last_updated' => $this->features->isEnabled('last_updated') ? $this->lastUpdated($locale) : null,
```

(کامپوننت هدر وقتی مقدار null باشد چیزی رندر نمی‌کند؛ تغییر فرانت لازم نیست.)

## ۴-۵) نقشه‌ی سایت، صفحه‌ی خبرنامه را وقتی قابلیت خاموش است هم تبلیغ می‌کند

**فایل:** `app/Services/Seo/SitemapBuilder.php` — متد `pages()` (حدود خط ۱۲۴).

**مشکل:** `STATIC_PATHS` بی‌قید شامل `/newsletter` است؛ وقتی قابلیت خبرنامه خاموش باشد آن صفحه ۴۰۴ است و نقشه‌ی سایت آدرس ۴۰۴ می‌دهد.

**رفع:** اول متد `pages()`، داخل closure:

```php
            // صفحه‌ی خبرنامه وقتی قابلیتش خاموش است ۴۰۴ می‌شود؛ آدرس ۴۰۴ در نقشه‌ی سایت نباید بیاید
            $staticPaths = feature('newsletter') ? self::STATIC_PATHS : array_values(array_filter(self::STATIC_PATHS, fn (string $path): bool => $path !== '/newsletter'));
            foreach ($staticPaths as $path) {
```

و حلقه‌ی `foreach (self::STATIC_PATHS ...)` موجود از `$staticPaths` بخواند.

## ۴-۶) کلید کش صفحه‌ی مهمان‌ها بدون نام میزبان (اگر سایت با دو دامنه دیده شود، کانونیکال‌ها قاطی می‌شوند)

**فایل:** `app/Http/Middleware/CacheGuestPage.php` — متد `key()` (حدود خط ۱۱۱).

**رفع:** به آرایه‌ی `$parts` این عنصر را اضافه کنید (بعد از `appearance`):

```php
            // نام میزبان هم در کلید باشد؛ وگرنه کشِ ساخته‌شده روی دامنه‌ی دیگر، کانونیکال/OG همان دامنه‌ی دیگر را می‌داد
            $request->getHost(),
```

## ۴-۷) پیام‌های اعتبارسنجی فرم‌های عمومی انگلیسی‌اند (مهم برای سایت فارسی)

**مشکل:** پروژه هیچ پوشه‌ی ترجمه ندارد (`lang/` وجود ندارد) و `config/app.php` پیش‌فرض `en` است؛ پس همه‌ی پیام‌های `$request->validate()` در فرم‌های نظر، تماس، خبرنامه، رأی و ورود/ثبت‌نام، برای کاربر فارسی‌زبان به انگلیسی نمایش داده می‌شود.

**رفع:** پوشه‌ی `lang/fa/` بسازید با این چهار فایل (متن‌ها استاندارد ترجمه‌ی فارسی لاراول هستند؛ برای احتیام در کیفیت، دقیقاً همین محتوا را بگذارید):

`lang/fa/validation.php`:

```php
<?php

return [
    'accepted' => 'مقدار فیلد :attribute باید پذیرفته شود.',
    'accepted_if' => 'مقدار فیلد :attribute باید پذیرفته شود وقتی :other مقداری برابر :value دارد.',
    'active_url' => 'آدرس :attribute معتبر نیست.',
    'after' => 'تاریخ :attribute باید بعد از :date باشد.',
    'after_or_equal' => 'تاریخ :attribute باید بعد از :date یا برابر آن باشد.',
    'alpha' => 'فیلد :attribute فقط می‌تواند شامل حروف باشد.',
    'alpha_dash' => 'فیلد :attribute فقط می‌تواند شامل حروف، عدد، خط تیره و زیرخط باشد.',
    'alpha_num' => 'فیلد :attribute فقط می‌تواند شامل حروف و عدد باشد.',
    'array' => 'فیلد :attribute باید یک آرایه باشد.',
    'before' => 'تاریخ :attribute باید قبل از :date باشد.',
    'before_or_equal' => 'تاریخ :attribute باید قبل از :date یا برابر آن باشد.',
    'between' => ['numeric' => 'مقدار فیلد :attribute باید بین :min و :max باشد.', 'file' => 'حجم فایل :attribute باید بین :min و :max کیلوبایت باشد.', 'string' => 'طول فیلد :attribute باید بین :min و :max نویسه باشد.', 'array' => 'تعداد موارد فیلد :attribute باید بین :min و :max باشد.'],
    'boolean' => 'مقدار فیلد :attribute باید درست یا نادرست باشد.',
    'confirmed' => 'مقدار تکرار فیلد :attribute با آن نمی‌خواند.',
    'current_password' => 'گذرواژه‌ی فعلی نادرست است.',
    'date' => 'مقدار :attribute تاریخ معتبری نیست.',
    'date_equals' => 'مقدار :attribute باید برابر :date باشد.',
    'date_format' => 'قالب :attribute باید :format باشد.',
    'different' => 'مقادیر فیلدهای :attribute و :other باید متفاوت باشند.',
    'digits' => 'طول :attribute باید :digits رقم باشد.',
    'digits_between' => 'طول :attribute باید بین :min و :max رقم باشد.',
    'dimensions' => 'ابعاد تصویر :attribute نامعتبر است.',
    'distinct' => 'مقدار فیلد :attribute نباید تکراری باشد.',
    'email' => 'قالب :attribute باید یک نشانی رایانامه‌ی معتبر باشد.',
    'ends_with' => 'مقدار :attribute باید با یکی از این‌ها تمام شود: :values.',
    'exists' => 'مقدار انتخابی :attribute معتبر نیست.',
    'file' => 'فیلد :attribute باید یک فایل باشد.',
    'filled' => 'فیلد :attribute باید مقداری داشته باشد.',
    'gt' => ['numeric' => 'مقدار فیلد :attribute باید بزرگ‌تر از :value باشد.', 'file' => 'حجم فایل :attribute باید بزرگ‌تر از :value کیلوبایت باشد.', 'string' => 'طول فیلد :attribute باید بیشتر از :value نویسه باشد.', 'array' => 'تعداد موارد فیلد :attribute باید بیشتر از :value باشد.'],
    'gte' => ['numeric' => 'مقدار فیلد :attribute باید بزرگ‌تر یا برابر :value باشد.', 'file' => 'حجم فایل :attribute باید بزرگ‌تر یا برابر :value کیلوبایت باشد.', 'string' => 'طول فیلد :attribute باید بیشتر یا برابر :value نویسه باشد.', 'array' => 'تعداد موارد فیلد :attribute باید بیشتر یا برابر :value باشد.'],
    'image' => 'فیلد :attribute باید تصویر باشد.',
    'in' => 'مقدار انتخابی :attribute معتبر نیست.',
    'in_array' => 'مقدار فیلد :attribute در :other وجود ندارد.',
    'integer' => 'مقدار :attribute باید عدد صحیح باشد.',
    'ip' => 'مقدار :attribute باید نشانی IP معتبر باشد.',
    'ipv4' => 'مقدار :attribute باید نشانی IPv4 معتبر باشد.',
    'ipv6' => 'مقدار :attribute باید نشانی IPv6 معتبر باشد.',
    'json' => 'مقدار :attribute باید رشته‌ی JSON معتبر باشد.',
    'lt' => ['numeric' => 'مقدار فیلد :attribute باید کوچک‌تر از :value باشد.', 'file' => 'حجم فایل :attribute باید کوچک‌تر از :value کیلوبایت باشد.', 'string' => 'طول فیلد :attribute باید کمتر از :value نویسه باشد.', 'array' => 'تعداد موارد فیلد :attribute باید کمتر از :value باشد.'],
    'lte' => ['numeric' => 'مقدار فیلد :attribute باید کوچک‌تر یا برابر :value باشد.', 'file' => 'حجم فایل :attribute باید کوچک‌تر یا برابر :value کیلوبایت باشد.', 'string' => 'طول فیلد :attribute باید کمتر یا برابر :value نویسه باشد.', 'array' => 'تعداد موارد فیلد :attribute باید کمتر یا برابر :value باشد.'],
    'max' => ['numeric' => 'مقدار فیلد :attribute نباید بیشتر از :max باشد.', 'file' => 'حجم فایل :attribute نباید بیشتر از :max کیلوبایت باشد.', 'string' => 'طول فیلد :attribute نباید بیشتر از :max نویسه باشد.', 'array' => 'تعداد موارد فیلد :attribute نباید بیشتر از :max باشد.'],
    'mimes' => 'نوع فایل :attribute باید یکی از این‌ها باشد: :values.',
    'mimetypes' => 'نوع فایل :attribute باید یکی از این‌ها باشد: :values.',
    'min' => ['numeric' => 'مقدار فیلد :attribute نباید کمتر از :min باشد.', 'file' => 'حجم فایل :attribute نباید کمتر از :min کیلوبایت باشد.', 'string' => 'طول فیلد :attribute نباید کمتر از :min نویسه باشد.', 'array' => 'تعداد موارد فیلد :attribute نباید کمتر از :min باشد.'],
    'multiple_of' => 'مقدار :attribute باید مضربی از :value باشد.',
    'not_in' => 'مقدار انتخابی :attribute معتبر نیست.',
    'not_regex' => 'قالب :attribute معتبر نیست.',
    'numeric' => 'مقدار :attribute باید عدد باشد.',
    'password' => 'گذرواژه نادرست است.',
    'present' => 'فیلد :attribute باید موجود باشد.',
    'prohibited' => 'فیلد :attribute باید خالی باشد.',
    'prohibited_if' => 'فیلد :attribute وقتی :other برابر :value است باید خالی باشد.',
    'prohibited_unless' => 'فیلد :attribute مگر وقتی :other یکی از :values است باید خالی باشد.',
    'regex' => 'قالب :attribute معتبر نیست.',
    'required' => 'فیلد :attribute لازم است.',
    'required_if' => 'فیلد :attribute وقتی :other برابر :value است لازم است.',
    'required_unless' => 'فیلد :attribute مگر وقتی :other یکی از :values است لازم است.',
    'required_with' => 'فیلد :attribute وقتی :values موجود است لازم است.',
    'required_with_all' => 'فیلد :attribute وقتی :values موجود است لازم است.',
    'required_without' => 'فیلد :attribute وقتی :values موجود نیست لازم است.',
    'required_without_all' => 'فیلد :attribute وقتی هیچ‌کدام از :values موجود نیست لازم است.',
    'same' => 'مقدار فیلد :attribute باید با :other یکی باشد.',
    'size' => ['numeric' => 'مقدار فیلد :attribute باید :size باشد.', 'file' => 'حجم فایل :attribute باید :size کیلوبایت باشد.', 'string' => 'طول فیلد :attribute باید :size نویسه باشد.', 'array' => 'تعداد موارد فیلد :attribute باید :size باشد.'],
    'starts_with' => 'مقدار :attribute باید با یکی از این‌ها شروع شود: :values.',
    'string' => 'مقدار :attribute باید متن باشد.',
    'timezone' => 'مقدار :attribute باید منطقه‌ی زمانی معتبر باشد.',
    'unique' => 'این :attribute قبلاً ثبت شده است.',
    'uploaded' => 'بارگذاری فیلد :attribute انجام نشد.',
    'url' => 'قالب :attribute معتبر نیست.',
    'uuid' => 'مقدار :attribute باید یک UUID معتبر باشد.',
    'custom' => [
        'attribute-name' => ['rule-name' => 'custom-message'],
    ],
];
```

`lang/fa/auth.php`:

```php
<?php

return [
    'failed' => 'این اطلاعات با حساب کاربری موجود نمی‌خواند.',
    'password' => 'گذرواژه‌ی واردشده نادرست است.',
    'throttle' => 'تلاش‌های ورود بیش از حد بود. :seconds ثانیه‌ی دیگر دوباره امتحان کنید.',
];
```

`lang/fa/passwords.php`:

```php
<?php

return [
    'reset' => 'گذرواژه‌ی شما بازنشانی شد.',
    'sent' => 'لینک بازنشانی گذرواژه برای شما فرستاده شد.',
    'throttled' => 'چند لحظه صبر کنید و دوباره امتحان کنید.',
    'token' => 'نشانه‌ی بازنشانی گذرواژه معتبر نیست.',
    'user' => 'کاربری با این نشانی رایانامه پیدا نشد.',
];
```

`lang/fa/pagination.php`:

```php
<?php

return [
    'previous' => '&laquo; پیشین',
    'next' => 'بعدی &raquo;',
];
```

همچنین در `config/app.php` مقدار پیش‌فرض locale را فارسی کنید تا پنل مدیریت و پیام‌های خارج از مسیرهای دوزبانه هم فارسی بمانند:

```php
    'locale' => env('APP_LOCALE', 'fa'),
    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'fa'),
```

و در `.env.example` اگر `APP_LOCALE`/`APP_FALLBACK_LOCALE` هستند، مقدار پیشنهادی را `fa` بگذارید.

**تست کوچک** (در `tests/Feature/` فایل `LangFaTest.php` یا داخل تست موجود):

```php
public function test_validation_messages_are_persian(): void
{
    $this->app->setLocale('fa');
    $this->assertSame('فیلد نام لازم است.', trans('validation.required', ['attribute' => 'نام']));
}
```


# بخش ۵ — رفع باگ‌های فرانت‌اند (React / Inertia)

## ۵-۱) کانونیکال صفحه‌ی آرشیو و چندرسانه‌ای، پارامترهای `?date` و `?type` را می‌اندازد (سئو)

**فایل:** `app/Http/Controllers/Site/ListingController.php` — متد `addMeta()` (حدود خط ۱۰۰).

**مشکل:** کانونیکال فقط از مسیر ساخته می‌شود؛ پس همه‌ی روزهای آرشیو (`/archive?date=…`) و همه‌ی فیلترهای چندرسانه‌ای (`/multimedia?type=podcast`) خودشان را «کپیِ» آدرس بدون فیلتر اعلام می‌کنند و گوگل آن‌ها را از فهرست حذف می‌کند.

**رفع:** داخل `addMeta`، قبل از `$this->meta->set($meta)` این بلوک را اضافه کنید (و دقت کنید برای آرشیوِ بدون آیتم، `noindex` فعلی سر جایش بماند و کانونیکال هم با آن بماند):

```php
        // آرشیو و چندرسانه‌ای با ?date و ?type آدرس یکتای خودشان را دارند؛ کانونیکال باید همان آدرس کامل باشد
        // وگرنه گوگل همه‌ی روزهای آرشیو و فیلترهای چندرسانه‌ای را روی یک URL جمع می‌کند و از فهرست حذف می‌شوند.
        if (in_array($kind, ['archive', 'multimedia'], true)) {
            $params = [];
            foreach (['date', 'type', 'page'] as $name) {
                $value = request()->query($name);
                if (is_string($value) && $value !== '') {
                    $params[$name] = $value;
                }
            }
            $meta['canonical'] = url(request()->path().($params === [] ? '' : '?'.http_build_query($params)));
        }
```

(ساختار `addMeta` را طوری بچینید که `$meta` برای آرشیو/چندرسانه‌ای حتی وقتی خالی است هم `set` شود؛ الان شرط `if ($meta !== [])` باعث می‌شود آرشیوِ دارای آیتم کانونیکال نگیرد — این شرط را به `if ($meta !== [] || $kind === 'archive' || $kind === 'multimedia')` تغییر دهید.)

## ۵-۲) منوی موبایل بعد از جابه‌جایی صفحه باز می‌ماند

**فایل:** `resources/js/components/site/main-nav.tsx`.

**رفع:** `useEffect` را import کنید و بعد از تعریف stateها (و **قبل از** `if (items.length === 0) return null;` — قاعده‌ی hooks) اضافه کنید:

```tsx
    // جابه‌جایی صفحه (کلیک روی آیتم منو یا جستجو) منوی باز موبایل را می‌بندد؛ وگرنه روی صفحه‌ی تازه هم باز می‌ماند
    useEffect(() => {
        setOpen(false);
        setOpenSub(null);
    }, [page.url]);
```

## ۵-۳) پنل جستجوی هدر بعد از ناوبری باز می‌ماند

**فایل:** `resources/js/components/site/site-header.tsx` — بعد از `const [searchOpen, setSearchOpen] = useState(false);`:

```tsx
    // بعد از رفتن به صفحه‌ی نتیجه‌ی جستجو، پنل جستجو بسته شود
    useEffect(() => {
        setSearchOpen(false);
    }, [page.url]);
```

(`page` و `useEffect` باید از قبل موجود باشند؛ در صورت نیاز importها را کامل کنید.)

## ۵-۴) کلید تغییر زبان همیشه به خانه می‌رود، نه به معادل همان صفحه

**فایل:** `resources/js/components/site/site-header.tsx` — خطوط حدود ۱۳۸-۱۴۶.

**مشکل:** `href={locale === 'fa' ? '/en' : '/'}` خواننده‌ی انگلیسی را از داخل خبر به خانه می‌اندازد؛ در حالی که سایت خودش `seo.alternates` (همان hreflangها) را دارد.

**رفع:**

```tsx
    const { seo } = usePage().props;
    // آدرس معادل همان صفحه در زبان دیگر (همان چیزی که hreflang می‌گوید)؛ اگر نبود خانه‌ی آن زبان
    const switchHref = locale === 'fa' ? (seo?.alternates?.en ?? '/en') : (seo?.alternates?.fa ?? '/');
```

و `href={switchHref}`.

## ۵-۵) نسخه‌ی انگلیسی، لینک عضویت به مسیرهای فارسی می‌دهد (۴۰۴)

**فایل‌ها:** `resources/js/components/site/site-header.tsx` (خطوط ~۱۰۰-۱۱۲) و `app/Services/Site/SiteShell.php` (`itemUrl`).

**رفع (دو تکه):**

- در هدر: ابزارهای عضویت (ورود، پروفایل، ذخیره‌ها) فقط در نسخه‌ی فارسی رندر شوند؛ مسیرهای عضو فقط بدون پیشوند تعریف شده‌اند و در نسخه‌ی انگلیسی ۴۰۴ می‌دهند:

```tsx
    {/* مسیرهای عضویت فقط در نسخه‌ی فارسی وجود دارند؛ در نسخه‌ی انگلیسی نمایش نمی‌دهیم تا لینک ۴۰۴ نباشد */}
    {locale === 'fa' && (
        <div className="s-member">
            {/* محتوای فعلی همان بلوک */}
        </div>
    )}
```

- در `SiteShell::itemUrl`: آدرس داخلیِ عضویت را زیر پیشوند `/en` نبرید:

```php
            // آدرس خارجی دست‌نخوش می‌ماند؛ آدرس داخلی در نسخه‌ی انگلیسی زیر /en می‌رود
            if (! str_starts_with($url, '/')) {
                return $url;
            }

            // مسیرهای عضو فقط در نسخه‌ی فارسی route دارند؛ پیشوند /en آنها را ۴۰۴ می‌کرد
            if (in_array($url, ['/login', '/register', '/profile', '/saved'], true)) {
                return $url;
            }

            return ($this->prefix($locale).($url === '/' ? '' : $url)) ?: '/';
```

## ۵-۶) دکمه‌ی «همه اخبار» خانه، به صفحه‌ی جستجوی خالی می‌رود

**فایل:** `resources/js/pages/site/home.tsx` — حدود خط ۱۰۸.

**رفع:** مقصد را آرشیو کنید (پر از محتوا و موجود):

```tsx
<FrameHeading title={t('home.latest')} href={`${prefix}/archive`} more={t('home.all_news')} />
```

## ۵-۷) درصد آرا در نظرسنجی فارسی، با رقم لاتین است

**فایل:** `app/Services/Site/ArticlePageData.php` — داخل `map` گزینه‌های نظرسنجی (حدود خط ۲۹۸).

**رفع:** سمت سرور با همان قاعده‌ی `total` فارسی‌سازی کنید:

```php
                    'percent' => $showResults
                        ? ($total > 0
                            ? ($locale === 'fa' ? PersianFormat::number(round($votes / $total * 100)) : (string) round($votes / $total * 100))
                            : ($locale === 'fa' ? PersianFormat::number(0) : '0'))
                        : null,
```

(کامپوننت `poll-box.tsx` همین رشته را چاپ می‌کند؛ تغییری لازم ندارد.)

## ۵-۸) خطای اعتبارسنجی «نام» در فرم نظر هرگز نمایش داده نمی‌شود

**فایل:** `resources/js/components/site/comments-section.tsx` — حول ورودی نام (حدود خط ۹۸).

**رفع:** دقیقاً الگوی فیلد ایمیل را برای نام هم بدهید: زیر ورودی نام پاراگراف خطا اضافه کنید و `aria-invalid` را ست کنید:

```tsx
    <input
        /* props فعلی */
        aria-invalid={form.errors.name ? true : undefined}
    />
    {form.errors.name ? <p className="s-field-error" role="alert">{form.errors.name}</p> : null}
```

(نام کلاس خطا را همان‌چیزی بگذارید که فیلد ایمیل دارد تا یکدست بماند.)

## ۵-۹) جستجوی یک‌نویسه‌ای پیام اشتباه می‌دهد («خبری پیدا نشد» به‌جای «حداقل دو نویسه»)

**فایل:** `resources/js/pages/site/listing.tsx` — شرط پیام راهنما حدود خط ۱۰۹.

**رفع:**

```tsx
    {/* ورودی خیلی کوتاه هم همان پیام «حداقل دو نویسه» را بگیرد؛ وگرنه «خبری پیدا نشد» گمراه‌کننده است */}
    {!query || query.trim().length < 2 ? (
        /* همان پیام فعلی «عبارت جستجو را وارد کنید (حداقل دو نویسه)» */
    ) : (
        /* حالت فعلی «خبری پیدا نشد» */
    )}
```

## ۵-۱۰) تقویم آرشیو شمسی، ۳۰ اسفندِ سال غیرکبیسه را هم پیشنهاد می‌دهد (سکوت و پرش به امروز)

**فایل‌ها:** `app/Services/Site/ListingPageData.php` و `resources/js/components/site/archive-picker.tsx`.

**رفع سمت سرور:** به آرایه‌ی `archive` در متد `archive()` این کلید را اضافه کنید:

```php
                // سال کبیسه‌ی شمسی: تنها راه مطمئن، ساخت همان تاریخ در کتابخانه است؛ نامعتبر یعنی کبیسه نیست
                'leap_year' => ! $gregorian && $this->jalaliIsLeap($jalali->getYear()),
```

و این متد خصوصی را به کلاس اضافه کنید:

```php
    /** آیا سال شمسی کبیسه است؟ (اسفندِ سال کبیسه ۳۰ روز دارد، غیرکبیسه ۲۹) */
    private function jalaliIsLeap(int $year): bool
    {
        try {
            new Jalalian($year, 12, 30);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
```

**رفع سمت فرانت** (`archive-picker.tsx`، جایی که `daysInMonth` حساب می‌شود):

```tsx
    // شمسی: ۶ ماه اول ۳۱ روز و ماه‌های ۷ تا ۱۱ سی روز؛ اسفند فقط در سال کبیسه ۳۰ روز است
    const daysInMonth =
        archive.calendar === 'gregorian'
            ? new Date(year, month, 0).getDate()
            : month === 12
              ? (archive.leap_year ? 30 : 29)
              : month <= 6
                ? 31
                : 30;
```

و در prop type تازه‌ی `leap_year?: boolean` را هم به آرشیو اضافه کنید.

---

# بخش ۶ — ترتیب اجرا، تست و انتشار

## ۶-۱) ترتیب پیشنهادی اعمال (برای کوچک ماندن مرت‌ب‌های تغییر)

1. بخش ۱ (فایل جدید + کنترلر + صفحه + config) → تست بخش ۱-۹.
2. بخش ۲ (تب بازگردانی + اکشن‌های افزودن پشتیبان + job) → تست‌های بخش ۲-۴.
3. بخش ۳ (شش رفعِ پنل).
4. بخش ۴ (شش رفعِ بک‌اند + فایل‌های `lang/fa`).
5. بخش ۵ (ده رفعِ فرانت) → بعد از آن `npm run build` و `npm run build:ssr` باید بدون خطا کامل شود.
6. بخش ۶-۲: تست‌های رگرسیون و ci:check.

## ۶-۲) تست‌های رگرسیون لازم (علاوه بر تست‌های بخش‌های ۱ و ۲)

- **بخش ۴-۱**: تستی در `tests/Feature/Redirects/` (الگوی تست‌های موجود) — خبر منتشرشده با نامک fa و en متفاوت؛ فقط نامک en را عوض کنید و تأیید کنید ردیف ریدایرکت از `/en/news/{id}/{old}` به `/en/news/{id}/{new}` ساخته شده و ردیف fa دست‌نخورده است.
- **بخش ۴-۲/۴-۳**: در تست موجود `SiteShell` یا ساخت تست تازه — دسته با والدِ غیرفعال: خبر فوری و لینک منو نباید بیاید.
- **بخش ۴-۵**: قابلیت `newsletter` خاموش → `SitemapBuilder::pages()` نباید شامل `/newsletter` باشد.
- **بخش ۵-۱**: صفحه‌ی `/archive?date=1404-08-12` باید کانونیکال کامل با پارامتر برگرداند (الگوی `tests/Feature/Seo/PageMetaTest.php`).

## ۶-۳) پیش از commit

```bash
composer ci:check      # pint + larastan + کل تست‌ها (فقط اگر سبز بود commit)
npm run build && npm run build:ssr   # رگرسیون فرانت و SSR
```

## ۶-۴) commit و push (اجازه‌ی صریح مالک پروژه داده شده)

- پیام پیشنهادی commit (فارسی، مطابق سبک مخزن):

```text
بازگردانی پایدار پشتیبان: دانلود ضد ۵۰۲ با استریم و Range، تب بازگردانی با افزودن پشتیبان بیرونی، و رفع ۲۳ باگ پنل/بک‌اند/فرانت
```

- بعد از push: `gh run list` و بررسی سبز شدن GitHub Actions؛ قرمز را رفع کنید.
- در پایان به مالک بگویید روی سیستم محلی `git pull` کند.

## ۶-۵) کارهای دستی سرور (خود مالک، بعد از deploy طبق deploy.sh)

1. (اختیاری، توصیه‌شده) nginx block بخش ۱-۷ + `BACKUP_XACCEL_PREFIX=/protected-backups` در `.env` سرور + reload nginx.
2. اگر باز هم ۵۰۲ شد: بخش ۱-۸ (چک‌لیست عیب‌یابی) به‌ترتیب.
3. چک‌لیست پنل بعد از استقرار:
   - پنل ← سیستم ← پشتیبان‌گیری ← تب «بازگردانی»: دو دکمه‌ی «افزودن پشتیبان از فایل» و «از مسیر سرور» بالا صفحه؛ ثبت یک فایل بیرونی و بازگردانی آزمایشی روی محیط تست.
   - دانلود یک تکه‌ی بزرگ: باید بدون ۵۰۲ و با امکان ادامه‌ی دانلود باشد.
   - تب «زمان‌بندی» و «مقصدها» مثل قبل کار می‌کنند.
   - فهرست اخبار: دکمه‌ی مدادی حالا صفحه‌ی ویرایش کامل را باز می‌کند.
   - فرم تماس/نظر با فیلد خالی: پیام فارسی می‌دهد.
   - منوی موبایل بعد از کلیک روی لینک، بسته می‌شود.
