# BACKUP-UPLOAD-FIX.md — رفع خطای آپلود پشتیبان از پنل (برای عامل GLM)

> تاریخ: ۲۰۲۶-۱۲-۲۰ — بازبینی مجدد کل فرابند بکاپ پس از اعمال تغییرات قبلی.
> مخاطب این سند: عامل GLM است که می‌تواند خودش فایل‌ها را ویرایش، تست اجرا، commit و push کند.

---

## پرامپت اجرایی (این را به GLM بدهید)

```text
فایل BACKUP-UPLOAD-FIX.md در ریشه‌ی پروژه را کامل بخوان. این سند، فهرست دقیق و تأییدشده‌ی تغییرات از مالک پروژه است.

کارها به ترتیب:
۱) بخش ۲ سند را کامل اعمال کن: آپلود پشتیبان در پنل را از مسیر Livewire FileUpload به «آپلود تکه‌به‌تکه» با کنترلر و روت و رابط جاوااسکریپت سند تبدیل کن؛ کدها را دقیقاً با محتوای بلوک‌های کد بساز/جایگزین کن.
۲) بخش ۳: پاک‌سازی‌های هم‌راستا (حذف config/livewire.php، حذف اکشن قدیمی FileUpload، اصلاح تست‌ها).
۳) بخش ۴: مستندات nginx/php در docs/deploy-notes.md را مطابق سند بازنویسی کن (بخش‌های ۵۲۰ مگابایتی قبلی حذف شود).
۴) بخش ۵: تست‌های جدید را بساز و کل suite تست را اجرا کن (php artisan test). همه سبز شود.
۵) «composer ci:check» اجرا شود؛ فقط اگر سبز بود ادامه بده.
۶) یک commit با پیام فارسی «آپلود تکه‌به‌تکه‌ی پشتیبان از رایانه؛ رفع وابستگی به سقف‌های سرور» و push به main — مالک پروژه صریحاً اجازه داده است.
۷) بعد از push، با gh نتیجه‌ی GitHub Actions را بررسی کن و قرمز را رفع کن.
۸) در پایان به من بگو: روی سیستمم «git pull» اجرا کنم و آیا باید کاری روی سرور انجام دهم (فقط اگر قبلاً بخش ۵۲۰ مگابایتی قبلی را اعمال کرده‌ام، طبق بخش ۴ پاک شود؛ در غیر این صورت هیچ کار سرور لازم نیست مگر client_max_body_size).

قوانین: کد جدید کامنت فارسی «چرایی» داشته باشد؛ سبک کد فعلی حفظ شود؛ هیچ migration و هیچ دستور پاک‌کننده‌ی داده اجرا نشود؛ فقط همین سند، بدون کار اضافه.
```

---

## بخش ۱ — علت دقیق خطای آپلود

خطای «خطا در زمان بارگذاری فایل» برای تکه‌های ۴۵۰ و ۱۲۹ مگابایتی از این می‌آید:

- فرم فعلی از `FileUpload` فیلمنت استفاده می‌کند که فایل را با **یک درخواست POST واحد** به `/livewire/upload-file` می‌فرستد. کل ۴۵۰ مگابایت باید یک‌جا از nginx و PHP عبور کند.
- سقف‌های پیش‌فرض این مسیر کوچک‌اند: nginx `client_max_body_size` (پیش‌فرض 1M)، PHP `upload_max_filesize` و `post_max_size`.
- کامیت قبلی (`رفع خطای آپلود فایل‌های بزرگ بکاپ`) فقط **مستندسازی** بود: گفته بود سقف‌ها تا ۵۲۰ مگابایت بالا برود. این راه شکننده است (یک POST غول‌پیکر با تایم‌اوت و فضای tmp) و در عمل هم هنوز شکست می‌خورد.
- راه‌حل درست: **آپلود تکه‌به‌تکه** — فایل در مرورگر به تکه‌های چند مگابایتی برش می‌خورد و پشت‌سرهم فرستاده می‌شود؛ هر درخواست کوچک است و از همه‌ی سقف‌های بزرگ می‌گذرد. این کار کاملاً در سطح برنامه انجام می‌شود و به php.ini کارگرِ ۵۰۰ مگابایتی نیازی ندارد.

بخش ۲ همین را می‌سازد: کنترلر دریافت تکه + رابط جاوااسکریپت در تب «بازگردانی» + ثبت خودکار با همان `BackupIngest`.

