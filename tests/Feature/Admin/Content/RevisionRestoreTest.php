<?php

namespace Tests\Feature\Admin\Content;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\CreateNews;
use App\Filament\Resources\News\Pages\EditNews;
use App\Filament\Resources\News\RelationManagers\RevisionsRelationManager;
use App\Models\News;
use App\Models\Revision;
use App\Models\Tag;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use App\Services\News\RevisionRecorder;
use App\Services\News\RevisionRestorer;
use App\Support\Admin\RevisionPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** تاریخچه خبر: ثبت برچسب‌ها در نسخه و بازگردانی امن نسخه (فقط محتوا، بدون از دست رفتن داده) */
class RevisionRestoreTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    private function makeTag(string $name): Tag
    {
        return Tag::create(['name' => ['fa' => $name], 'slug' => $name]);
    }

    /**
     * یک نسخه دستی با داده‌ی دلخواه (روی عکس فعلی خبر).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function makeRevision(News $news, array $overrides = [], bool $withTags = true, array $tagIds = []): Revision
    {
        $snapshot = app(RevisionRecorder::class)->snapshot($news);
        unset($snapshot[RevisionRecorder::TAGS_KEY]);

        if ($withTags) {
            $snapshot[RevisionRecorder::TAGS_KEY] = $tagIds;
        }

        return Revision::create([
            'news_id' => $news->id,
            'user_id' => null,
            'data' => $overrides + $snapshot + [RevisionRecorder::CHANGED_KEY => []],
        ]);
    }

    private function livePublishedNews(User $author): News
    {
        return $this->makeNews($author, NewsStatus::Published, [
            'published_at' => now()->subDay(),
            'is_breaking' => true,
            'title' => ['fa' => 'تیتر فعلی', 'en' => 'Current title'],
            'body' => ['fa' => '<p>متن فعلی</p>', 'en' => '<p>current</p>'],
            'slug' => ['fa' => 'jari', 'en' => 'current'],
        ]);
    }

    public function test_new_revisions_store_tag_ids_in_the_same_revision_as_the_save(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $category = $this->makeCategory();
        $tagA = $this->makeTag('الف');
        $tagB = $this->makeTag('ب');

        // ساخت خبر با برچسب: نسخه اول با برچسب‌ها تکمیل می‌شود (نه نسخه دوم)
        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['tags' => [$tagA->id, $tagB->id]]))
            ->call('create')
            ->assertHasNoFormErrors();

        $news = News::query()->firstOrFail();
        $this->assertSame(1, Revision::query()->where('news_id', $news->id)->count());
        $this->assertSame([$tagA->id, $tagB->id], Revision::query()->firstOrFail()->data['tag_ids']);

        // تغییر متن و برچسب با هم: فقط یک نسخه تازه، با هر دو تغییر
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['title' => ['fa' => 'تیتر دوم'], 'tags' => [$tagA->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(2, Revision::query()->where('news_id', $news->id)->count());
        $latest = Revision::query()->latest('id')->firstOrFail();
        $this->assertSame([$tagA->id], $latest->data['tag_ids']);
        $this->assertContains('title', $latest->data[RevisionRecorder::CHANGED_KEY]);
        $this->assertContains('tag_ids', $latest->data[RevisionRecorder::CHANGED_KEY]);

        // فقط برچسب عوض شود: نسخه تازه با «تغییر: برچسب‌ها»
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['tags' => [$tagA->id, $tagB->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(3, Revision::query()->where('news_id', $news->id)->count());
        $this->assertSame(['tag_ids'], Revision::query()->latest('id')->firstOrFail()->data[RevisionRecorder::CHANGED_KEY]);

        // ذخیره بدون تغییر نسخه نمی‌سازد
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])->call('save')->assertHasNoFormErrors();
        $this->assertSame(3, Revision::query()->where('news_id', $news->id)->count());
    }

    public function test_presenter_shows_tag_names_and_marks_old_revisions_as_not_recorded(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);
        $tag = $this->makeTag('اقتصاد');

        $withTags = $this->makeRevision($news, tagIds: [$tag->id]);
        $withoutTags = $this->makeRevision($news, withTags: false);

        $row = fn (Revision $revision): array => collect(RevisionPresenter::rows($revision))->firstWhere('label', 'برچسب‌ها');

        $this->assertSame('اقتصاد', $row($withTags)['fa']);
        $this->assertSame('ثبت نشده', $row($withoutTags)['fa']);
    }

    public function test_restore_button_is_only_for_editors_and_above(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($reporter);
        $revision = $this->makeRevision($news);
        $params = ['ownerRecord' => $news, 'pageClass' => EditNews::class];

        $this->actingAs($reporter, 'admin');
        Livewire::test(RevisionsRelationManager::class, $params)->assertTableActionHidden('restore', $revision);
        try {
            app(RevisionRestorer::class)->restore($revision, $reporter);
            $this->fail('خبرنگار نباید بازگردانی کند');
        } catch (AdminActionException) {
            // درست است
        }

        $this->actingAs($editor, 'admin');
        Livewire::test(RevisionsRelationManager::class, $params)->assertTableActionVisible('restore', $revision);
    }

    public function test_restore_reverts_content_only_and_keeps_workflow_fields_and_all_revisions(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $oldCategory = $this->makeCategory('دسته قدیمی');
        $currentCategory = $this->makeCategory('دسته فعلی');
        $tagOld = $this->makeTag('قدیمی');
        $tagNow = $this->makeTag('فعلی');
        $news = $this->livePublishedNews($reporter);
        $news->forceFill(['category_id' => $currentCategory->id, 'reject_reason' => 'یادداشت'])->saveQuietly();
        $news->tags()->sync([$tagNow->id]);

        $old = $this->makeRevision($news, [
            'title' => ['fa' => 'تیتر قدیمی', 'en' => 'Old title'],
            'lead' => ['fa' => 'لید قدیمی'],
            'body' => ['fa' => '<p>متن قدیمی</p>', 'en' => '<p>old body</p>'],
            'slug' => ['fa' => 'ghadimi', 'en' => 'old-title'],
            'seo_title' => ['fa' => 'سئو قدیمی'],
            'seo_description' => ['fa' => 'توضیح قدیمی'],
            'category_id' => $oldCategory->id,
            // این فیلدها در نسخه قدیمی متفاوت‌اند ولی نباید برگردند
            'status' => 'draft',
            'is_breaking' => false,
            'author_id' => $editor->id,
            'featured_media_id' => null,
            'published_at' => null,
            'reject_reason' => 'دلیل قدیمی',
        ], tagIds: [$tagOld->id]);
        $other = $this->makeRevision($news);

        $before = $news->fresh();
        $revisionIdsBefore = Revision::query()->where('news_id', $news->id)->pluck('id')->all();
        $siteVersion = app(SiteCache::class)->version(SiteCache::GROUP_NEWS);

        $warnings = app(RevisionRestorer::class)->restore($old, $editor);

        $fresh = $news->fresh();
        // محتوا برگشته
        $this->assertSame('تیتر قدیمی', $fresh?->getTranslation('title', 'fa'));
        $this->assertSame('Old title', $fresh?->getTranslation('title', 'en'));
        $this->assertSame('لید قدیمی', $fresh?->getTranslation('lead', 'fa'));
        $this->assertStringContainsString('متن قدیمی', (string) $fresh?->getTranslation('body', 'fa'));
        $this->assertSame('ghadimi', $fresh?->getTranslation('slug', 'fa'));
        $this->assertSame('سئو قدیمی', $fresh?->getTranslation('seo_title', 'fa'));
        $this->assertSame($oldCategory->id, $fresh?->category_id);
        $this->assertSame([$tagOld->id], $fresh?->tags()->pluck('tags.id')->all());
        $this->assertSame([], $warnings);

        // فیلدهای گردش کار و انتشار ثابت مانده‌اند
        $this->assertSame(NewsStatus::Published, $fresh?->status);
        $this->assertTrue($fresh?->published_at?->equalTo($before?->published_at) ?? false);
        $this->assertSame($before?->featured_media_id, $fresh?->featured_media_id);
        $this->assertTrue($fresh?->is_breaking ?? false);
        $this->assertSame($reporter->id, $fresh?->author_id);
        $this->assertSame('یادداشت', $fresh?->reject_reason);

        // نسخه‌ها: هیچ‌کدام پاک نشده و دقیقاً یک نسخه تازه (خود بازگردانی) ساخته شده
        $revisionIdsAfter = Revision::query()->where('news_id', $news->id)->pluck('id')->all();
        $this->assertSame([], array_diff($revisionIdsBefore, $revisionIdsAfter));
        $this->assertCount(count($revisionIdsBefore) + 1, $revisionIdsAfter);
        $latest = Revision::query()->where('news_id', $news->id)->latest('id')->firstOrFail();
        $this->assertSame('تیتر قدیمی', $latest->data['title']['fa']);
        $this->assertSame([$tagOld->id], $latest->data['tag_ids']);
        $this->assertNotNull(Revision::query()->find($old->id));
        $this->assertNotNull(Revision::query()->find($other->id));

        // لاگ فعالیت با شناسه نسخه مبدأ
        $log = Activity::query()->where('event', RevisionRestorer::LOG_EVENT)->where('subject_id', $news->id)->firstOrFail();
        $this->assertSame($old->id, $log->properties->get('source_revision_id'));
        $this->assertSame($editor->id, $log->causer_id);

        $this->assertNotSame($siteVersion, app(SiteCache::class)->version(SiteCache::GROUP_NEWS));
    }

    public function test_restore_through_the_panel_button(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($reporter);
        $old = $this->makeRevision($news, ['title' => ['fa' => 'از پنل بازگشت']]);

        Livewire::test(RevisionsRelationManager::class, ['ownerRecord' => $news, 'pageClass' => EditNews::class])
            ->callTableAction('restore', $old)
            ->assertNotified('نسخه بازگردانی شد');

        $this->assertSame('از پنل بازگشت', $news->fresh()?->getTranslation('title', 'fa'));
    }

    public function test_html_in_old_revision_is_sanitized_on_restore(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);
        $old = $this->makeRevision($news, [
            'body' => ['fa' => '<p onclick="steal()">سالم</p><script>alert(1)</script><img src="x" onerror="alert(2)">'],
            'lead' => ['fa' => '<b>لید</b><script>x</script>'],
        ]);

        app(RevisionRestorer::class)->restore($old, $editor);

        $body = (string) $news->fresh()?->getTranslation('body', 'fa');
        $this->assertStringContainsString('سالم', $body);
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('onclick', $body);
        $this->assertStringNotContainsString('onerror', $body);
        $this->assertStringNotContainsString('<', (string) $news->fresh()?->getTranslation('lead', 'fa'));
    }

    public function test_occupied_slug_gets_a_numeric_suffix_and_a_warning(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, overrides: ['slug' => ['fa' => 'khabar-a', 'en' => 'news-a']]);
        $this->makeNews($editor, overrides: ['slug' => ['fa' => 'occupied', 'en' => 'occupied-en']]);
        $trashed = $this->makeNews($editor, overrides: ['slug' => ['fa' => 'trashed', 'en' => 'trashed-en']]);
        $trashed->delete();

        $old = $this->makeRevision($news, ['slug' => ['fa' => 'occupied', 'en' => 'trashed-en']]);

        $warnings = app(RevisionRestorer::class)->restore($old, $editor);

        $fresh = $news->fresh();
        $this->assertSame('occupied-2', $fresh?->getTranslation('slug', 'fa'));
        $this->assertSame('trashed-en-2', $fresh?->getTranslation('slug', 'en'));
        $this->assertCount(2, $warnings);
    }

    public function test_old_revision_without_tags_keeps_current_tags_and_says_so(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor);
        $tag = $this->makeTag('فعلی');
        $news->tags()->sync([$tag->id]);
        $old = $this->makeRevision($news, ['title' => ['fa' => 'بدون برچسب']], withTags: false);

        $this->assertFalse(RevisionRestorer::hasTags($old));

        $warnings = app(RevisionRestorer::class)->restore($old, $editor);

        $this->assertSame([$tag->id], $news->fresh()?->tags()->pluck('tags.id')->all());
        $this->assertSame('بدون برچسب', $news->fresh()?->getTranslation('title', 'fa'));
        $this->assertStringContainsString('برچسب‌ها در این نسخه ثبت نشده', $warnings[0]);
        // نسخه جدید حاصل از بازگردانی، برچسب‌های فعلی را ثبت کرده است
        $this->assertSame([$tag->id], Revision::query()->latest('id')->firstOrFail()->data['tag_ids']);
    }

    public function test_inactive_or_deleted_category_and_missing_tags_are_handled_with_warnings(): void
    {
        $editor = $this->makePanelUser('editor');
        $current = $this->makeCategory('فعلی');
        $inactive = $this->makeCategory('غیرفعال', active: false);
        $news = $this->makeNews($editor, overrides: ['category_id' => $current->id]);
        $keep = $this->makeTag('باقی');
        $gone = $this->makeTag('رفته');
        $old = $this->makeRevision($news, ['category_id' => $inactive->id], tagIds: [$keep->id, $gone->id]);
        $gone->delete();

        $warnings = app(RevisionRestorer::class)->restore($old, $editor);

        $this->assertSame($current->id, $news->fresh()?->category_id);
        $this->assertSame([$keep->id], $news->fresh()?->tags()->pluck('tags.id')->all());
        $this->assertCount(2, $warnings);

        // دسته حذف‌شده هم همین‌طور
        $deleted = $this->makeCategory('حذف‌شده');
        $deleted->delete();
        $second = $this->makeRevision($news->fresh() ?? $news, ['category_id' => $deleted->id], tagIds: [$keep->id]);
        app(RevisionRestorer::class)->restore($second, $editor);
        $this->assertSame($current->id, $news->fresh()?->category_id);
    }

    public function test_trashed_news_cannot_be_restored_from_history(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);
        $old = $this->makeRevision($news, ['title' => ['fa' => 'نباید برگردد']]);
        $news->delete();

        $this->expectException(AdminActionException::class);
        app(RevisionRestorer::class)->restore($old, $editor);
    }

    public function test_restore_does_not_change_revision_of_other_news(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);
        $other = $this->makeNews($editor);
        $otherRevisions = Revision::query()->where('news_id', $other->id)->count();
        $old = $this->makeRevision($news, ['title' => ['fa' => 'فقط این خبر']]);

        app(RevisionRestorer::class)->restore($old, $editor);

        $this->assertSame($otherRevisions, Revision::query()->where('news_id', $other->id)->count());
        $this->assertNotSame('فقط این خبر', $other->fresh()?->getTranslation('title', 'fa'));
    }
}
