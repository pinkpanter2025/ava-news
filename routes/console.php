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
Schedule::command('backup:run')->dailyAt('03:00')->withoutOverlapping();