نتیجه‌ی بازبینی سایر اجزای فرابند بکاپ (همه سالم‌اند، دست نزنید): استریم دانلود و Range (`BackupDownloader`)، کنترل دسترسی دانلود، تب بازگردانی و تأیید کلمه‌ای، پشتیبان ایمنی و برگشت در خطا (`RestoreService`)، اعتبارسنجی تکه‌ها در `BackupIngest`، بنر «در حال اجرا» (`RestoreDatabaseJob`)، زمان‌بندی و مقصدهای بیرونی و نگهداری. تنها موردِ مشکل‌دار همین مسیر آپلود است.

---

## بخش ۲ — پیاده‌سازی آپلود تکه‌به‌تکه

### ۲-۱) فایل جدید: `app/Services/Backup/IncomingUploads.php`

```php
<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Storage;

/**
 * پاک‌سازی تکه‌های نیمه‌کاره‌ی آپلود از پوشه‌ی incoming دیسک بکاپ.
 * تکه‌ای که بیش از یک روز بی‌تغییر مانده یعنی آپلودش ناتمام مانده و دیگر ادامه پیدا نمی‌کند.
 */
class IncomingUploads
{
    public function prune(): int
    {
        $disk = Storage::disk(BackupCatalog::DISK);
        if (! $disk->exists('incoming')) {
            return 0;
        }

        $removed = 0;
        $cutoff = now()->subDay()->getTimestamp();

        foreach ($disk->files('incoming') as $file) {
            $base = basename($file);
            // فقط تکه‌های نیمه‌کاره و فایل در حال چسباندن؛ فایل‌های zip کاملِ ثبت‌نشده حذف نمی‌شوند
            $stale = preg_match('/\.part\d+$/', $base) === 1 || str_ends_with($base, '.assembling.tmp');
            if ($stale && $disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
                $removed++;
            }
        }

        return $removed;
    }
}
```

### ۲-۲) فایل جدید: `app/Http/Controllers/Admin/BackupChunkUploadController.php`

