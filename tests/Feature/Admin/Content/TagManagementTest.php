<?php

namespace Tests\Feature\Admin\Content;

use App\Enums\NewsStatus;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Resources\Tags\TagResource;
use App\Models\News;
use App\Models\Tag;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use App\Services\News\TagMerger;
use App\Services\News\TagService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** مدیریت برچسب‌ها: دسترسی، نامک دوزبانه، جستجو، ادغام و قفل حذف */
class TagManagementTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    private function makeTag(string $fa, ?string $en = null, ?string $slug = null): Tag
    {
        return Tag::create([
            'name' => array_filter(['fa' => $fa, 'en' => $en]),
            'slug' => $slug ?? $fa,
        ]);
    }

    public function test_only_editors_and_above_can_open_the_page(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(TagResource::canAccess());
        $this->get(TagResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(TagResource::canAccess(), $role);
            $this->get(TagResource::getUrl())->assertOk();
        }
    }

    public function test_create_builds_persian_slug_and_optional_english_slug(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(ManageTags::class)
            ->callAction(TestAction::make('create')->table(), ['name' => ['fa' => 'انتخابات ریاست جمهوری', 'en' => 'Presidential Election'], 'slug' => '', 'slug_en' => ''])
            ->assertHasNoActionErrors();

        $tag = Tag::query()->firstOrFail();
        $this->assertSame('انتخابات-ریاست-جمهوری', $tag->slug);
        $this->assertSame('presidential-election', $tag->slug_en);

        // بدون نام انگلیسی، نامک انگلیسی خالی می‌ماند
        Livewire::test(ManageTags::class)
            ->callAction(TestAction::make('create')->table(), ['name' => ['fa' => 'اقتصاد', 'en' => ''], 'slug' => '', 'slug_en' => 'ignored'])
            ->assertHasNoActionErrors();

        $this->assertNull(Tag::query()->where('slug', 'اقتصاد')->firstOrFail()->slug_en);
    }

    public function test_duplicate_name_or_slug_is_rejected(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $this->makeTag('ورزش', 'Sport');

        Livewire::test(ManageTags::class)
            ->callAction(TestAction::make('create')->table(), ['name' => ['fa' => 'ورزش'], 'slug' => ''])
            ->assertHasActionErrors(['name.fa']);

        Livewire::test(ManageTags::class)
            ->callAction(TestAction::make('create')->table(), ['name' => ['fa' => 'فوتبال'], 'slug' => 'ورزش'])
            ->assertHasActionErrors(['slug']);

        $this->assertSame(1, Tag::query()->count());
    }

    public function test_auto_slug_gets_numeric_suffix_when_taken(): void
    {
        $this->makeTag('علم', null, 'علم');

        $tag = app(TagService::class)->create(['name' => ['fa' => 'علم!']]);

        $this->assertSame('علم-2', $tag->slug);
    }

    public function test_edit_updates_names_and_clears_removed_english(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $tag = $this->makeTag('قدیمی', 'Old');

        Livewire::test(ManageTags::class)
            ->callTableAction('edit', $tag, ['name' => ['fa' => 'جدید', 'en' => ''], 'slug' => 'جدید', 'slug_en' => ''])
            ->assertHasNoTableActionErrors();

        $fresh = $tag->fresh();
        $this->assertSame(['fa' => 'جدید'], $fresh?->getTranslations('name'));
        $this->assertSame('جدید', $fresh?->slug);
        $this->assertNull($fresh?->slug_en);
    }

    public function test_search_matches_names_and_slugs(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $fa = $this->makeTag('زلزله', 'Quake');
        $en = $this->makeTag('اقتصاد', 'Economy');
        $slug = $this->makeTag('سیاست', null, 'special-slug');

        Livewire::test(ManageTags::class)
            ->searchTable('زلز')
            ->assertCanSeeTableRecords([$fa])
            ->assertCanNotSeeTableRecords([$en, $slug])
            ->searchTable('economy')
            ->assertCanSeeTableRecords([$en])
            ->assertCanNotSeeTableRecords([$fa, $slug])
            ->searchTable('special')
            ->assertCanSeeTableRecords([$slug])
            ->assertCanNotSeeTableRecords([$fa, $en]);
    }

    public function test_merge_moves_news_without_duplicates_and_removes_source(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $source = $this->makeTag('منبع');
        $target = $this->makeTag('مقصد');
        $onlySource = $this->makeNews($editor);
        $both = $this->makeNews($editor);
        $onlyTarget = $this->makeNews($editor);
        $onlySource->tags()->attach($source);
        $both->tags()->attach([$source->id, $target->id]);
        $onlyTarget->tags()->attach($target);
        $trashed = $this->makeNews($editor);
        $trashed->tags()->attach($source);
        $trashed->delete();

        $versionBefore = app(SiteCache::class)->version(SiteCache::GROUP_TAGS);

        Livewire::test(ManageTags::class)
            ->callTableAction('merge', $source, ['target_id' => $target->id])
            ->assertNotified('ادغام انجام شد');

        $this->assertNull(Tag::query()->find($source->id));
        $this->assertSame(0, DB::table('news_tag')->where('tag_id', $source->id)->count());
        foreach ([$onlySource, $both, $onlyTarget, $trashed] as $news) {
            $this->assertSame(1, DB::table('news_tag')->where('news_id', $news->id)->where('tag_id', $target->id)->count(), "خبر {$news->id}");
        }
        // هیچ ردیف تکراری ساخته نشد
        $this->assertSame(4, DB::table('news_tag')->count());

        $log = Activity::query()->where('log_name', 'tags')->where('event', 'merged')->firstOrFail();
        $this->assertSame($target->id, $log->subject_id);
        $this->assertSame($source->id, $log->properties->get('source_id'));
        $this->assertSame(2, $log->properties->get('moved_news'));
        $this->assertSame($editor->id, $log->causer_id);

        $this->assertNotSame($versionBefore, app(SiteCache::class)->version(SiteCache::GROUP_TAGS));
    }

    public function test_merge_is_atomic_when_target_is_missing(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $source = $this->makeTag('منبع');
        $news = $this->makeNews($editor);
        $news->tags()->attach($source);

        Livewire::test(ManageTags::class)->callTableAction('merge', $source, ['target_id' => 999999]);

        $this->assertNotNull(Tag::query()->find($source->id));
        $this->assertSame(1, DB::table('news_tag')->where('tag_id', $source->id)->count());
    }

    public function test_merge_rejects_same_tag_and_unauthorized_users(): void
    {
        $source = $this->makeTag('الف');
        $target = $this->makeTag('ب');

        $merger = app(TagMerger::class);

        try {
            $merger->merge($source, $source, $this->makePanelUser('editor'));
            $this->fail('ادغام در خودش');
        } catch (AdminActionException) {
            $this->assertNotNull(Tag::query()->find($source->id));
        }

        $this->expectException(AdminActionException::class);
        $merger->merge($source, $target, $this->makePanelUser('reporter'));
    }

    public function test_tag_with_news_cannot_be_deleted_but_empty_tag_can(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $used = $this->makeTag('پراستفاده');
        $empty = $this->makeTag('خالی');
        $this->makeNews($editor)->tags()->attach($used);

        Livewire::test(ManageTags::class)
            ->callTableAction('delete', $used)
            ->assertNotified();
        $this->assertNotNull(Tag::query()->find($used->id));

        Livewire::test(ManageTags::class)->callTableAction('delete', $empty);
        $this->assertNull(Tag::query()->find($empty->id));
    }

    public function test_tag_used_only_by_trashed_news_is_still_protected(): void
    {
        $editor = $this->makePanelUser('editor');
        $tag = $this->makeTag('در سطل');
        $news = $this->makeNews($editor, NewsStatus::Draft);
        $news->tags()->attach($tag);
        $news->delete();

        $this->assertFalse($tag->delete());
        $this->assertNotNull(Tag::query()->find($tag->id));
        $this->assertSame(1, DB::table('news_tag')->where('tag_id', $tag->id)->count());
    }

    public function test_bulk_delete_removes_only_unused_tags(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $used = $this->makeTag('پراستفاده');
        $empty = $this->makeTag('خالی');
        $this->makeNews($editor)->tags()->attach($used);

        Livewire::test(ManageTags::class)
            ->callTableBulkAction('delete', [$used, $empty])
            ->assertNotified();

        $this->assertNotNull(Tag::query()->find($used->id));
        $this->assertNull(Tag::query()->find($empty->id));
    }

    public function test_news_count_column_is_correct(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $tag = $this->makeTag('شمارش');
        foreach (range(1, 3) as $ignored) {
            $this->makeNews($editor)->tags()->attach($tag);
        }
        // خبر حذف‌شده در شمارش نمی‌آید
        News::query()->first()?->delete();

        Livewire::test(ManageTags::class)->assertTableColumnStateSet('news_count', '۲', $tag);
    }
}
