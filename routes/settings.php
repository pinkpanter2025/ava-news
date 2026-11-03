<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Site\BookmarkController;
use Illuminate\Support\Facades\Route;

// بخش عضو: پروفایل، رمز، تصویر و ذخیره‌های من (فقط کاربر واردشده)
Route::middleware(['auth'])->group(function () {
    Route::get('profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('profile/avatar', [ProfileController::class, 'avatar'])->middleware('throttle:10,1')->name('profile.avatar');
    Route::put('profile/password', [ProfileController::class, 'password'])->middleware('throttle:6,1')->name('user-password.update');
});

// ذخیره‌ها فقط برای عضو با ایمیل تأییدشده (با ایمیل خاموش همه تأییدشده‌اند)
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('saved', [BookmarkController::class, 'index'])->name('saved');
    Route::post('news/{id}/bookmark', [BookmarkController::class, 'toggle'])->whereNumber('id')->middleware('throttle:60,1')->name('news.bookmark');
});
