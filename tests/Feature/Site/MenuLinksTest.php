<?php

namespace Tests\Feature\Site;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * هیچ لینک منوی هدر یا فوتر نباید به ۴۰۴ برود (مثل اشکال لینک «آرشیو» که مسیرش هنوز ساخته نشده بود).
 * صفحه‌هایی که در زیرقدم‌های بعدی فاز ۴ ساخته می‌شوند موقتاً مستثنا هستند و با ساخته شدنشان از فهرست حذف می‌شوند.
 */
class MenuLinksTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> الگوهای مسیر هنوز ساخته‌نشده (زیرقدم ۵) */
    private const PENDING = ['#^/multimedia$#', '#^/page/#', '#^/newsletter$#'];

    public function test_every_header_and_footer_link_resolves(): void
    {
        $this->seed(DatabaseSeeder::class);
        Cache::flush();

        $menus = [];
        $this->get('/')->assertInertia(function (Assert $page) use (&$menus): void {
            $menus = $page->toArray()['props']['site']['menus'];
        });

        $urls = [];
        foreach (['header', 'footer'] as $location) {
            foreach ($menus[$location] as $item) {
                $urls[] = $item['url'];
                foreach ($item['children'] ?? [] as $child) {
                    $urls[] = $child['url'];
                }
            }
        }

        $this->assertNotEmpty($urls);

        foreach (array_unique($urls) as $url) {
            if (! str_starts_with($url, '/') || $this->isPending($url)) {
                continue;
            }

            $this->assertNotSame(404, $this->get($url)->getStatusCode(), "لینک منو به ۴۰۴ می‌رود: {$url}");
        }
    }

    public function test_archive_link_in_footer_opens_the_archive_page(): void
    {
        $this->get('/archive')->assertOk()->assertInertia(fn (Assert $page) => $page->component('site/listing')->where('kind', 'archive'));
    }

    private function isPending(string $url): bool
    {
        foreach (self::PENDING as $pattern) {
            if (preg_match($pattern, rawurldecode($url)) === 1) {
                return true;
            }
        }

        return false;
    }
}
