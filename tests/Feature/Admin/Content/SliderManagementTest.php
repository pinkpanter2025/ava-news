<?php

namespace Tests\Feature\Admin\Content;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\CreateNews;
use App\Filament\Resources\News\Pages\EditNews;
use App\Filament\Resources\Slider\Pages\ManageSliderItems;
use App\Filament\Resources\Slider\SliderItemResource;
use App\Models\News;
use App\Models\SliderItem;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use App\Services\News\NewsFormData;
use App\Services\News\NewsWorkflow;
use App\Services\SettingService;
use App\Services\Slider\SliderService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** مدیریت اسلایدر: افزودن فقط خبر منتشرشده‌ی دارای تصویر، سقف، انقضا و کلید فرم خبر */
class SliderManagementTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    private function makePublished(User $author, array $overrides = []): News
    {
        return $this->makeNews($author, NewsStatus::Published, $overrides + ['published_at' => now()->subHour()]);
    }

    public function test_only_editors_and_above_can_open_the_page(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(SliderItemResource::canAccess());
        $this->get(SliderItemResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(SliderItemResource::canAccess(), $role);
            $this->get(SliderItemResource::getUrl())->assertOk();
        }
    }

    public function test_published_news_with_image_can_be_added_at_the_end(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $first = $this->makePublished($editor);
        $second = $this->makePublished($editor);
        $versionBefore = app(SiteCache::class)->version(SiteCache::GROUP_SLIDER);

        $component = Livewire::test(ManageSliderItems::class);
        $component->callAction(TestAction::make('create')->table(), ['news_id' => $first->id, 'active_until' => null])->assertHasNoActionErrors();
        Livewire::test(ManageSliderItems::class)
            ->callAction(TestAction::make('create')->table(), ['news_id' => $second->id, 'active_until' => now()->addDays(2)->toDateTimeString()])
            ->assertHasNoActionErrors();

        $items = SliderItem::query()->orderBy('sort_order')->get();
        $this->assertSame([$first->id, $second->id], $items->pluck('news_id')->all());
        $this->assertSame([1, 2], $items->pluck('sort_order')->all());
        $this->assertNull($items[0]->active_until);
        $this->assertNotNull($items[1]->active_until);
        $this->assertNotSame($versionBefore, app(SiteCache::class)->version(SiteCache::GROUP_SLIDER));
    }

    public function test_draft_news_and_news_without_image_are_rejected_server_side(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $draft = $this->makeNews($editor, NewsStatus::Draft);
        $noImage = $this->makePublished($editor);
        // خبر منتشرشده‌ای که تصویرش از دیتابیس رفته (داده قدیمی) با کوئری مستقیم
        DB::table('news')->where('id', $noImage->id)->update(['featured_media_id' => null]);
        $scheduled = $this->makeNews($editor, NewsStatus::Scheduled);

        foreach ([$draft, $noImage, $scheduled] as $news) {
            Livewire::test(ManageSliderItems::class)
                ->callAction(TestAction::make('create')->table(), ['news_id' => $news->id])
                ->assertNotified();
        }

        $this->assertSame(0, SliderItem::query()->count());
        $this->assertNotContains($draft->id, app(SliderService::class)->eligibleNews()->pluck('id')->all());
        $this->assertNotContains($noImage->id, app(SliderService::class)->eligibleNews()->pluck('id')->all());
    }

    public function test_duplicate_active_news_is_rejected_but_expired_slide_is_reactivated(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makePublished($editor);
        $service = app(SliderService::class);

        $item = $service->add($news->id);
        $this->assertNotContains($news->id, $service->eligibleNews()->pluck('id')->all());

        try {
            $service->add($news->id);
            $this->fail('خبر تکراری نباید دوباره اضافه شود');
        } catch (AdminActionException $exception) {
            $this->assertStringContainsString('هم‌اکنون', $exception->getMessage());
        }
        $this->assertSame(1, SliderItem::query()->count());

        // بعد از انقضا همان ردیف دوباره فعال می‌شود، نه ردیف تکراری
        $item->update(['active_until' => now()->subMinute()]);
        $again = $service->add($news->id);

        $this->assertSame($item->id, $again->id);
        $this->assertSame(1, SliderItem::query()->count());
        $this->assertNull($again->fresh()?->active_until);
    }

    public function test_past_end_date_is_rejected(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makePublished($editor);

        $this->expectException(AdminActionException::class);
        app(SliderService::class)->add($news->id, now()->subMinute());
    }

    public function test_warning_when_active_slides_exceed_slider_count_but_adding_is_allowed(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        app(SettingService::class)->set('slider_count', 2);

        foreach (range(1, 3) as $ignored) {
            Livewire::test(ManageSliderItems::class)
                ->callAction(TestAction::make('create')->table(), ['news_id' => $this->makePublished($editor)->id])
                ->assertHasNoActionErrors();
        }

        $this->assertSame(3, SliderItem::query()->count());
        $this->assertNotNull(app(SliderService::class)->overLimitWarning());
        Livewire::test(ManageSliderItems::class)->assertSee('بیشتر است');

        app(SettingService::class)->set('slider_count', 5);
        $this->assertNull(app(SliderService::class)->overLimitWarning());
    }

    public function test_site_scope_respects_limit_order_expiry_and_news_state(): void
    {
        $editor = $this->makePanelUser('editor');
        app(SettingService::class)->set('slider_count', 2);
        $service = app(SliderService::class);

        $a = $this->makePublished($editor);
        $b = $this->makePublished($editor);
        $c = $this->makePublished($editor);
        $expired = $this->makePublished($editor);
        $draftLater = $this->makePublished($editor);
        $deleted = $this->makePublished($editor);

        $service->add($expired->id);
        $service->add($draftLater->id);
        $service->add($deleted->id);
        $service->add($a->id);
        $service->add($b->id);
        $service->add($c->id);

        SliderItem::query()->where('news_id', $expired->id)->update(['active_until' => now()->subMinute()]);
        $draftLater->forceFill(['status' => NewsStatus::Draft])->save();
        $deleted->delete();

        // سه اسلاید معتبر مانده؛ سایت فقط دو تای اول را (به ترتیب) نشان می‌دهد
        $this->assertSame([$a->id, $b->id], SliderItem::forSite()->get()->pluck('news_id')->all());
        // هیچ اسلایدی حذف نشده، حتی منقضی و مخفی‌ها
        $this->assertSame(6, SliderItem::query()->count());

        // با بالا رفتن سقف، سومی هم دیده می‌شود
        app(SettingService::class)->set('slider_count', 10);
        $this->assertSame([$a->id, $b->id, $c->id], SliderItem::forSite()->get()->pluck('news_id')->all());
    }

    public function test_expired_slide_is_listed_as_expired_not_deleted(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makePublished($editor);
        $live = $this->makePublished($editor);
        $expiredItem = SliderItem::create(['news_id' => $news->id, 'sort_order' => 1, 'active_until' => now()->subDay()]);
        $liveItem = SliderItem::create(['news_id' => $live->id, 'sort_order' => 2, 'active_until' => now()->addDay()]);

        $this->assertFalse(SliderItem::query()->active()->whereKey($expiredItem->id)->exists());
        $this->assertTrue(SliderItem::query()->active()->whereKey($liveItem->id)->exists());

        Livewire::test(ManageSliderItems::class)
            ->assertCanSeeTableRecords([$expiredItem, $liveItem])
            ->assertTableColumnStateSet('state', 'منقضی', $expiredItem)
            ->assertTableColumnStateSet('state', 'فعال', $liveItem);
    }

    public function test_drag_and_drop_reorder_saves_order_and_refreshes_cache(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $items = collect(range(1, 3))->map(fn (int $i): SliderItem => SliderItem::create([
            'news_id' => $this->makePublished($editor)->id,
            'sort_order' => $i,
        ]));
        $versionBefore = app(SiteCache::class)->version(SiteCache::GROUP_SLIDER);

        Livewire::test(ManageSliderItems::class)
            ->call('reorderTable', [$items[2]->id, $items[0]->id, $items[1]->id]);

        $this->assertSame([$items[2]->id, $items[0]->id, $items[1]->id], SliderItem::query()->orderBy('sort_order')->pluck('id')->all());
        $this->assertNotSame($versionBefore, app(SiteCache::class)->version(SiteCache::GROUP_SLIDER));
    }

    public function test_edit_end_date_and_delete_remove_only_the_slide(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makePublished($editor);
        $item = app(SliderService::class)->add($news->id);

        Livewire::test(ManageSliderItems::class)
            ->callTableAction('edit', $item, ['active_until' => now()->addDays(3)->toDateTimeString()])
            ->assertHasNoTableActionErrors();
        $this->assertNotNull($item->fresh()?->active_until);

        Livewire::test(ManageSliderItems::class)->callTableAction('delete', $item);
        $this->assertSame(0, SliderItem::query()->count());
        $this->assertNotNull(News::query()->find($news->id));
    }

    public function test_news_form_toggle_adds_and_deactivates_without_deleting(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makePublished($editor);
        $versionBefore = app(SiteCache::class)->version(SiteCache::GROUP_SLIDER);

        $this->saveNewsForm($news, $editor, ['show_in_slider' => true]);

        $this->assertSame(1, SliderItem::query()->active()->where('news_id', $news->id)->count());
        $this->assertNotSame($versionBefore, app(SiteCache::class)->version(SiteCache::GROUP_SLIDER));

        // روشن بودن دوباره ردیف تکراری نمی‌سازد
        $this->saveNewsForm($news->fresh() ?? $news, $editor, ['show_in_slider' => true]);
        $this->assertSame(1, SliderItem::query()->count());

        $this->saveNewsForm($news->fresh() ?? $news, $editor, ['show_in_slider' => false]);
        $this->assertSame(1, SliderItem::query()->count(), 'اسلاید نباید حذف شود');
        $this->assertSame(0, SliderItem::query()->active()->count());
        $this->assertTrue(SliderItem::query()->firstOrFail()->isExpired());

        // روشن کردن دوباره همان اسلاید را فعال می‌کند
        $this->saveNewsForm($news->fresh() ?? $news, $editor, ['show_in_slider' => true]);
        $this->assertSame(1, SliderItem::query()->count());
        $this->assertSame(1, SliderItem::query()->active()->count());
    }

    public function test_toggle_on_draft_news_is_saved_and_news_enters_slider_when_published(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $draft = $this->makeNews($editor, NewsStatus::Draft);

        $this->saveNewsForm($draft, $editor, ['show_in_slider' => true]);

        // هنوز منتشر نشده: تیک ذخیره می‌شود ولی اسلایدی ساخته نمی‌شود
        $this->assertTrue($draft->fresh()?->show_in_slider);
        $this->assertSame(0, SliderItem::query()->count());

        // انتشار دستی: خودکار وارد اسلایدر می‌شود
        app(NewsWorkflow::class)->publish($draft->fresh() ?? $draft, $editor);

        $this->assertSame(1, SliderItem::query()->active()->where('news_id', $draft->id)->count());
    }

    public function test_scheduled_news_with_toggle_enters_slider_when_the_command_publishes_it(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Draft);
        $this->saveNewsForm($news, $editor, ['show_in_slider' => true]);
        app(NewsWorkflow::class)->schedule($news->fresh() ?? $news, $editor, now()->addHour());
        $this->assertSame(0, SliderItem::query()->count());

        $this->travel(2)->hours();
        app(NewsWorkflow::class)->publishDue($news->id);

        $this->assertSame(1, SliderItem::query()->active()->where('news_id', $news->id)->count());
    }

    public function test_news_without_the_toggle_never_enters_slider_on_publish(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Draft);

        app(NewsWorkflow::class)->publish($news, $editor);

        $this->assertSame(0, SliderItem::query()->count());
        $this->assertFalse($news->fresh()?->show_in_slider);
    }

    public function test_unchecking_after_publish_turns_the_slide_off_without_deleting_it(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Draft);
        $this->saveNewsForm($news, $editor, ['show_in_slider' => true]);
        app(NewsWorkflow::class)->publish($news->fresh() ?? $news, $editor);

        $this->saveNewsForm($news->fresh() ?? $news, $editor, ['show_in_slider' => false]);

        $this->assertSame(1, SliderItem::query()->count());
        $this->assertSame(0, SliderItem::query()->active()->count());
        $this->assertFalse($news->fresh()?->show_in_slider);

        // ویرایش عادی بعدی، اسلاید خاموش را دوباره روشن نمی‌کند
        $this->saveNewsForm($news->fresh() ?? $news, $editor, ['show_in_slider' => false, 'lead' => ['fa' => 'چکیده تازه', 'en' => '']]);
        $this->assertSame(0, SliderItem::query()->active()->count());
    }

    public function test_slider_page_changes_keep_the_news_toggle_in_sync(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makePublished($editor);

        $item = app(SliderService::class)->add($news->id);
        $this->assertTrue($news->fresh()?->show_in_slider);

        app(SliderService::class)->setVisibility($news, false);
        $this->assertFalse($news->fresh()?->show_in_slider);
        $this->assertTrue($item->fresh()?->isExpired());
    }

    public function test_toggle_is_visible_on_create_and_edit_for_editors_but_hidden_for_reporters(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');
        $news = $this->makeNews($reporter, NewsStatus::Draft);

        Livewire::test(CreateNews::class)->assertFormFieldHidden('show_in_slider');
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])->assertFormFieldHidden('show_in_slider');

        // درخواست دستکاری‌شده خبرنگار بی‌اثر است
        $this->saveNewsForm($news, $reporter, ['show_in_slider' => true]);
        $this->assertFalse($news->fresh()?->show_in_slider);

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(CreateNews::class)->assertFormFieldVisible('show_in_slider')->assertFormFieldEnabled('show_in_slider');
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])->assertFormFieldVisible('show_in_slider')->assertFormFieldEnabled('show_in_slider');
    }

    public function test_slider_changes_do_not_run_for_news_leaving_published_state_in_site_scope(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makePublished($editor);
        app(SliderService::class)->add($news->id);
        $this->assertSame(1, SliderItem::forSite()->count());

        $news->forceFill(['status' => NewsStatus::Rejected])->save();

        $this->assertSame(0, SliderItem::forSite()->count());
        $this->assertSame(1, SliderItem::query()->count());
    }

    /**
     * ذخیره فرم خبر از مسیر سرور (مثل صفحه ویرایش) با داده‌ی فعلی خبر.
     *
     * @param  array<string, mixed>  $extra
     */
    private function saveNewsForm(News $news, User $actor, array $extra): void
    {
        $news->load('featuredMedia');

        app(NewsFormData::class)->save($news, [
            'title' => $news->getTranslations('title'),
            'slug' => $news->getTranslations('slug'),
            'body' => $news->getTranslations('body'),
            'category_id' => $news->category_id,
            'type' => 'text',
            'featured_image' => $news->featuredMedia?->path,
            'is_breaking' => false,
            'published_at' => $news->published_at?->toDateTimeString(),
            'author_id' => $news->author_id,
        ] + $extra, $actor);
    }
}