```php
<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\BackupManagement;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\IncomingUploads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * آپلود تکه‌به‌تکه‌ی فایل پشتیبان از رایانه.
 *
 * چرایی: مسیر قبلی (FileUpload لایووایر) کل تکه — چند صد مگابایت — را در «یک» درخواست می‌فرستاد
 * و به سقف‌های سرور (client_max_body_size، upload_max_filesize، post_max_size) گره خورده بود و
 * همیشه شکست می‌خورد. اینجا هر درخواست فقط چند مگابایت است و بدنه به‌صورت استریم روی دیسک
 * نوشته می‌شود؛ پس هیچ سقف ۵۰۰ مگابایتی لازم نیست، انتقال با خطای موقت هم ادامه پیدا می‌کند
 * و تکه‌ها با شماره ذخیره می‌شوند تا تکرار یک تکه خراب نشود.
 * هر دو مسیر فقط مدیر کل (canAccess) و با توکن CSRF فرم پنل باز می‌شوند.
 */
class BackupChunkUploadController
{
    /** نام مجاز فایل: بدون مسیرنما، فقط حرف انگلیسی/عدد/- _ . و پایان zip */
    private const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}\.zip$/i';

    /** سقف منطقی شمار تکه‌ها ضد خرابکاری */
    private const MAX_PARTS = 100000;

    /** دریافت یک تکه و نوشتنش با شماره‌اش در incoming */
    public function chunk(Request $request): JsonResponse
    {
        abort_unless(BackupManagement::canAccess(), 403);

        $name = (string) $request->query('file', '');
        abort_unless(preg_match(self::NAME_PATTERN, $name) === 1, 422, 'نام فایل مجاز نیست.');

        $index = (int) $request->query('index', -1);
        abort_unless($index >= 0 && $index <= self::MAX_PARTS, 422, 'شماره‌ی تکه نامعتبر است.');

        $disk = Storage::disk(BackupCatalog::DISK);
        $this->assertRunningTotal($disk, $name);

        $partPath = 'incoming/'.$name.'.part'.$index;
        $body = $request->getContent(true); // استریم خام؛ کل تکه در حافظه جمع نمی‌شود

        $ok = is_resource($body) ? $disk->writeStream($partPath, $body) : $disk->put($partPath, (string) $body);
        if (is_resource($body)) {
            fclose($body);
        }
        abort_unless($ok, 500, 'نوشتن تکه روی دیسک ممکن نشد.');

        // سقف حجم هر تکه (۱.۵ برابر پیکربندی)؛ تکه‌ی بزرگ‌تر یعنی سقف‌های سرور دور زده شده — همان‌جا پاک می‌شود
        $maxChunk = (int) ceil((float) config('ava-backup.upload_chunk_mb', 4) * 1024 * 1024 * 1.5);
        if ((int) $disk->size($partPath) > $maxChunk) {
            $disk->delete($partPath);
            abort(413, 'حجم هر تکه بیشتر از سقف پیکربندی است.');
        }

        return response()->json(['ok' => true, 'part' => $index]);
    }

    /** پایان فایل: همه‌ی تکه‌ها به‌ترتیب چسبانده می‌شوند و فایل نهایی zip در incoming می‌ماند تا ثبت شود */
    public function complete(Request $request): JsonResponse
    {
        abort_unless(BackupManagement::canAccess(), 403);

        $name = (string) $request->query('file', '');
        abort_unless(preg_match(self::NAME_PATTERN, $name) === 1, 422, 'نام فایل مجاز نیست.');

        $count = (int) $request->query('count', 0);
        abort_unless($count >= 1 && $count <= self::MAX_PARTS, 422, 'شمار تکه‌ها نامعتبر است.');

        $disk = Storage::disk(BackupCatalog::DISK);
        $prefix = 'incoming/'.$name.'.part';

        $parts = [];
        for ($i = 0; $i < $count; $i++) {
            abort_unless($disk->exists($prefix.$i), 422, 'تکه‌ی '.($i + 1).' نرسیده است؛ آپلود کامل نشده.');
            $parts[] = $prefix.$i;
        }

        // تکه‌ی بیرون از شمار اعلام‌شده نباید بماند (نتیجه‌ی تلاش ناتمام قبلی)
        foreach ($disk->files('incoming') as $file) {
            if (str_starts_with(basename($file), $name.'.part') && ! in_array($file, $parts, true)) {
                $disk->delete($file);
            }
        }

        // چسباندن با استریم تا فایل چند صد مگابایتی هرگز در حافظه ساخته نشود
        $disk->delete('incoming/'.$name.'.assembling.tmp');
        $out = fopen($disk->path('incoming/'.$name.'.assembling.tmp'), 'ab');
        abort_unless(is_resource($out), 500, 'ساخت فایل نهایی ممکن نشد.');

        try {
            foreach ($parts as $part) {
                $in = fopen($disk->path($part), 'rb');
                abort_unless(is_resource($in), 500, 'خواندن تکه ممکن نشد.');
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        } finally {
            fclose($out);
        }

        $size = (int) $disk->size('incoming/'.$name.'.assembling.tmp');
        $limit = (int) ((float) config('ava-backup.upload_max_mb', 512) * 1024 * 1024);
        abort_if($size > $limit, 413, 'حجم فایل آپلودشده از سقف پیکربندی گذشت.');

        $disk->move('incoming/'.$name.'.assembling.tmp', 'incoming/'.$name);
        foreach ($parts as $part) {
            $disk->delete($part);
        }

        app(IncomingUploads::class)->prune();

        activity('backups')
            ->causedBy(BackupManagement::canAccess() ? FilamentFacade::auth()->user() : null)
            ->event('backup_uploaded')
            ->withProperties(['file' => $name, 'size' => $size, 'parts' => $count])
            ->log('آپلود تکه‌به‌تکه‌ی پشتیبان از رایانه');

        return response()->json(['ok' => true, 'file' => 'incoming/'.$name, 'size' => $size]);
    }

    /** سقف مجموع تکه‌های همین فایل، تا نیمه‌کاره‌های بی‌پایان فضا را پر نکنند */
    private function assertRunningTotal($disk, string $name): void
    {
        $chunkBytes = (int) ceil((float) config('ava-backup.upload_chunk_mb', 4) * 1024 * 1024);
        $limit = (float) config('ava-backup.upload_max_mb', 512) * 1024 * 1024 + $chunkBytes;
        $total = 0;

        foreach ($disk->files('incoming') as $file) {
            if (str_starts_with(basename($file), $name.'.part')) {
                $total += (int) $disk->size($file);
            }
        }

        abort_if($total > $limit, 413, 'مجموع تکه‌های این فایل از سقف پیکربندی گذشت.');
    }
}
```

در بالای همین فایل این `use` ها لازم است (کنار بقیه):

```php
use Filament\Facades\Filament as FilamentFacade;
```

**نکته:** در `complete` لاگ activity را ساده‌تر هم می‌توان نوشت؛ اگر GLM دید `Filament::auth()` راحت‌تر است (بدون alias)، همان را با یک `use Filament\Facades\Filament;` بنویسد — این کنترلر با `BackupManagement` هم‌نام نمی‌شود چون فقط از کلاس صفحه با نام کامل استفاده شده.


### ۲-۳) روت‌ها در `app/Providers/Filament/AdminPanelProvider.php`

