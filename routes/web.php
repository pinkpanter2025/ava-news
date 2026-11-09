<?php

use App\Http\Controllers\Auth\RegisterCaptchaController;
use App\Http\Controllers\Newsletter\UnsubscribeController;
use App\Http\Controllers\Site\AdFrameController;
use App\Http\Controllers\Site\CaptchaImageController;
use App\Http\Controllers\Site\CommentController;
use App\Http\Controllers\Site\ContactController;
use App\Http\Controllers\Site\FeedController;
use App\Http\Controllers\Site\HomeController;
use App\Http\Controllers\Site\ListingController;
use App\Http\Controllers\Site\NewsController;
use App\Http\Controllers\Site\NewsletterController;
use App\Http\Controllers\Site\PageController;
use App\Http\Controllers\Site\PollVoteController;
use App\Http\Controllers\Site\RobotsController;
use App\Http\Controllers\Site\SitemapController;
use App\Http\Middleware\CacheGuestPage;
use App\Http\Middleware\SetSiteLocale;
use App\Http\Middleware\TrackVisit;
use App\Services\Captcha\CaptchaService;
use Illuminate\Support\Facades\Route;

// مسیرهای محتوای سایت دو بار ثبت می‌شوند: فارسی (بدون پیشوند) و انگلیسی زیر /en با نام‌های en.*
// چرا یک تعریف مشترک: دو نسخه هرگز از هم جدا نشوند؛ زبان را middleware از روی مسیر تعیین می‌کند
$siteRoutes = function (): void {
    // صفحه‌های پرتکرار عمومی در کش کامل صفحه‌ی مهمان‌ها می‌نشینند (CacheGuestPage)؛ جستجو، تماس و فرم‌ها نه
    Route::get('/', HomeController::class)->middleware(CacheGuestPage::class)->name('home');

    // صفحه‌ی خبر، لینک کوتاه، نظر و رأی‌گیری (شناسه‌ها عددی‌اند تا با مسیرهای دیگر قاطی نشوند)
    Route::get('news/{id}/{slug}', [NewsController::class, 'show'])->whereNumber('id')->middleware([TrackVisit::class, CacheGuestPage::class])->name('news.show');
    Route::get('n/{id}', [NewsController::class, 'short'])->whereNumber('id')->name('news.short');
    Route::post('news/{id}/comments', [CommentController::class, 'store'])->whereNumber('id')->middleware('throttle:comments')->name('news.comments.store');
    Route::post('polls/{poll}/vote', [PollVoteController::class, 'store'])->whereNumber('poll')->middleware('throttle:poll-vote')->name('polls.vote');
    // فهرست‌ها: دسته، برچسب، نویسنده، جستجو (با سقف درخواست) و آرشیو شمسی
    Route::get('category/{slug}', [ListingController::class, 'category'])->middleware(CacheGuestPage::class)->name('category.show');
    Route::get('tag/{slug}', [ListingController::class, 'tag'])->middleware(CacheGuestPage::class)->name('tag.show');
    Route::get('author/{username}', [ListingController::class, 'author'])->middleware(CacheGuestPage::class)->name('author.show');
    Route::get('search', [ListingController::class, 'search'])->middleware('throttle:60,1')->name('search');
    Route::get('archive', [ListingController::class, 'archive'])->name('archive');
    // چندرسانه‌ای، صفحه‌های ثابت، تماس با ما و عضویت خبرنامه
    Route::get('multimedia', [ListingController::class, 'multimedia'])->middleware(CacheGuestPage::class)->name('multimedia');
    Route::get('page/{slug}', [PageController::class, 'show'])->middleware(CacheGuestPage::class)->name('page.show');
    Route::get('contact', [ContactController::class, 'show'])->name('contact');
    Route::post('contact', [ContactController::class, 'store'])->middleware('throttle:contact')->name('contact.store');
    Route::get('newsletter', [NewsletterController::class, 'show'])->name('newsletter');
    Route::post('newsletter/subscribe', [NewsletterController::class, 'subscribe'])->middleware('throttle:newsletter')->name('newsletter.subscribe');
    // فید RSS خود سایت: کل سایت و هر دسته
    Route::get('rss.xml', [FeedController::class, 'site'])->name('rss');
    Route::get('rss/category/{slug}.xml', [FeedController::class, 'category'])->name('rss.category');
    Route::get('newsletter/confirm/{subscriber}', [NewsletterController::class, 'confirm'])->middleware(['signed', 'throttle:30,1'])->name('newsletter.confirm');
};

Route::middleware(SetSiteLocale::class.':fa')->group($siteRoutes);
Route::middleware(SetSiteLocale::class.':en')->prefix('en')->name('en.')->group($siteRoutes);

// نقشه‌های سایت و robots.txt (بدون پیشوند زبان؛ نقشه خودش هر دو زبان را دارد)
Route::get('robots.txt', RobotsController::class)->name('robots');
Route::get('sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('sitemap-news-{page}.xml', [SitemapController::class, 'news'])->whereNumber('page')->name('sitemap.news');
Route::get('sitemap-categories.xml', [SitemapController::class, 'categories'])->name('sitemap.categories');
Route::get('sitemap-tags.xml', [SitemapController::class, 'tags'])->name('sitemap.tags');
Route::get('sitemap-pages.xml', [SitemapController::class, 'pages'])->name('sitemap.pages');
Route::get('sitemap-google-news.xml', [SitemapController::class, 'googleNews'])->name('sitemap.google-news');

// سند جدای تبلیغ کدی برای iframe (CSP و sandbox خودش را دارد)
Route::get('ad-frame/{key}', AdFrameController::class)->where('key', '[a-z0-9_]+')->middleware('throttle:120,1')->name('ad.frame');

// تصویر کپچای فرم‌های عمومی (نظر، تماس)
Route::get('captcha/{scope}', CaptchaImageController::class)->whereIn('scope', CaptchaService::PUBLIC_FORM_SCOPES)->middleware('throttle:register-captcha')->name('captcha.public');

require __DIR__.'/settings.php';

// کپچای تصویری فرم ثبت‌نام؛ فقط مهمان‌ها، با سقف تعداد درخواست
Route::get('captcha/register', RegisterCaptchaController::class)
    ->middleware(['guest', 'throttle:register-captcha'])
    ->name('captcha.register');

// لغو عضویت خبرنامه از لینک امضاشده‌ی داخل ایمیل
Route::get('newsletter/unsubscribe/{subscriber}', UnsubscribeController::class)
    ->middleware(['signed', 'throttle:30,1'])
    ->name('newsletter.unsubscribe');
