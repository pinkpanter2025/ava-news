<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Seo\SeoContext;
use App\Services\Seo\StructuredData;
use App\Services\Site\HomePageData;
use Inertia\Inertia;
use Inertia\Response;

/** صفحه اصلی سایت عمومی */
class HomeController extends Controller
{
    public function __invoke(HomePageData $home, SeoContext $seo, StructuredData $structured): Response
    {
        $locale = app()->getLocale() === 'en' ? 'en' : 'fa';
        $seo->addJsonLd(...$structured->home($locale));

        return Inertia::render('site/home', $home->forLocale($locale) + [
            'alternates' => ['fa' => url('/'), 'en' => url('/en')],
        ]);
    }
}