داخل همان `->routes(function (): void {...})` که الان `backups/download` در آن است، کنار آن این دو روت را اضافه کنید (و `use App\Http\Controllers\Admin\BackupChunkUploadController;` را به بالای فایل بیفزایید):

```php
                // آپلود تکه‌به‌تکه‌ی پشتیبان؛ دسترسی در خود کنترلر با canAccess سنجیده می‌شود (مثل دانلود)
                Route::post('backups/upload/chunk', [BackupChunkUploadController::class, 'chunk'])
                    ->middleware('throttle:600,1')
                    ->name('backups.uploadChunk');
                Route::post('backups/upload/complete', [BackupChunkUploadController::class, 'complete'])
                    ->middleware('throttle:60,1')
                    ->name('backups.uploadComplete');
```

(سقف ۶۰۰ درخواست در دقیقه برای تکه‌های ۴ مگابایتیِ یک فایل چند صد مگابایتی کافی است؛ اگر BACKUP_UPLOAD_CHUNK_MB را خیلی کوچک گذاشتید، این سقف را هم متناسب بالا ببرید.)

### ۲-۴) تغییرات `app/Filament/Pages/BackupManagement.php`

**الف) حذف‌ها:**
- متد `uploadBackupsAction()` کامل حذف شود (مسیر لایووایر).
- متد `pickIngestSource()` کامل حذف شود (منطقش داخل `registerUploadedBackups` بازنویسی شده).
- `use Filament\Forms\Components\FileUpload;` حذف شود.
- در `getHeaderActions()` فقط `ingestPathAction()` بماند.

**ب) اضافه‌ها** — این متدها به کلاس (کنار `ingestPathAction`):

```php
use App\Services\Backup\BackupCatalog; // از قبل هست
use RuntimeException;                 // از قبل هست
use ZipArchive;                        // از قبل هست
```

```php
    /**
     * ثبت پشتیبان‌های تازه‌آپلودشده (پس از پایان آپلود تکه‌به‌تکه در تب بازگردانی).
     * zipهای incoming بر اساس نام داخل manifest گروه می‌شوند؛ ثبت هر پشتیبان فقط با «تکه‌ی اول»
     * انجام می‌شود و همه‌ی تکه‌هایش باید کنارش باشند (BackupIngest خودش این را می‌سنجد).
     */
    public function registerUploadedBackups(): void
    {
        abort_unless(self::canAccess(), 403);

        $disk = Storage::disk(BackupCatalog::DISK);
        $zipFiles = array_values(array_filter(
            $disk->exists('incoming') ? $disk->files('incoming') : [],
            fn (string $file): bool => str_ends_with(strtolower($file), '.zip'),
        ));

        if ($zipFiles === []) {
            Notification::make()->warning()->title('فایل آپلودشده‌ای برای ثبت پیدا نشد')->send();

            return;
        }

        // گروه‌بندی بر اساس نام پشتیبان داخل فهرست (manifest)؛ برای پشتیبان چندتکه همه‌ی تکه‌ها یک گروه‌اند
        $groups = [];
        foreach ($zipFiles as $relative) {
            $manifest = $this->incomingManifest($disk->path($relative));
            $name = (string) ($manifest['name'] ?? '');
            if ($manifest === null || $name === '') {
                continue;
            }
            $groups[$name]['files'][] = $relative;
            $first = (string) (($manifest['parts'] ?? [])[0] ?? '');
            if ($first !== '' && basename($relative) === $first && ! isset($groups[$name]['first'])) {
                $groups[$name]['first'] = $disk->path($relative);
            }
        }

        if ($groups === []) {
            Notification::make()->danger()->title('هیچ فایل پشتیبان معتبری پیدا نشد')
                ->body('فایل‌های zip فهرست (manifest) ندارند؛ فقط خروجی خود پنل (تکه‌های ava-news-*) پذیرفته می‌شود.')->send();

            return;
        }

        foreach ($groups as $name => $group) {
            if (! isset($group['first'])) {
                Notification::make()->warning()->title('«'.$name.'» کامل آپلود نشده')
                    ->body('تکه‌ی اول این پشتیبان بین فایل‌های انتخاب‌شده نیست؛ همه‌ی تکه‌ها را با هم انتخاب کنید.')->send();

                continue;
            }

            try {
                app(BackupIngest::class)->register($group['first']);
            } catch (RuntimeException $exception) {
                Notification::make()->danger()->title('ثبت «'.$name.'» انجام نشد')->body($exception->getMessage())->send();

                continue;
            }

            // نسخه‌های موقتِ incoming بعد از ثبت به فهرست پشتیبان‌ها لازم نیست
            foreach ($group['files'] as $relative) {
                $disk->delete($relative);
            }

            activity('backups')->causedBy(Filament::auth()->user())->event('backup_ingested')
                ->withProperties(['backup' => $name, 'source' => 'upload'])->log('ثبت پشتیبان آپلودشده از رایانه');
            Notification::make()->success()->title('پشتیبان «'.$name.'» ثبت شد')
                ->body('اکنون در همین تب قابل بازگردانی است.')->send();
        }

        $this->dispatch('$refresh');
    }

    /** @return array<string, mixed>|null محتوای manifest یک zip در incoming */
    private function incomingManifest(string $path): ?array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }

        $json = $zip->getFromName('manifest.json');
        $zip->close();

        $manifest = is_string($json) ? json_decode($json, true) : null;

        return is_array($manifest) ? $manifest : null;
    }
```

