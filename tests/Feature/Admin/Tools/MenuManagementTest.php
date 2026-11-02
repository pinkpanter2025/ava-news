<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\SpecialMenuLink;
use App\Filament\Resources\Menus\MenuResource;
use App\Filament\Resources\Menus\Pages\EditMenu;
use App\Filament\Resources\Menus\Pages\ListMenus;
use App\Filament\Resources\Menus\RelationManagers\ItemsRelationManager;
use App\Models\Category;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Page;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use App\Services\Menus\MenuItemService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** سازنده منو: دو سطح، انواع لینک، آدرس امن، ترتیب فقط درون هم‌والد، غیرفعال، قفل حذف و کش */
class MenuManagementTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private Menu $menu;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->menu = Menu::create(['location' => 'header', 'title' => ['fa' => 'منوی سربرگ', 'en' => 'Header']]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function itemData(array $overrides = []): array
    {
        return $overrides + [
            'title' => ['fa' => 'آیتم', 'en' => ''],
            'link_type' => MenuItemService::LINK_CUSTOM,
            'url' => '/about',
            'is_active' => true,
        ];
    }

    private function relationManager(?Menu $menu = null): Testable
    {
        return Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $menu ?? $this->menu, 'pageClass' => EditMenu::class]);
    }

    private function service(): MenuItemService
    {
        return app(MenuItemService::class);
    }

    public function test_access_and_fixed_menus(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(MenuResource::canAccess());
        $this->get(MenuResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(MenuResource::canAccess(), $role);
            // ساخت و حذف منو برای همه (حتی مدیر کل) بسته است
            $this->assertFalse(MenuResource::canCreate(), $role);
            $this->assertFalse(MenuResource::canDelete($this->menu), $role);
        }

        $extra = Menu::create(['location' => 'sidebar', 'title' => ['fa' => 'اضافه']]);
        Livewire::test(ListMenus::class)
            ->assertCanSeeTableRecords([$this->menu])
            ->assertCanNotSeeTableRecords([$extra]);
    }

    public function test_item_links_to_category_page_custom_url_and_special_url(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $category = $this->makeCategory('سیاسی');
        $page = Page::create(['title' => ['fa' => 'درباره'], 'body' => ['fa' => '<p>x</p>'], 'slug' => ['fa' => 'about']]);

        $this->relationManager()
            ->callAction(TestAction::make('create')->table(), $this->itemData(['title' => ['fa' => 'سیاسی'], 'link_type' => 'category', 'category_id' => $category->id, 'url' => null]))
            ->assertHasNoActionErrors();
        $this->relationManager()
            ->callAction(TestAction::make('create')->table(), $this->itemData(['title' => ['fa' => 'درباره'], 'link_type' => 'page', 'page_id' => $page->id, 'url' => null]))
            ->assertHasNoActionErrors();
        $this->relationManager()
            ->callAction(TestAction::make('create')->table(), $this->itemData(['title' => ['fa' => 'سفارشی'], 'url' => 'https://example.com/x?y=1']))
            ->assertHasNoActionErrors();
        $this->relationManager()
            ->callAction(TestAction::make('create')->table(), $this->itemData(['title' => ['fa' => 'آرشیو'], 'link_type' => 'special', 'special' => SpecialMenuLink::Archive->value, 'url' => null]))
            ->assertHasNoActionErrors();

        $items = $this->menu->items()->orderBy('sort_order')->get();
        $this->assertCount(4, $items);
        $this->assertSame([1, 2, 3, 4], $items->pluck('sort_order')->all());
        $this->assertSame([Category::class, $category->id, null], [$items[0]->linkable_type, $items[0]->linkable_id, $items[0]->url]);
        $this->assertSame([Page::class, $page->id, null], [$items[1]->linkable_type, $items[1]->linkable_id, $items[1]->url]);
        $this->assertSame([null, null, 'https://example.com/x?y=1'], [$items[2]->linkable_type, $items[2]->linkable_id, $items[2]->url]);
        $this->assertSame([null, null, '/archive'], [$items[3]->linkable_type, $items[3]->linkable_id, $items[3]->url]);
        $this->assertSame(['category', 'page', 'custom', 'special'], $items->map(fn (MenuItem $item): string => $this->service()->linkTypeOf($item))->all());
    }

    public function test_every_special_link_is_available(): void
    {
        $this->assertSame(['/', '/archive', '/multimedia', '/newsletter'], array_keys(SpecialMenuLink::options()));

        foreach (SpecialMenuLink::cases() as $special) {
            $item = $this->service()->create($this->menu, $this->itemData(['link_type' => 'special', 'special' => $special->value, 'url' => null]));
            $this->assertSame($special->value, $item->url);
        }

        $this->expectException(AdminActionException::class);
        $this->service()->create($this->menu, $this->itemData(['link_type' => 'special', 'special' => '/admin', 'url' => null]));
    }

    public function test_dangerous_and_malformed_urls_are_rejected(): void
    {
        foreach ([
            'javascript:alert(1)',
            'JaVaScRiPt:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'vbscript:x',
            '//evil.example.com/x',
            '/\\evil.example.com',
            'http://good.example.com@evil.example.com',
            'ftp://example.com',
            'example.com/page',
            "/ok\nhttp://evil.example.com",
            '/with space',
            '',
        ] as $url) {
            try {
                $this->service()->create($this->menu, $this->itemData(['url' => $url]));
                $this->fail("آدرس باید رد شود: {$url}");
            } catch (AdminActionException) {
                $this->assertSame(0, $this->menu->items()->count(), $url);
            }
        }

        foreach (['/about', '/news/12/abc', 'https://example.com', 'http://example.com/a?b=1#c'] as $url) {
            $this->assertSame($url, MenuItemService::validatedUrl($url));
        }
    }

    public function test_form_shows_an_error_for_a_dangerous_url(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        $this->relationManager()
            ->callAction(TestAction::make('create')->table(), $this->itemData(['url' => 'javascript:alert(1)']))
            ->assertHasActionErrors(['url']);

        $this->assertSame(0, $this->menu->items()->count());
    }

    public function test_only_two_levels_and_no_loops(): void
    {
        $root = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'والد']]));
        $child = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'فرزند'], 'parent_id' => $root->id]));
        $other = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'دیگر']]));

        // سطح سوم رد می‌شود
        try {
            $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'نوه'], 'parent_id' => $child->id]));
            $this->fail('سطح سوم باید رد شود');
        } catch (AdminActionException) {
            $this->assertSame(3, $this->menu->items()->count());
        }

        // والد باید از همین منو باشد
        $footer = Menu::create(['location' => 'footer', 'title' => ['fa' => 'پاورقی']]);
        $foreign = $this->service()->create($footer, $this->itemData(['title' => ['fa' => 'بیرونی']]));
        $this->expectExceptionObject(new AdminActionException('آیتم والد انتخاب‌شده معتبر نیست.'));
        try {
            $this->service()->update($other, $this->itemData(['parent_id' => $foreign->id]));
        } finally {
            $this->assertNull($other->fresh()?->parent_id);
        }
    }

    public function test_item_cannot_be_its_own_parent_and_item_with_children_cannot_become_a_child(): void
    {
        $root = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'والد']]));
        $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'فرزند'], 'parent_id' => $root->id]));
        $other = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'دیگر']]));

        foreach ([[$root, $root->id], [$root, $other->id]] as [$item, $parentId]) {
            try {
                $this->service()->update($item, $this->itemData(['parent_id' => $parentId]));
                $this->fail('والد نامعتبر باید رد شود');
            } catch (AdminActionException) {
                $this->assertNull($item->fresh()?->parent_id);
            }
        }

        // آیتم بدون فرزند می‌تواند زیر آیتم دیگر برود و آخر گروه جدید قرار می‌گیرد
        $moved = $this->service()->update($other, $this->itemData(['title' => ['fa' => 'دیگر'], 'parent_id' => $root->id]));
        $this->assertSame($root->id, $moved->parent_id);
        $this->assertSame(2, $moved->sort_order);
    }

    public function test_up_down_moves_only_within_siblings_and_menu(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $a = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'الف']]));
        $b = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'ب']]));
        $childA1 = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'الف۱'], 'parent_id' => $a->id]));
        $childA2 = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'الف۲'], 'parent_id' => $a->id]));
        $footer = Menu::create(['location' => 'footer', 'title' => ['fa' => 'پاورقی']]);
        $foot = $this->service()->create($footer, $this->itemData(['title' => ['fa' => 'پایین']]));

        $this->relationManager()->callTableAction('moveDown', $a);
        $this->assertSame([2, 1], [$a->fresh()?->sort_order, $b->fresh()?->sort_order]);
        // فرزندان و منوی دیگر دست نخورده‌اند
        $this->assertSame([1, 2], [$childA1->fresh()?->sort_order, $childA2->fresh()?->sort_order]);
        $this->assertSame(1, $foot->fresh()?->sort_order);

        $this->relationManager()->callTableAction('moveUp', $childA2);
        $this->assertSame([2, 1], [$childA1->fresh()?->sort_order, $childA2->fresh()?->sort_order]);
        $this->assertSame([2, 1], [$a->fresh()?->sort_order, $b->fresh()?->sort_order]);
    }

    public function test_reorder_with_non_sibling_ids_is_rejected(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $a = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'الف']]));
        $b = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'ب']]));
        $child = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'فرزند'], 'parent_id' => $a->id]));
        $before = MenuItem::query()->pluck('sort_order', 'id')->all();

        foreach ([[$b->id, $child->id, $a->id], [$b->id], [$b->id, $a->id, 9999]] as $payload) {
            try {
                $this->service()->reorderWithinParent($this->menu, null, $payload);
                $this->fail('ترتیب ناهم‌والد باید رد شود');
            } catch (AdminActionException) {
                $this->assertSame($before, MenuItem::query()->pluck('sort_order', 'id')->all());
            }
        }

        // درخواست دستکاری‌شده‌ی Livewire هم اثری ندارد (reorder سراسری خاموش است)
        $this->relationManager()->call('reorderTable', [$child->id, $b->id, $a->id]);
        $this->assertSame($before, MenuItem::query()->pluck('sort_order', 'id')->all());

        $this->service()->reorderWithinParent($this->menu, null, [$b->id, $a->id]);
        $this->assertSame([1, 2], [$b->fresh()?->sort_order, $a->fresh()?->sort_order]);
    }

    public function test_toggle_active_and_cache_invalidation(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $item = $this->service()->create($this->menu, $this->itemData());
        $this->assertTrue($item->fresh()?->is_active);
        $cache = app(SiteCache::class);
        $version = $cache->version(SiteCache::GROUP_MENUS);

        $this->relationManager()->callTableAction('toggleActive', $item);

        $this->assertFalse($item->fresh()?->is_active);
        $this->assertNotSame($version, $cache->version(SiteCache::GROUP_MENUS));
    }

    public function test_menu_item_and_menu_changes_bump_only_the_menus_cache(): void
    {
        $cache = app(SiteCache::class);
        Cache::flush();
        $menus = $cache->version(SiteCache::GROUP_MENUS);
        $categories = $cache->version(SiteCache::GROUP_CATEGORIES);

        $item = $this->service()->create($this->menu, $this->itemData());
        $afterCreate = $cache->version(SiteCache::GROUP_MENUS);
        $this->assertNotSame($menus, $afterCreate);

        $item->delete();
        $afterDelete = $cache->version(SiteCache::GROUP_MENUS);
        $this->assertNotSame($afterCreate, $afterDelete);

        $this->menu->update(['title' => ['fa' => 'تغییر']]);
        $this->assertNotSame($afterDelete, $cache->version(SiteCache::GROUP_MENUS));
        $this->assertSame($categories, $cache->version(SiteCache::GROUP_CATEGORIES));
    }

    public function test_item_with_children_cannot_be_deleted(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $root = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'والد']]));
        $child = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => 'فرزند'], 'parent_id' => $root->id]));

        $this->relationManager()->callTableAction('delete', $root);
        $this->assertNotNull(MenuItem::query()->find($root->id));
        $this->assertSame($root->id, $child->fresh()?->parent_id);

        // لایه مدل هم قفل است (کنسول، API آینده)
        $this->assertFalse($root->delete());
        $this->assertStringContainsString('زیرآیتم', (string) $root->deletionBlockReason());

        $this->relationManager()->callTableAction('delete', $child);
        $this->relationManager()->callTableAction('delete', $root);
        $this->assertNull(MenuItem::query()->find($root->id));
    }

    public function test_title_is_required_and_cleaned_and_menu_title_is_editable(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        $item = $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => '<b>خانه</b>', 'en' => 'Home']]));
        $this->assertSame('خانه', $item->getTranslation('title', 'fa'));

        $this->expectException(AdminActionException::class);
        try {
            $this->service()->create($this->menu, $this->itemData(['title' => ['fa' => '', 'en' => 'Only']]));
        } finally {
            Livewire::test(EditMenu::class, ['record' => $this->menu->getKey()])
                ->fillForm(['title' => ['fa' => 'منوی جدید', 'en' => '']])
                ->call('save')
                ->assertHasNoFormErrors();
            $this->assertSame(['fa' => 'منوی جدید'], $this->menu->fresh()?->getTranslations('title'));
            $this->assertSame('header', $this->menu->fresh()?->location);
        }
    }

    public function test_reporter_cannot_use_the_item_manager(): void
    {
        $item = $this->service()->create($this->menu, $this->itemData());
        $reporter = $this->makePanelUser('reporter');

        $this->assertFalse($reporter->can('update', $item));
        $this->assertFalse($reporter->can('manage', MenuItem::class));
        $this->assertTrue($this->makePanelUser('editor')->can('manage', MenuItem::class));
    }
}
