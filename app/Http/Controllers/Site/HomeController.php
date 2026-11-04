<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Site\HomePageData;
use Inertia\Inertia;
use Inertia\Response;

/** صفحه اصلی سایت عمومی */
class HomeController extends Controller
{
    public function __invoke(HomePageData $home): Response
    {
        return Inertia::render('site/home', $home->forLocale(app()->getLocale() === 'en' ? 'en' : 'fa') + [
            'alternates' => ['fa' => url('/'), 'en' => url('/en')],
        ]);
    }
}