### ۲-۵) نمای `resources/views/filament/admin/pages/backup-management.blade.php`

داخل تب بازگردانی (`div` با `data-restore-tab`) و **بالای** fieldset «پشتیبان‌های قابل بازگردانی» این جعبه را اضافه کنید:

```blade
            <div x-data="backupUploader" data-csrf="{{ csrf_token() }}" data-chunk-url="{{ route('filament.admin.backups.uploadChunk') }}" data-complete-url="{{ route('filament.admin.backups.uploadComplete') }}" data-chunk-bytes="{{ (int) (config('ava-backup.upload_chunk_mb', 4) * 1024 * 1024) }}" style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;" data-upload-box>
                <strong>افزودن پشتیبان از رایانه (آپلود تکه‌به‌تکه)</strong>
                <p style="font-size:.85rem;opacity:.8;margin:.25rem 0;">
                    فایل zip پشتیبان یا همه‌ی تکه‌های آن (part01 تا آخر) را با هم انتخاب کنید. فایل در درخواست‌های کوچک فرستاده می‌شود و به سقف آپلود سرور گره نخورده است؛ پیشرفت زیر هر فایل دیده می‌شود و پس از پایان، پشتیبان خودکار در فهرستِ پایین ثبت می‌شود. برای فایل‌هایی که از قبل روی خودِ سرورند، از «افزودن پشتیبان از مسیر سرور» (بالای صفحه) استفاده کنید.
                </p>
                <input type="file" multiple accept=".zip,application/zip,application/x-zip-compressed" x-on:change="pick($event)" style="max-width:100%;" data-file-input>
                <div style="display:grid;gap:.5rem;margin-top:.5rem;">
                    <template x-for="item in files" :key="item.name">
                        <div>
                            <div style="display:flex;justify-content:space-between;gap:.5rem;font-size:.85rem;">
                                <span dir="ltr" x-text="item.name"></span>
                                <span x-text="item.status"></span>
                            </div>
                            <div style="height:.4rem;background:rgba(128,128,128,.2);border-radius:1rem;overflow:hidden;">
                                <div style="height:100%;background:#f27420;transition:width .2s;" :style="'width:' + progress(item) + '%'"></div>
                            </div>
                            <div style="font-size:.75rem;color:#dc2626;" x-show="item.error" x-text="item.error"></div>
                        </div>
                    </template>
                </div>
                <div style="margin-top:.5rem;display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;">
                    <button type="button" x-on:click="upload()" :disabled="busy || files.length === 0" style="background:#f27420;color:#fff;border:0;border-radius:.375rem;padding:.4rem 1rem;cursor:pointer;">آپلود و ثبت پشتیبان</button>
                    <span style="font-size:.85rem;" x-show="message" x-text="message"></span>
                    <span style="font-size:.85rem;color:#dc2626;" x-show="error" x-text="error"></span>
                </div>
            </div>
```

و در **انتهای همان فایل** (بعد از همه‌ی محتوا، قبل از بسته شدن `</x-filament-panels::page>`) این بلوک اسکریپت:

