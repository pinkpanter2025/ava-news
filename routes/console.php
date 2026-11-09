<?php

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
// پشتیبان ۰۳:۰۰ (دیتابیس + رسانه‌ها). عمداً backup:clean زمان‌بندی نشده: حذف خودکار پشتیبان قدیمی با قانون حفظ داده نمی‌خواند.
Schedule::command('backup:run')->dailyAt('03:00')->withoutOverlapping();
// خلاصه‌ی روزانه‌ی خبرنامه: هر ساعت اجرا می‌شود ولی فقط در ساعت تنظیم‌شده (پیش‌فرض ۲۰) و یک‌بار در روز می‌فرستد
Schedule::command('ava:send-daily-digest')->hourly()->withoutOverlapping();
// پاک‌سازی بازدیدهای خام قدیمی ۰۳:۳۰ (فقط page_visits، نه آمار روزانه؛ مدت از تنظیمات سایت)
Schedule::command('ava:prune-page-visits')->dailyAt('03:30')->withoutOverlapping();

// پیش‌نویس‌های خودکار رهاشده‌ی قدیمی‌تر از ۳۰ روز
Schedule::command('ava:prune-drafts')->dailyAt('03:45')->withoutOverlapping();
