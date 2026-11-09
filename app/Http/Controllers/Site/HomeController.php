<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Seo\PageMeta;
use App\Services\Seo\SeoContext;
use App\Services\Seo\SiteIdentity;
use App\Services\Seo\StructuredData;
use App\Services\Site\HomePageData;
use Inertia\Inertia;
use Inertia\Response;

/** صفحه اصلی سایت عمومی */
class HomeController extends Controller
{
    public function __invoke(HomePageData $home, SeoContext $seo, StructuredData $structured, PageMeta $meta, SiteIdentity $identity): Response
    {
        $locale = app()->getLocale() === 'en' ? 'en' : 'fa';
        $seo->addJsonLd(...$structured->home($locale));
        $meta->set([
            'kind' => 'home',
            'canonical' => $locale === 'en' ? url('/en') : url('/'),
            'alternates' => ['fa' => url('/'), 'en' => url('/en')],
            'tokens' => ['description' => $identity->shortIntro($locale)],
        ]);

        return Inertia::render('site/home', $home->forLocale($locale) + [
            'alternates' => ['fa' => url('/'), 'en' => url('/en')],
        ]);
    }
}