```blade
@script
<script>
    // آپلود تکه‌به‌تکه: هر فایل به تکه‌های چند مگابایتی برش می‌خورد و پشت‌سرهم فرستاده می‌شود؛
    // تکه‌ی خراب دو بار دوباره تلاش می‌شود و پس از پایان همه‌ی فایل‌ها، ثبت با متد Livewire انجام می‌گیرد.
    Alpine.data('backupUploader', () => ({
        files: [],
        busy: false,
        message: '',
        error: '',
        csrf: '',
        chunkUrl: '',
        completeUrl: '',
        chunkSize: 4 * 1024 * 1024,

        init() {
            const root = this.$root;
            this.csrf = root.dataset.csrf;
            this.chunkUrl = root.dataset.chunkUrl;
            this.completeUrl = root.dataset.completeUrl;
            this.chunkSize = parseInt(root.dataset.chunkBytes, 10) || this.chunkSize;
        },

        pick(event) {
            this.error = '';
            this.message = '';
            this.files = Array.from(event.target.files || []).map((file) => ({
                file,
                name: file.name,
                size: file.size,
                sent: 0,
                status: 'در انتظار',
                error: '',
            }));
        },

        async upload() {
            if (this.busy || this.files.length === 0) {
                return;
            }
            for (const item of this.files) {
                if (!/^[A-Za-z0-9][A-Za-z0-9._-]*\.zip$/i.test(item.name)) {
                    this.error = 'نام فایل فقط باید حرف انگلیسی/عدد/- _ . باشد و با .zip تمام شود: ' + item.name;

                    return;
                }
            }

            this.busy = true;
            try {
                for (const item of this.files) {
                    await this.uploadOne(item);
                }
                this.message = 'آپلود کامل شد؛ در حال ثبت پشتیبان در فهرست…';
                await this.$wire.registerUploadedBackups();
                this.files = [];
                this.message = '';
            } catch (e) {
                this.error = e && e.message ? e.message : 'آپلود ناموفق بود؛ دوباره تلاش کنید.';
            } finally {
                this.busy = false;
            }
        },

        async uploadOne(item) {
            const total = Math.max(1, Math.ceil(item.size / this.chunkSize));
            for (let index = 0; index < total; index++) {
                const slice = item.file.slice(index * this.chunkSize, (index + 1) * this.chunkSize);
                await this.postChunk(item, index, slice);
                item.sent = Math.min(item.size, (index + 1) * this.chunkSize);
            }
            await this.finish(item, total);
            item.status = 'تمام شد';
        },

        async postChunk(item, index, slice) {
            const retries = 2;
            for (let attempt = 1; attempt <= retries; attempt++) {
                try {
                    const response = await fetch(this.chunkUrl + '?file=' + encodeURIComponent(item.name) + '&index=' + index, {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': this.csrf, 'Content-Type': 'application/octet-stream' },
                        body: slice,
                    });
                    if (response.ok) {
                        return;
                    }
                    throw new Error('پاسخ سرور برای تکه‌ی ' + (index + 1) + ' فایل ' + item.name + ': ' + response.status);
                } catch (e) {
                    if (attempt === retries) {
                        item.error = e.message;
                        item.status = 'ناموفق';
                        throw e;
                    }
                    await new Promise((resolve) => setTimeout(resolve, 1000 * attempt));
                }
            }
        },

        async finish(item, total) {
            const response = await fetch(this.completeUrl + '?file=' + encodeURIComponent(item.name) + '&count=' + total, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': this.csrf },
            });
            if (! response.ok) {
                item.status = 'ناموفق';
                throw new Error('پایان‌دادن به فایل «' + item.name + '» ناموفق بود (خطای ' + response.status + ')');
            }
        },

        progress(item) {
            return item.size === 0 ? 100 : Math.min(100, Math.round((item.sent / item.size) * 100));
        },
    }))
</script>
@endscript
```

**نکته‌ی فنی مهم:** اگر نسخه‌ی لایووایرِ پروژه از `@script/@endscript` پشتیبانی می‌کند (لایووایر ۳+ پشتیبانی می‌کند) همین شکل درست است؛ `$wire` داخل `@script` به همین کامپوننت اشاره دارد. اگر در تست واقعی دکمه کار نکرد، جایگزین: به‌جای `@script` از `<script>` معمولی با `document.addEventListener('alpine:init', () => Alpine.data(...))` استفاده شود و فراخوانی ثبت به `((window.Livewire) && ...)` سپرده شود — ولی اول همین شکل استاندارد را امتحان کنید.

### ۲-۶) تنظیمات در `config/ava-backup.php` و `.env.example`

کنار `upload_max_mb` این کلید را اضافه کنید:

```php
    // حجم هر تکه در آپلود تکه‌به‌تکه از رایانه (مگابایت). سقف‌های سرور باید از این مقدار بزرگ‌تر باشند:
    // nginx client_max_body_size و php post_max_size. اگر nginx قابل تغییر نیست: BACKUP_UPLOAD_CHUNK_MB=0.5
    'upload_chunk_mb' => (float) env('BACKUP_UPLOAD_CHUNK_MB', 4),
```

در `.env.example` زیر بلاک بکاپ:

```dotenv
# حجم هر تکه در آپلود تکه‌به‌تکه بکاپ از پنل (مگابایت)؛ باید کوچک‌تر از client_max_body_size و post_max_size باشد
BACKUP_UPLOAD_CHUNK_MB=4
```

