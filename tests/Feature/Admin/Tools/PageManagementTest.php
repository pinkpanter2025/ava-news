<?php

namespace Tests\Feature\Admin\Tools;

use App\Filament\Resources\Pages\PageResource;
use App\Filament\Resources\Pages\Pages\CreatePage;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Resources\Pages\Pages\ListPages;
use App\Models\Page;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use App\Services\Pages\PageService;
use Database\Seeders\PageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** صفحات ثابت: دسترسی، پاک‌سازی HTML، نامک یکتا (حتی با حذف‌نرم)، سئو، حذف نرم و پاک‌شدن کش */
class PageManagementTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Cache::flush();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function pageData(array $overrides = []): array
    {
        return $overrides + [
            'title' => ['fa' => 'قوانین سایت', 'en' => 'Terms'],
            'slug' => ['fa' => '', 'en' => ''],
            'body' => ['fa' => '<p>متن قوانین</p>', 'en' => ''],
            'seo_title' => ['fa' => 'عنوان سئو', 'en' => ''],
            'seo_description' => ['fa' => 'توضیح سئو', 'en' => ''],
            'is_active' => true,
        ];
    }

    public function test_access_by_role(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(PageResource::canAccess());
        $this->get(PageResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(PageResource::canAccess(), $role);
            $this->get(PageResource::getUrl())->assertOk();
        }
    }

    public function test_create_through_the_form_builds_slugs_and_stores_seo(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreatePage::class)
            ->fillForm($this->pageData())
            ->call('create')
            ->assertHasNoFormErrors();

        $page = Page::query()->sole();
        $this->assertSame('قوانین-سایت', $page->getTranslation('slug', 'fa'));
        $this->assertSame('terms', $page->getTranslation('slug', 'en'));
        $this->assertSame('عنوان سئو', $page->getTranslation('seo_title', 'fa'));
        $this->assertSame('توضیح سئو', $page->getTranslation('seo_description', 'fa'));
        $this->assertSame([], array_diff_key($page->getTranslations('seo_title'), ['fa' => 1]));
        $this->assertTrue($page->is_active);
    }

    public function test_html_is_sanitized_with_the_news_whitelist(): void
    {
        $page = app(PageService::class)->create($this->pageData([
            'title' => ['fa' => '<b>درباره</b> ما'],
            'body' => ['fa' => '<p onclick="x()">سلام</p><script>alert(1)</script><iframe src="https://evil.test"></iframe><a href="javascript:alert(1)">لینک</a><img src="https://evil.test/a.png"><h2>تیتر</h2>'],
            'seo_description' => ['fa' => '<script>x</script>توضیح'],
        ]));

        $body = $page->getTranslation('body', 'fa');
        $this->assertStringContainsString('<p>سلام</p>', $body);
        $this->assertStringContainsString('<h2>تیتر</h2>', $body);
        foreach (['<script', 'onclick', '<iframe', 'javascript:', 'evil.test'] as $bad) {
            $this->assertStringNotContainsString($bad, $body);
        }
        $this->assertSame('درباره ما', $page->getTranslation('title', 'fa'));
        $this->assertSame('توضیح', $page->getTranslation('seo_description', 'fa'));
    }

    public function test_slug_is_unique_including_soft_deleted_pages_with_persian_message(): void
    {
        $service = app(PageService::class);
        $existing = $service->create($this->pageData(['slug' => ['fa' => 'قوانین', 'en' => 'terms']]));

        foreach ([['fa' => 'قوانین'], ['en' => 'terms']] as $slug) {
            try {
                $service->create($this->pageData(['title' => ['fa' => 'صفحه دیگر', 'en' => 'Other'], 'slug' => $slug]));
                $this->fail('نامک تکراری باید رد شود');
            } catch (AdminActionException $exception) {
                $this->assertStringContainsString('نامک', $exception->getMessage());
            }
        }

        // صفحه حذف‌نرم‌شده هم نامک را اشغال می‌کند
        $existing->delete();
        $this->expectException(AdminActionException::class);
        $service->create($this->pageData(['title' => ['fa' => 'صفحه دیگر'], 'slug' => ['fa' => 'قوانین']]));
    }

    public function test_automatic_slug_gets_a_numeric_suffix_when_taken(): void
    {
        $service = app(PageService::class);
        $service->create($this->pageData(['title' => ['fa' => 'تماس', 'en' => '']]));
        $second = $service->create($this->pageData(['title' => ['fa' => 'تماس', 'en' => '']]));

        $this->assertSame('تماس-2', $second->getTranslation('slug', 'fa'));
    }

    public function test_form_shows_slug_error_for_duplicates(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        app(PageService::class)->create($this->pageData(['slug' => ['fa' => 'قوانین']]));

        Livewire::test(CreatePage::class)
            ->fillForm($this->pageData(['title' => ['fa' => 'دیگر'], 'slug' => ['fa' => 'قوانین', 'en' => '']]))
            ->call('create')
            ->assertHasFormErrors(['slug.fa']);
    }

    public function test_persian_title_and_body_are_required(): void
    {
        $service = app(PageService::class);

        foreach ([
            ['title' => ['fa' => '', 'en' => 'Only English']],
            ['body' => ['fa' => '<p></p>', 'en' => '<p>x</p>']],
            ['body' => ['fa' => '<script>alert(1)</script>']],
        ] as $override) {
            try {
                $service->create($this->pageData($override));
                $this->fail('داده ناقص باید رد شود');
            } catch (AdminActionException) {
                $this->assertSame(0, Page::query()->count());
            }
        }
    }

    public function test_seeded_pages_are_editable(): void
    {
        $this->seed(PageSeeder::class);
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $about = Page::query()->where('slug_fa', 'درباره-ما')->firstOrFail();

        Livewire::test(EditPage::class, ['record' => $about->getKey()])
            ->assertFormSet(['title.fa' => 'درباره ما', 'slug.fa' => 'درباره-ما'])
            // نامک صریحاً همان قبلی می‌ماند (با تغییر عنوان، نامک خودکار از عنوان ساخته می‌شود مگر دستی نوشته شود)
            ->fillForm(['title' => ['fa' => 'درباره آوا نیوز', 'en' => 'About'], 'slug' => ['fa' => 'درباره-ما'], 'seo_title' => ['fa' => 'سئو', 'en' => '']])
            ->call('save')
            ->assertHasNoFormErrors();

        $about->refresh();
        $this->assertSame('درباره آوا نیوز', $about->getTranslation('title', 'fa'));
        $this->assertSame('سئو', $about->getTranslation('seo_title', 'fa'));
        // نامک خود صفحه در بررسی یکتایی تداخل ایجاد نمی‌کند
        $this->assertSame('درباره-ما', $about->getTranslation('slug', 'fa'));
    }

    public function test_soft_delete_restore_and_cache_invalidation(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $page = app(PageService::class)->create($this->pageData());
        $cache = app(SiteCache::class);

        $pages = $cache->version(SiteCache::GROUP_PAGES);
        $menus = $cache->version(SiteCache::GROUP_MENUS);
        $categories = $cache->version(SiteCache::GROUP_CATEGORIES);

        Livewire::test(ListPages::class)->callTableAction('delete', $page);
        $this->assertSoftDeleted($page);
        $this->assertNotSame($pages, $cache->version(SiteCache::GROUP_PAGES));
        // آدرس آیتم‌های منو به نامک صفحه بستگی دارد
        $this->assertNotSame($menus, $cache->version(SiteCache::GROUP_MENUS));
        $this->assertSame($categories, $cache->version(SiteCache::GROUP_CATEGORIES));

        Livewire::test(ListPages::class)
            ->filterTable('trashed', true)
            ->callTableAction('restore', $page);
        $this->assertNull($page->fresh()?->deleted_at);
        $this->assertFalse($this->makePanelUser('editor')->can('forceDelete', $page));
    }

    public function test_page_changes_bump_the_cache(): void
    {
        $cache = app(SiteCache::class);
        $before = $cache->version(SiteCache::GROUP_PAGES);

        app(PageService::class)->create($this->pageData());

        $this->assertNotSame($before, $cache->version(SiteCache::GROUP_PAGES));
    }
}
