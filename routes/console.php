<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// انتشار خودکار خبرهای زمان‌بندی‌شده؛ withoutOverlapping تا اجرای کند یک دقیقه با اجرای بعدی هم‌پوشانی نکند
Schedule::command('ava:publish-scheduled')->everyMinute()->withoutOverlapping();

// پشتیبان روزانه‌ی ۰۳:۰۰ (دیتابیس + رسانه‌ها). عمداً backup:clean زمان‌بندی نشده: حذف خودکار پشتیبان قدیمی با قانون حفظ داده نمی‌خواند.
// قیمت: هر دقیقه منبع‌های سررسیده را وارد صف می‌کند (فاصله‌ی هر منبع از پنل؛ خاموش با ویژگی «دریافت خودکار قیمت»)
Schedule::command('ava:fetch-prices')->everyMinute()->withoutOverlapping();

// خط تولید هوش مصنوعی: هر دقیقه نتیجه‌ها را می‌گیرد و خبرهای خام را می‌فرستد (خاموش با ویژگی «خط تولید هوش مصنوعی»)
Schedule::command('ava:ai-pipeline')->everyMinute()->withoutOverlapping();

// RSS: کمینه‌ی فاصله‌ی فید ۵ دقیقه است؛ فاصله‌ی هر فید از پنل (خاموش با ویژگی «دریافت خودکار RSS»)
Schedule::command('ava:fetch-rss')->everyFiveMinutes()->withoutOverlapping();

// پاک‌سازی بازدیدهای خام قدیمی؛ ساعت ۰۳:۳۰ تا با پشتیبان ۰۳:۰۰ هم‌زمان نشود. فقط page_visits، نه آمار روزانه
Schedule::command('ava:prune-page-visits')->dailyAt('03:30')->withoutOverlapping();

Schedule::command('backup:run')->dailyAt('03:00')->withoutOverlapping();