---

## بخش ۳ — پاک‌سازی‌های هم‌راستا

1. **حذف `config/livewire.php`** (فقط برای مسیر آپلود قبلی ساخته شده بود و سقف ۵۱۲ مگابایتی را روی «همه‌ی» آپلودهای لایووایر باز گذاشته بود). با حذفش، پیش‌فرض امن لایووایر (۱۲ مگابایت) برمی‌گردد؛ آپلود رسانه‌های پنل تصاویر چند مگابایتی است و مشکلی نمی‌گیرد. آپلود بکاپ دیگر از لایووایر نمی‌گذرد.
2. **اصلاح تست `tests/Feature/Admin/System/BackupManagementTest.php`**: تسته‌ای که `FileUploadConfiguration::rules()` و `maxUploadTime()` را asserts می‌کند (حدود خط ۱۸۵-۱۹۰) حذف شود — دیگر معنا ندارد.
3. اگر در `docs/progress.md` ثبت پیشرفت لازم است، یک خط برای این کار اضافه شود (قانون CLAUDE.md).

---

## بخش ۴ — مستندات سرور در `docs/deploy-notes.md`

**کل بخش «آپلود تکه‌های بزرگ بکاپ از پنل» که کامیت قبلی اضافه کرده، حذف شود** (بلوک nginx با `client_max_body_size 520m` برای `/livewire/upload-file` و فایل ini با `upload_max_filesize = 512M`) — دیگر لازم نیست و سطح حمله را بزرگ می‌کند. اگر روی سرور واقعاً اعمال شده، همان‌جا هم پاک شود و php-fpm/nginx reload شود.

به‌جای آن این بخش:

```markdown
## آپلود تکه‌های بکاپ از پنل (تکه‌به‌تکه)

آپلود بکاپ از رایانه در تب «بازگردانی» پنل، فایل را در درخواست‌های کوچک (پیش‌فرض ۴ مگابایت) می‌فرستد؛
پس نیازی به سقف‌های ۵۰۰ مگابایتی PHP نیست. فقط این سقف‌ها باید از حجم «هر تکه» بزرگ‌تر باشند:

1. در nginx داخل `server`: `client_max_body_size 20m;` — اگر نباشد، پیش‌فرضِ 1M تکه‌ی ۴ مگابایتی را با خطای 413 رد می‌کند و پنل پیام «پاسخ سرور 413» می‌دهد.
2. PHP: `post_max_size` پیش‌فرض (8M) از ۴ مگابایت بزرگ‌تر است؛ تغییری لازم نیست و فایل ini اضافه‌ی قبلی (سقف ۵۱۲M) حذف شود.
3. اگر nginx قابل تغییر نیست: در `.env` سرور `BACKUP_UPLOAD_CHUNK_MB=0.5` تا هر تکه زیر سقف پیش‌فرض 1M بماند (کندتر ولی بدون تغییر سرور).
4. پوشه‌ی موقت تکه‌ها `storage/app/backups/incoming/` است؛ تکه‌های نیمه‌کاره‌ی قدیمی‌تر از یک روز خودکار پاک می‌شوند.
```

---

## بخش ۵ — تست‌های جدید

### ۵-۱) فایل جدید `tests/Feature/Backup/BackupChunkUploadTest.php`

الگوی setUp از `BackupPanelAndRestoreServiceTest.php` بگیرد (`InteractsWithAdminPanel` + `Storage::fake(BackupCatalog::DISK)` + ورود به‌عنوان مدیر کل با همان راهی که بقیه‌ی تست‌های پنل استفاده می‌کنند). چون اینها درخواست POST مستقیم‌اند، CSRF با `$this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);` در setUp غیرفعال می‌شود (مثل تست‌های دیگر پروژه اگر مشابه دارند). تست‌ها:

