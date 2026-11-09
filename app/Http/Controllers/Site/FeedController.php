<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\FeatureService;
use App\Services\Seo\FeedBuilder;
use Illuminate\Http\Response;

/** فید RSS خود سایت: کل سایت و هر دسته (فارسی و زیر /en انگلیسی) */
class FeedController extends Controller
{
    public function __construct(private readonly FeedBuilder $feeds, private readonly FeatureService $features) {}

    public function site(): Response
    {
        return $this->xml($this->features->isEnabled('site_rss') ? $this->feeds->site($this->locale()) : null);
    }

    public function category(string $slug): Response
    {
        return $this->xml($this->features->isEnabled('site_rss') ? $this->feeds->category($slug, $this->locale()) : null);
    }

    private function xml(?string $content): Response
    {
        abort_if($content === null, 404);

        return response($content, 200, ['Content-Type' => 'application/rss+xml; charset=UTF-8', 'Cache-Control' => 'public, max-age=300']);
    }

    private function locale(): string
    {
        return app()->getLocale() === 'en' ? 'en' : 'fa';
    }
}
