<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\FeatureService;
use App\Services\Seo\SitemapBuilder;
use Illuminate\Http\Response;

/** نقشه‌های سایت (XML)؛ با خاموش بودن ویژگی «نقشه سایت» همه ۴۰۴ می‌شوند */
class SitemapController extends Controller
{
    public function __construct(private readonly SitemapBuilder $sitemaps, private readonly FeatureService $features) {}

    public function index(): Response
    {
        return $this->xml($this->sitemaps->index());
    }

    public function news(int $page): Response
    {
        return $this->xml($this->sitemaps->news($page));
    }

    public function categories(): Response
    {
        return $this->xml($this->sitemaps->categories());
    }

    public function tags(): Response
    {
        return $this->xml($this->sitemaps->tags());
    }

    public function pages(): Response
    {
        return $this->xml($this->sitemaps->pages());
    }

    public function googleNews(): Response
    {
        return $this->xml($this->sitemaps->googleNews());
    }

    private function xml(?string $content): Response
    {
        abort_if($content === null || ! $this->features->isEnabled('sitemap'), 404);

        // کش مرورگر/CDN کوتاه است تا نقشه‌ی Google News دیر به‌روز نشود
        return response($content, 200, ['Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'public, max-age=300']);
    }
}