```php
public function test_guest_and_non_admin_are_rejected(): void
{
    $url = route('filament.admin.backups.uploadChunk', ['file' => 'a.zip', 'index' => 0]);
    $this->post($url, 'data', ['Content-Type' => 'application/octet-stream'])->assertForbidden();
}

public function test_invalid_file_name_is_rejected(): void
{
    $admin = $this->adminUser(); // همان سازنده‌ی مدیر کل trait
    $this->actingAs($admin)
        ->post(route('filament.admin.backups.uploadChunk', ['file' => '..%2F..%2Fenv', 'index' => 0]), 'x', ['Content-Type' => 'application/octet-stream'])
        ->assertForbidden(); // 403/422 — مهم این است که خارج از incoming چیزی نوشته نشود
    Storage::disk(BackupCatalog::DISK)->assertDirectoryEmpty('incoming');
}

public function test_chunks_are_assembled_in_order_and_part_files_are_removed(): void
{
    $admin = $this->adminUser();
    $name = 'ava-news-full-test.zip';

    $this->actingAs($admin)->post(route('filament.admin.backups.uploadChunk', ['file' => $name, 'index' => 0]), 'AAAA', ['Content-Type' => 'application/octet-stream'])->assertOk();
    $this->actingAs($admin)->post(route('filament.admin.backups.uploadChunk', ['file' => $name, 'index' => 1]), 'BBBB', ['Content-Type' => 'application/octet-stream'])->assertOk();

    $this->actingAs($admin)->post(route('filament.admin.backups.uploadComplete', ['file' => $name, 'count' => 2]))->assertOk();

    Storage::disk(BackupCatalog::DISK)->assertExists('incoming/'.$name);
    $this->assertSame('AAAABBBB', Storage::disk(BackupCatalog::DISK)->get('incoming/'.$name));
    Storage::disk(BackupCatalog::DISK)->assertMissing('incoming/'.$name.'.part0');
    Storage::disk(BackupCatalog::DISK)->assertMissing('incoming/'.$name.'.part1');
}

public function test_complete_fails_when_a_chunk_is_missing(): void
{
    $admin = $this->adminUser();
    $name = 'ava-news-full-test.zip';
    $this->actingAs($admin)->post(route('filament.admin.backups.uploadChunk', ['file' => $name, 'index' => 0]), 'AAAA', ['Content-Type' => 'application/octet-stream'])->assertOk();

    $this->actingAs($admin)->post(route('filament.admin.backups.uploadComplete', ['file' => $name, 'count' => 2]))->assertStatus(422);
    Storage::disk(BackupCatalog::DISK)->assertMissing('incoming/'.$name);
}
```

(اگر ارسال بدنه‌ی خام در تست با `post($url, 'AAAA', ...)` خطا داد، از `$this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], 'AAAA')` استفاده شود.)

### ۵-۲) تست ثبت پس از آپلود — به `BackupManagementTest.php` اضافه شود:

```php
public function test_uploaded_backup_registers_into_the_catalog_and_incoming_is_cleaned(): void
{
    $name = app(SiteBackupBuilder::class)->build('db');
    $disk = Storage::disk(BackupCatalog::DISK);
    // کپی zipِ ساخته‌شده به incoming، مثل وقتی که کاربر آن را آپلود کرده
    $disk->copy(BackupCatalog::DIRECTORY.'/'.$name.'.zip', 'incoming/'.$name.'.zip');
    // از فهرست حذف می‌کنیم تا «ثبت» واقعاً آزموده شود
    $disk->delete(BackupCatalog::DIRECTORY.'/'.$name.'.zip');
    $disk->delete(BackupCatalog::DIRECTORY.'/'.$name.'.meta.json');
    $disk->delete(BackupCatalog::DIRECTORY.'/'.$name.'.manifest.json');

    Livewire::test(BackupManagement::class)
        ->call('registerUploadedBackups')
        ->assertNotified();

    $this->assertTrue(app(BackupCatalog::class)->exists($name));
    Storage::disk(BackupCatalog::DISK)->assertMissing('incoming/'.$name.'.zip');
}
```

(الگوی `SiteBackupBuilder::build` و mockهای `DatabaseDumper`/`PostRestoreTasks` را همان‌طور که setUp همین فایل دارد به‌کار ببرید.)

---

## بخش ۶ — راستی‌آزمایی، انتشار و گام‌های دستی

1. `php artisan test` — همه‌ی suite سبز شود (مخصوصاً `Backup*`).
2. `composer ci:check` سبز شود.
3. تست دستی لوکال: پنل ← پشتیبان‌گیری ← تب بازگردانی ← جعبه‌ی «افزودن پشتیبان از رایانه» ← انتخاب دو تکه ← آپلود؛ نوار پیشرفت، پیام ثبت، دیده‌شدن پشتیبان در فهرست، و بازگردانی آزمایشی روی محیط تست.
4. commit و push به main (اجازه‌ی مالک داده شده) و بررسی سبز شدن GitHub Actions با gh.
5. به مالک بگویید روی سیستمش `git pull` کند؛ و اگر قبلاً تنظیمات ۵۲۰ مگابایتی بخش قبلی را روی سرور اعمال کرده، طبق بخش ۴ آن‌ها را پاک و nginx/php-fpm را reload کند. اگر `client_max_body_size 20m` ندارد، همان را اضافه کند (یا `BACKUP_UPLOAD_CHUNK_MB=0.5` در .env سرور).


