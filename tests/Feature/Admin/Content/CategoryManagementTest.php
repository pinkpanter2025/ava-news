<?php

namespace Tests\Feature\Admin\Content;

use App\Enums\NewsStatus;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Models\Category;
use App\Services\AdminActionException;
use App\Services\Categories\CategoryService;
use App\Services\News\CategoryOptions;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** مدیریت دسته‌ها: دسترسی، درخت دو سطحی، نامک، ترتیب، فعال/غیرفعال و قفل حذف */
class CategoryManagementTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_only_editors_and_above_can_open_the_page(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(CategoryResource::canAccess());
        $this->get(CategoryResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(CategoryResource::canAccess(), $role);
            $this->get(CategoryResource::getUrl())->assertOk();
        }
    }

    public function test_create_builds_slugs_from_names_and_appends_to_the_end(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $first = $this->makeCategory('اول');
        $first->update(['sort_order' => 5]);

        Livewire::test(ManageCategories::class)
            ->callAction(TestAction::make('create')->table(), ['name' => ['fa' => 'ورزش جهانی', 'en' => 'World Sport'], 'slug' => ['fa' => '', 'en' => ''], 'is_active' => true])
            ->assertHasNoActionErrors();

        $category = Category::query()->where('name->fa', 'ورزش جهانی')->firstOrFail();
        $this->assertSame('ورزش-جهانی', $category->getTranslation('slug', 'fa'));
        $this->assertSame('world-sport', $category->getTranslation('slug', 'en'));
        $this->assertSame(6, $category->sort_order);
    }

    public function test_name_without_english_has_no_english_slug(): void
    {
        $category = app(CategoryService::class)->create(['name' => ['fa' => 'اقتصاد', 'en' => null], 'is_active' => true]);

        $this->assertSame(['fa' => 'اقتصاد'], $category->getTranslations('slug'));
    }

    public function test_duplicate_manual_slug_is_rejected_with_persian_message_including_deleted_categories(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $existing = $this->makeCategory('سیاسی');
        $deleted = $this->makeCategory('حذف‌شده');
        $deleted->delete();

        foreach ([$existing, $deleted] as $category) {
            // هر بار کامپوننت تازه: بعد از خطای اعتبارسنجی، مودال قبلی باز می‌ماند
            Livewire::test(ManageCategories::class)
                ->callAction(TestAction::make('create')->table(), ['name' => ['fa' => 'تازه'], 'slug' => ['fa' => $category->getTranslation('slug', 'fa')], 'is_active' => true])
                ->assertHasActionErrors(['slug.fa']);
        }

        $this->assertSame(0, Category::query()->where('name->fa', 'تازه')->count());

        // سرور هم جدا از فرم رد می‌کند
        $this->expectException(AdminActionException::class);
        app(CategoryService::class)->create(['name' => ['fa' => 'تازه'], 'slug' => ['fa' => $existing->getTranslation('slug', 'fa')]]);
    }

    public function test_generated_duplicate_slug_gets_numeric_suffix(): void
    {
        $service = app(CategoryService::class);
        $service->create(['name' => ['fa' => 'علم']]);
        $second = $service->create(['name' => ['fa' => 'علم']]);

        $this->assertSame('علم-2', $second->getTranslation('slug', 'fa'));
    }

    public function test_depth_is_limited_to_two_levels_and_loops_are_impossible(): void
    {
        $service = app(CategoryService::class);
        $root = $service->create(['name' => ['fa' => 'ریشه']]);
        $child = $service->create(['name' => ['fa' => 'فرزند'], 'parent_id' => $root->id]);
        $this->assertSame($root->id, $child->parent_id);

        // نوه: والد زیردسته است
        try {
            $service->create(['name' => ['fa' => 'نوه'], 'parent_id' => $child->id]);
            $this->fail('عمق سه‌سطحی نباید ساخته شود');
        } catch (AdminActionException $exception) {
            $this->assertStringContainsString('دو سطح', $exception->getMessage());
        }

        // والد خودش
        try {
            $service->update($root, ['name' => ['fa' => 'ریشه'], 'parent_id' => $root->id]);
            $this->fail('والد خودش');
        } catch (AdminActionException $exception) {
            $this->assertStringContainsString('والد خودش', $exception->getMessage());
        }

        // والد = فرزند خودش (حلقه): فرزند والد نمی‌شود چون سطح دوم است
        try {
            $service->update($root, ['name' => ['fa' => 'ریشه'], 'parent_id' => $child->id]);
            $this->fail('حلقه');
        } catch (AdminActionException) {
            $this->assertNull($root->fresh()?->parent_id);
        }

        // دسته‌ای که زیردسته دارد زیردسته‌ی دسته دیگر نمی‌شود
        $other = $service->create(['name' => ['fa' => 'دیگر']]);
        $this->expectException(AdminActionException::class);
        $service->update($root, ['name' => ['fa' => 'ریشه'], 'parent_id' => $other->id]);
    }

    public function test_parent_options_only_list_root_categories_except_self(): void
    {
        $root = $this->makeCategory('اصلی');
        $other = $this->makeCategory('دیگر');
        $child = $this->makeCategory('زیر', $root->id);

        $options = app(CategoryService::class)->parentOptions($root);

        $this->assertSame([$other->id], array_keys($options));
        $this->assertArrayNotHasKey($child->id, app(CategoryService::class)->parentOptions());
    }

    public function test_editing_keeps_existing_slug_and_updates_translations(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $category = $this->makeCategory('قدیمی');

        Livewire::test(ManageCategories::class)
            ->callTableAction('edit', $category, [
                'name' => ['fa' => 'جدید', 'en' => ''],
                'slug' => ['fa' => $category->getTranslation('slug', 'fa'), 'en' => ''],
                'is_active' => true,
            ])
            ->assertHasNoTableActionErrors();

        $fresh = $category->fresh();
        $this->assertSame(['fa' => 'جدید'], $fresh?->getTranslations('name'));
        $this->assertSame('dasteh-1', $fresh?->getTranslation('slug', 'fa'));
    }

    public function test_category_with_news_cannot_be_deleted_even_when_news_is_trashed(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $category = $this->makeCategory('پرخبر');
        $news = $this->makeNews($editor, NewsStatus::Draft, ['category_id' => $category->id]);

        Livewire::test(ManageCategories::class)
            ->callTableAction('delete', $category)
            ->assertNotified();
        $this->assertNotNull($category->fresh(), 'دسته نباید حذف شود');
        $this->assertFalse($category->fresh()?->trashed());

        // خبر حذف‌شده هم مانع است
        $news->delete();
        Livewire::test(ManageCategories::class)->callTableAction('delete', $category);
        $this->assertFalse($category->fresh()?->trashed());

        $reason = $category->deletionBlockReason();
        $this->assertNotNull($reason);
        $this->assertStringContainsString('خبر', (string) $reason);
    }

    public function test_category_with_children_cannot_be_deleted(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $parent = $this->makeCategory('والد');
        $this->makeCategory('فرزند', $parent->id);

        Livewire::test(ManageCategories::class)->callTableAction('delete', $parent);

        $this->assertFalse($parent->fresh()?->trashed());
        $this->assertStringContainsString('زیردسته', (string) $parent->deletionBlockReason());
    }

    public function test_model_level_guard_blocks_deletion_outside_the_panel(): void
    {
        $editor = $this->makePanelUser('editor');
        $category = $this->makeCategory('محافظت‌شده');
        $this->makeNews($editor, NewsStatus::Draft, ['category_id' => $category->id]);

        $this->assertFalse($category->delete());
        $this->assertFalse($category->fresh()?->trashed());
    }

    public function test_empty_category_is_soft_deleted_and_can_be_restored(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $category = $this->makeCategory('خالی');

        $component = Livewire::test(ManageCategories::class)->callTableAction('delete', $category);

        $this->assertTrue($category->fresh()?->trashed());
        $this->assertNotNull(Category::withTrashed()->find($category->id));

        $component->callTableAction('restore', $category->fresh());
        $this->assertFalse($category->fresh()?->trashed());
    }

    public function test_bulk_delete_removes_only_empty_categories_and_reports_the_rest(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $empty = $this->makeCategory('خالی');
        $withNews = $this->makeCategory('خبردار');
        $this->makeNews($editor, NewsStatus::Draft, ['category_id' => $withNews->id]);

        Livewire::test(ManageCategories::class)
            ->callTableBulkAction('delete', [$empty, $withNews])
            ->assertNotified();

        $this->assertTrue($empty->fresh()?->trashed());
        $this->assertFalse($withNews->fresh()?->trashed());
    }

    public function test_force_delete_is_only_for_super_admin_and_still_blocked_with_news(): void
    {
        $editor = $this->makePanelUser('editor');
        $trashed = $this->makeCategory('موقت');
        $trashed->delete();

        $this->actingAs($editor, 'admin');
        Livewire::test(ManageCategories::class)
            ->filterTable('trashed', true)
            ->assertTableActionHidden('forceDelete', $trashed);

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(ManageCategories::class)
            ->filterTable('trashed', true)
            ->callTableAction('forceDelete', $trashed);
        $this->assertNull(Category::withTrashed()->find($trashed->id));

        // دسته‌ای که خبر (حتی حذف‌شده) دارد حذف دائمی هم نمی‌شود
        $withNews = $this->makeCategory('خبردار');
        $this->makeNews($editor, NewsStatus::Draft, ['category_id' => $withNews->id])->delete();
        $this->assertNotNull($withNews->deletionBlockReason(permanent: true));
        $this->assertFalse($withNews->forceDelete());
        $this->assertNotNull(Category::withTrashed()->find($withNews->id));
    }

    /** @return array{0: Category, 1: Category, 2: Category, 3: Category} ریشه الف و ب، فرزندان الف */
    private function makeTree(): array
    {
        $first = $this->makeCategory('الف');
        $second = $this->makeCategory('ب');
        $childA = $this->makeCategory('فرزند الف', $first->id);
        $childB = $this->makeCategory('فرزند ب', $first->id);
        foreach ([$first, $second, $childA, $childB] as $index => $category) {
            $category->update(['sort_order' => $index + 1]);
        }

        return [$first, $second, $childA, $childB];
    }

    public function test_up_down_actions_move_only_within_the_same_parent(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        [$first, $second, $childA, $childB] = $this->makeTree();

        // ریشه الف یک جا پایین می‌رود؛ فقط ریشه‌ها جابه‌جا می‌شوند و فرزندان دست نمی‌خورند
        Livewire::test(ManageCategories::class)->callTableAction('moveDown', $first);
        $orders = Category::query()->pluck('sort_order', 'id');
        $this->assertSame(1, $orders[$second->id]);
        $this->assertSame(2, $orders[$first->id]);
        $this->assertSame(3, $orders[$childA->id]);
        $this->assertSame(4, $orders[$childB->id]);

        // فرزند ب بالا می‌رود و فقط با هم‌والد خودش (فرزند الف) جابه‌جا می‌شود
        Livewire::test(ManageCategories::class)->callTableAction('moveUp', $childB);
        $orders = Category::query()->pluck('sort_order', 'id');
        $this->assertSame(1, $orders[$childB->id]);
        $this->assertSame(2, $orders[$childA->id]);
        $this->assertSame(1, $orders[$second->id]);
        $this->assertSame(2, $orders[$first->id]);

        // اول گروه که بالا برود، چیزی عوض نمی‌شود
        Livewire::test(ManageCategories::class)->callTableAction('moveUp', $childB);
        $this->assertSame(1, Category::query()->find($childB->id)?->sort_order);
    }

    public function test_reorder_with_non_sibling_ids_is_rejected_and_nothing_changes(): void
    {
        [$first, $second, $childA] = $this->makeTree();
        $before = Category::query()->pluck('sort_order', 'id')->all();

        foreach ([
            [$second->id, $childA->id, $first->id], // فرزند بین ریشه‌ها
            [$second->id], // ناقص
            [$second->id, $first->id, $first->id], // تکراری
            [$second->id, $first->id, 9999], // ناموجود
        ] as $payload) {
            try {
                app(CategoryService::class)->reorderWithinParent(null, $payload);
                $this->fail('ترتیب ناهم‌والد باید رد شود');
            } catch (AdminActionException) {
                $this->assertSame($before, Category::query()->pluck('sort_order', 'id')->all());
            }
        }

        // ترتیب کامل هم‌والدها پذیرفته می‌شود
        app(CategoryService::class)->reorderWithinParent(null, [$second->id, $first->id]);
        $this->assertSame(1, $second->fresh()?->sort_order);
        $this->assertSame(2, $first->fresh()?->sort_order);
    }

    public function test_livewire_reorder_payload_is_ignored_because_global_reordering_is_off(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        [$first, $second, $childA, $childB] = $this->makeTree();
        $before = Category::query()->pluck('sort_order', 'id')->all();

        // درخواست دستکاری‌شده‌ی Livewire با شناسه‌های ناهم‌والد هیچ اثری ندارد
        Livewire::test(ManageCategories::class)
            ->call('reorderTable', [$childB->id, $second->id, $childA->id, $first->id]);

        $this->assertSame($before, Category::query()->pluck('sort_order', 'id')->all());
    }

    public function test_reorder_is_not_allowed_without_permission(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');

        $this->assertFalse($reporter->can('reorder', Category::class));
    }

    public function test_toggle_hides_children_in_public_scope_without_touching_their_flag(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $parent = $this->makeCategory('والد');
        $child = $this->makeCategory('فرزند', $parent->id);
        $solo = $this->makeCategory('مستقل');

        $this->assertEqualsCanonicalizing([$parent->id, $child->id, $solo->id], Category::publiclyVisible()->pluck('id')->all());

        Livewire::test(ManageCategories::class)->callTableAction('toggleActive', $parent);

        $this->assertFalse($parent->fresh()?->is_active);
        // ستون فرزند دست نخورده، ولی در سایت دیده نمی‌شود
        $this->assertTrue($child->fresh()?->is_active);
        $this->assertEqualsCanonicalizing([$solo->id], Category::publiclyVisible()->pluck('id')->all());

        // فعال شدن دوباره والد، فرزند را همان‌طور که بود برمی‌گرداند
        Livewire::test(ManageCategories::class)->callTableAction('toggleActive', $parent->fresh());
        $this->assertEqualsCanonicalizing([$parent->id, $child->id, $solo->id], Category::publiclyVisible()->pluck('id')->all());
    }

    public function test_child_of_trashed_parent_is_hidden_publicly(): void
    {
        $parent = $this->makeCategory('والد');
        $child = $this->makeCategory('فرزند', $parent->id);
        $parent->delete();

        // والد خالی از خبر بود؛ ولی فرزند دارد، پس حذف نرم از طریق مدل رد می‌شود
        $this->assertFalse($parent->fresh()?->trashed());
        $this->assertContains($child->id, Category::publiclyVisible()->pluck('id')->all());

        // حذف مستقیم رکورد والد (شبیه‌سازی) فرزند را از سایت پنهان می‌کند
        Category::withoutEvents(fn () => $parent->delete());
        $this->assertNotContains($child->id, Category::publiclyVisible()->pluck('id')->all());
    }

    public function test_news_form_category_options_skip_children_of_inactive_parents(): void
    {
        $parent = $this->makeCategory('والد');
        $child = $this->makeCategory('فرزند', $parent->id);
        $this->makeCategory('مستقل');
        $parent->update(['is_active' => false]);

        $options = app(CategoryOptions::class)->forSelect();

        $this->assertArrayNotHasKey($parent->id, $options);
        $this->assertArrayNotHasKey($child->id, $options);
        $this->assertCount(1, $options);
    }

    public function test_list_shows_tree_order_and_news_count_without_n_plus_one(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $rootB = $this->makeCategory('ب');
        $rootA = $this->makeCategory('الف');
        $rootA->update(['sort_order' => 0]);
        $rootB->update(['sort_order' => 1]);
        $child = $this->makeCategory('زیر', $rootB->id);
        $this->makeNews($editor, NewsStatus::Draft, ['category_id' => $child->id]);
        $this->makeNews($editor, NewsStatus::Draft, ['category_id' => $child->id]);

        $component = Livewire::test(ManageCategories::class)
            ->assertCanSeeTableRecords([$rootA, $rootB, $child], inOrder: true)
            ->assertTableColumnStateSet('news_count', '۲', $child);

        // تعداد کوئری با افزایش دسته‌ها زیاد نمی‌شود
        foreach (range(1, 8) as $i) {
            $this->makeCategory("دسته {$i}", $rootB->id);
        }
        DB::enableQueryLog();
        $component->call('$refresh');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(25, $queries);
    }

    public function test_panel_form_saves_the_home_style_and_empty_means_auto(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(ManageCategories::class)
            ->callAction(TestAction::make('create')->table(), ['name' => ['fa' => 'سبک‌دار', 'en' => ''], 'slug' => ['fa' => '', 'en' => ''], 'is_active' => true, 'home_style' => 'mosaic'])
            ->assertHasNoActionErrors();
        $category = Category::query()->where('name->fa', 'سبک‌دار')->firstOrFail();
        $this->assertSame('mosaic', $category->home_style?->value);

        Livewire::test(ManageCategories::class)
            ->callAction(TestAction::make('edit')->table($category), ['name' => ['fa' => 'سبک‌دار', 'en' => ''], 'slug' => ['fa' => 'سبک-دار', 'en' => ''], 'is_active' => true, 'home_style' => null])
            ->assertHasNoActionErrors();
        $this->assertNull($category->fresh()?->home_style);
    }
}
