<?php

use App\Services\Backup\BackupSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| زمان‌بند (Scheduler)
|--------------------------------------------------------------------------
| روی سرور فقط یک cron لازم است: * * * * * php artisan schedule:run
| همه‌ی کارها withoutOverlapping هستند تا اجرای کند یک کار با اجرای بعدی خودش هم‌پوشانی نکند.
| کارهای زمان‌دار روزانه ساعت‌های جدا دارند: ۰۳:۰۰ پشتیبان، ۰۳:۳۰ پاک‌سازی بازدیدها.
| فهرست کامل و توضیح هر کار: docs/deploy-notes.md (و تست tests/Feature/Console/ScheduleTest.php).
| خروج خبر فوری بعد از مهلتش (پیش‌فرض ۶ ساعت) کار زمان‌بند نمی‌خواهد: breaking_until هنگام خواندن بررسی می‌شود.
*/

// هر دقیقه
// انتشار خودکار خبرهای زمان‌بندی‌شده
Schedule::command('ava:publish-scheduled')->everyMinute()->withoutOverlapping();
// قیمت: منبع‌های سررسیده را وارد صف می‌کند (فاصله‌ی هر منبع از پنل؛ خاموش با ویژگی «دریافت خودکار قیمت»)
Schedule::command('ava:fetch-prices')->everyMinute()->withoutOverlapping();
// خط تولید هوش مصنوعی: نتیجه‌ها را می‌گیرد و خبرهای خام را می‌فرستد (خاموش با ویژگی «خط تولید هوش مصنوعی»)
Schedule::command('ava:ai-pipeline')->everyMinute()->withoutOverlapping();

// هر ۵ دقیقه
// RSS: کمینه‌ی فاصله‌ی فید ۵ دقیقه است؛ فاصله‌ی هر فید از پنل (خاموش با ویژگی «دریافت خودکار RSS»)
Schedule::command('ava:fetch-rss')->everyFiveMinutes()->withoutOverlapping();

// روزانه
// پشتیبان: کامل (دیتابیس + همه‌ی فایل‌ها) هفتگی، فقط دیتابیس روزانه، و نگهداری (فقط فایل‌های پشتیبان پاک می‌شود، نه فایل‌های آپلودی)
// ساعت‌ها (config/ava-backup.php) عمداً فرق دارند تا هم‌زمان اجرا نشوند.
// ساعت و تکرار پشتیبان کامل و دیتابیس از تنظیم پنل (جدول settings) خوانده می‌شود، نه env؛ هر دقیقه پرسیده می‌شود «الان نوبت است؟»
$backupSchedule = (array) config('ava-backup.schedule');
Schedule::command('ava:backup --type=full')->everyMinute()->when(fn (): bool => app(BackupSchedule::class)->isDue('full', now()))->withoutOverlapping(180);
Schedule::command('ava:backup --type=db')->everyMinute()->when(fn (): bool => app(BackupSchedule::class)->isDue('db', now()))->withoutOverlapping(60);
Schedule::command('ava:backup --type=diff')->everyMinute()->when(fn (): bool => app(BackupSchedule::class)->isDue('diff', now()))->withoutOverlapping(120);
Schedule::command('ava:backup-clean')->dailyAt((string) $backupSchedule['clean_at'])->withoutOverlapping();
// خلاصه‌ی روزانه‌ی خبرنامه: هر ساعت اجرا می‌شود ولی فقط در ساعت تنظیم‌شده (پیش‌فرض ۲۰) و یک‌بار در روز می‌فرستد
Schedule::command('ava:send-daily-digest')->hourly()->withoutOverlapping();
// پاک‌سازی بازدیدهای خام قدیمی ۰۳:۳۰ (فقط page_visits، نه آمار روزانه؛ مدت از تنظیمات سایت)
Schedule::command('ava:prune-page-visits')->dailyAt('03:30')->withoutOverlapping();

// پیش‌نویس‌های خودکار رهاشده‌ی قدیمی‌تر از ۳۰ روز
Schedule::command('ava:prune-drafts')->dailyAt('03:45')->withoutOverlapping();
