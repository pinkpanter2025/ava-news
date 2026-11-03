<?php

use App\Http\Controllers\Auth\RegisterCaptchaController;
use App\Http\Controllers\Newsletter\UnsubscribeController;
use App\Http\Controllers\Site\CaptchaImageController;
use App\Http\Controllers\Site\CommentController;
use App\Http\Controllers\Site\HomeController;
use App\Http\Controllers\Site\NewsController;
use App\Http\Controllers\Site\PollVoteController;
use App\Services\Captcha\CaptchaService;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

// صفحه‌ی خبر، لینک کوتاه، نظر و رأی‌گیری (شناسه‌ها عددی‌اند تا با مسیرهای دیگر قاطی نشوند)
Route::get('news/{id}/{slug}', [NewsController::class, 'show'])->whereNumber('id')->name('news.show');
Route::get('n/{id}', [NewsController::class, 'short'])->whereNumber('id')->name('news.short');
Route::post('news/{id}/comments', [CommentController::class, 'store'])->whereNumber('id')->middleware('throttle:comments')->name('news.comments.store');
Route::post('polls/{poll}/vote', [PollVoteController::class, 'store'])->whereNumber('poll')->middleware('throttle:poll-vote')->name('polls.vote');
// تصویر کپچای فرم‌های عمومی (نظر، تماس)
Route::get('captcha/{scope}', CaptchaImageController::class)->whereIn('scope', CaptchaService::PUBLIC_FORM_SCOPES)->middleware('throttle:register-captcha')->name('captcha.public');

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
