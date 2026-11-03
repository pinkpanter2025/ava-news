<?php

use App\Http\Controllers\Auth\RegisterCaptchaController;
use App\Http\Controllers\Newsletter\UnsubscribeController;
use Illuminate\Support\Facades\Route;

// صفحه اصلی؛ محتوای اصلی در زیرقدم ۲ فاز ۴ ساخته می‌شود
Route::inertia('/', 'site/home')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';

// کپچای تصویری فرم ثبت‌نام؛ فقط مهمان‌ها، با سقف تعداد درخواست
Route::get('captcha/register', RegisterCaptchaController::class)
    ->middleware(['guest', 'throttle:register-captcha'])
    ->name('captcha.register');

// لغو عضویت خبرنامه از لینک امضاشده‌ی داخل ایمیل
Route::get('newsletter/unsubscribe/{subscriber}', UnsubscribeController::class)
    ->middleware(['signed', 'throttle:30,1'])
    ->name('newsletter.unsubscribe');
