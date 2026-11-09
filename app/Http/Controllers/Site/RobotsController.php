<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\FeatureService;
use Illuminate\Http\Response;

/**
 * robots.txt پویا.
 *
 * عمداً آدرس پنل مدیریت اینجا نیست: این فایل برای همه خواندنی است و نوشتن آدرس محرمانه‌ی پنل در آن همان آدرس را لو می‌دهد.
 * پنل با هدر X-Robots-Tag: noindex و نبودن هیچ لینکی به آن از ایندکس بیرون می‌ماند.
 */
class RobotsController extends Controller
{
    /** مسیرهایی که ربات نباید بخزد: جستجو (نتیجه‌ی بی‌پایان)، صفحه‌های عضو و فرم‌های ورود */
    private const DISALLOWED = [
        '/search', '/en/search',
        '/login', '/register', '/forgot-password', '/reset-password', '/email/verify', '/two-factor-challenge', '/user',
        '/profile', '/en/profile', '/saved', '/en/saved',
        '/captcha/', '/newsletter/confirm/', '/newsletter/unsubscribe/', '/en/newsletter/confirm/',
    ];

    public function __invoke(FeatureService $features): Response
    {
        $lines = ['User-agent: *'];
        foreach (self::DISALLOWED as $path) {
            $lines[] = 'Disallow: '.$path;
        }
        $lines[] = 'Allow: /';
        if ($features->isEnabled('sitemap')) {
            $lines[] = '';
            $lines[] = 'Sitemap: '.url('/sitemap.xml');
            $lines[] = 'Sitemap: '.url('/sitemap-google-news.xml');
        }

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'public, max-age=3600']);
    }
}
