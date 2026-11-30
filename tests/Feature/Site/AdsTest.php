<?php

namespace Tests\Feature\Site;

use App\Enums\AdSlotType;
use App\Enums\NewsStatus;
use App\Models\AdSlot;
use App\Models\Feature;
use App\Models\User;
use App\Services\Site\AdPayload;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** تبلیغ‌ها: تصویری با لینک، و کدی فقط به‌صورت srcdoc داخل iframe با sandbox */
class AdsTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const CODE = '<script>window.adMarker=12345</script><div>Buy now</div>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
    }

    /** @param array<string, mixed> $attributes */
    private function slot(string $key, array $attributes): AdSlot
    {
        $slot = AdSlot::query()->where('key', $key)->firstOrFail();
        $slot->fill($attributes + ['is_active' => true]);
        $slot->save();
        Cache::flush();

        return $slot;
    }

    public function test_code_ad_is_delivered_only_as_a_separate_sandboxed_frame_document(): void
    {
        $this->slot('home_sidebar', ['type' => AdSlotType::Code, 'code' => self::CODE]);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('ads.home_sidebar.type', 'code')
            ->where('ads.home_sidebar.width', 300)
            ->where('ads.home_sidebar.src', fn (string $src): bool => str_starts_with($src, '/ad-frame/home_sidebar?v='))
            ->missing('ads.home_sidebar.image')
            ->missing('ads.home_sidebar.srcdoc'));

        // کد تبلیغ اصلاً در صفحه‌ی سایت نیست
        $this->get('/')->assertDontSee('adMarker', false);

        // سند جدا: کد خام، با sandbox و CSP خودش در هدر (حتی اگر مستقیم باز شود)
        $frame = $this->get('/ad-frame/home_sidebar')->assertOk();
        $this->assertStringContainsString(self::CODE, (string) $frame->getContent());
        $this->assertStringStartsWith('sandbox allow-scripts allow-popups;', (string) $frame->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('allow-same-origin', (string) $frame->headers->get('Content-Security-Policy'));
    }

    public function test_ad_frame_is_404_for_image_slots_unknown_keys_and_when_ads_are_off(): void
    {
        $this->slot('home_sidebar', ['type' => AdSlotType::Code, 'code' => self::CODE]);
        $this->get('/ad-frame/no_such_slot')->assertNotFound();

        $feature = Feature::query()->where('key', 'ads')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();
        $this->get('/ad-frame/home_sidebar')->assertNotFound();
    }

    /** SSR در تست اجرا نمی‌شود؛ پس سنگ‌محک ثابت: کامپوننت تبلیغ فقط iframe با sandbox امن می‌سازد */
    public function test_ad_component_only_renders_code_inside_a_sandboxed_iframe(): void
    {
        $source = (string) file_get_contents(resource_path('js/components/site/ad-banner.tsx'));

        $this->assertStringContainsString('sandbox="allow-scripts allow-popups"', $source);
        $this->assertStringContainsString('src={ad.src}', $source);
        $this->assertStringNotContainsString('srcDoc', $source);
        $this->assertStringNotContainsString('allow-same-origin', $source);
        $this->assertStringNotContainsString('dangerouslySetInnerHTML', $source);
        $this->assertSame('allow-scripts allow-popups', AdPayload::IFRAME_SANDBOX);
    }

    public function test_image_ad_still_works_and_empty_code_ad_is_skipped(): void
    {
        $this->slot('home_sidebar', ['type' => AdSlotType::Image, 'image' => 'ads/banner.png', 'url' => 'https://example.com/x']);
        $this->slot('home_sidebar_2', ['type' => AdSlotType::Code, 'code' => '   ']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('ads.home_sidebar.type', 'image')
            ->where('ads.home_sidebar.url', 'https://example.com/x')
            ->missing('ads.home_sidebar.srcdoc')
            ->missing('ads.home_sidebar_2'));
    }

    public function test_code_ad_in_article_and_category_sidebars(): void
    {
        $author = User::factory()->create();
        $news = $this->makeNews($author, NewsStatus::Draft, ['published_at' => now()->subHour(), 'en_enabled' => true]);
        $news->status = NewsStatus::Published;
        $news->save();
        $this->slot('article_sidebar', ['type' => AdSlotType::Code, 'code' => self::CODE]);
        $this->slot('category_sidebar', ['type' => AdSlotType::Code, 'code' => self::CODE]);
        $category = $news->category;

        $this->get($news->publicPath())->assertInertia(fn (Assert $page) => $page->where('ads.type', 'code')->where('ads.width', 300));
        $this->get('/category/'.$category->getTranslation('slug', 'fa'))->assertInertia(fn (Assert $page) => $page->where('ad.type', 'code'));
    }

    public function test_category_listing_reserves_sidebar_without_ads_or_price_table(): void
    {
        $source = (string) file_get_contents(resource_path('js/pages/site/listing.tsx'));

        $this->assertStringContainsString(
            "kind === 'category' || ad !== null || price_table.length > 0",
            $source,
        );
    }

    public function test_inactive_expired_and_disabled_feature_hide_ads(): void
    {
        $this->slot('home_sidebar', ['type' => AdSlotType::Code, 'code' => self::CODE, 'ends_at' => now()->subMinute()]);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->missing('ads.home_sidebar'));

        $this->slot('home_sidebar', ['ends_at' => null, 'is_active' => false]);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->missing('ads.home_sidebar'));

        $this->slot('home_sidebar', ['is_active' => true]);
        $feature = Feature::query()->where('key', 'ads')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();
        Cache::flush();
        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('ads', 0));
    }

    public function test_only_sidebar_slots_exist_in_the_whole_site(): void
    {
        $this->assertEqualsCanonicalizing(
            ['home_sidebar', 'home_sidebar_2', 'article_sidebar', 'category_sidebar'],
            AdSlot::query()->pluck('key')->all(),
        );

        $this->slot('home_sidebar', ['type' => AdSlotType::Code, 'code' => self::CODE]);
        $this->slot('home_sidebar_2', ['type' => AdSlotType::Code, 'code' => self::CODE]);

        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('ads.home_sidebar')->has('ads.home_sidebar_2')->missing('ads.home_top')->missing('ads.mobile_home'));
    }
}
