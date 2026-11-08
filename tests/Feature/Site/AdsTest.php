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

    public function test_code_ad_is_delivered_only_as_sandboxed_iframe_srcdoc(): void
    {
        // جایگاه‌های میان‌محتوا فقط با پرچم روشن در صفحه اصلی می‌آیند
        config(['site.home_inline_ads' => true]);
        $this->slot('home_top', ['type' => AdSlotType::Code, 'code' => self::CODE]);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('ads.home_top.type', 'code')
            ->where('ads.home_top.width', 970)
            ->where('ads.home_top.srcdoc', fn (string $doc): bool => str_contains($doc, self::CODE) && str_starts_with($doc, '<!doctype html>'))
            ->missing('ads.home_top.image'));

        // در HTML نهایی کد خام تزریق نشده است؛ فقط داخل داده‌ی صفحه (JSON امن‌شده) آمده
        $this->get('/')->assertDontSee(self::CODE, false)->assertDontSee('window.adMarker=12345</script>', false);
    }

    /** SSR در تست اجرا نمی‌شود؛ پس سنگ‌محک ثابت: کامپوننت تبلیغ فقط iframe با sandbox امن می‌سازد */
    public function test_ad_component_only_renders_code_inside_a_sandboxed_iframe(): void
    {
        $source = (string) file_get_contents(resource_path('js/components/site/ad-banner.tsx'));

        $this->assertStringContainsString('sandbox="allow-scripts allow-popups"', $source);
        $this->assertStringContainsString('srcDoc={ad.srcdoc}', $source);
        $this->assertStringNotContainsString('allow-same-origin', $source);
        $this->assertStringNotContainsString('dangerouslySetInnerHTML', $source);
        $this->assertSame('allow-scripts allow-popups', AdPayload::IFRAME_SANDBOX);
    }

    public function test_image_ad_still_works_and_empty_code_ad_is_skipped(): void
    {
        // جایگاه‌های میان‌محتوا فقط با پرچم روشن در صفحه اصلی می‌آیند
        config(['site.home_inline_ads' => true]);
        $this->slot('home_sidebar', ['type' => AdSlotType::Image, 'image' => 'ads/banner.png', 'url' => 'https://example.com/x']);
        $this->slot('mobile_home', ['type' => AdSlotType::Code, 'code' => '   ']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('ads.home_sidebar.type', 'image')
            ->where('ads.home_sidebar.url', 'https://example.com/x')
            ->missing('ads.home_sidebar.srcdoc')
            ->missing('ads.mobile_home'));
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

    public function test_inactive_expired_and_disabled_feature_hide_ads(): void
    {
        // جایگاه‌های میان‌محتوا فقط با پرچم روشن در صفحه اصلی می‌آیند
        config(['site.home_inline_ads' => true]);
        $this->slot('home_top', ['type' => AdSlotType::Code, 'code' => self::CODE, 'ends_at' => now()->subMinute()]);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->missing('ads.home_top'));

        $this->slot('home_top', ['ends_at' => null, 'is_active' => false]);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->missing('ads.home_top'));

        $this->slot('home_top', ['is_active' => true]);
        $feature = Feature::query()->where('key', 'ads')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();
        Cache::flush();
        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('ads', 0));
    }

    public function test_home_shows_only_sidebar_ads_by_default_and_inline_slots_stay_in_the_database(): void
    {
        $this->slot('home_top', ['type' => AdSlotType::Code, 'code' => self::CODE]);
        $this->slot('mobile_home', ['type' => AdSlotType::Code, 'code' => self::CODE]);
        $this->slot('home_sidebar', ['type' => AdSlotType::Code, 'code' => self::CODE]);
        $this->slot('home_sidebar_2', ['type' => AdSlotType::Code, 'code' => self::CODE]);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->has('ads.home_sidebar')->has('ads.home_sidebar_2')
            ->missing('ads.home_top')->missing('ads.mobile_home'));

        // جایگاه‌ها حذف نشده‌اند و با پرچم دوباره نمایش داده می‌شوند
        $this->assertSame(2, AdSlot::query()->whereIn('key', ['home_top', 'mobile_home'])->count());
        config(['site.home_inline_ads' => true]);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('ads.home_top')->has('ads.mobile_home'));
    }
}
