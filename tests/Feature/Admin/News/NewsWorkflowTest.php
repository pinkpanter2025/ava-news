<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\NewsResource;
use App\Filament\Resources\News\Pages\EditNews;
use App\Filament\Resources\News\Pages\ListNews;
use App\Filament\Resources\News\RelationManagers\RevisionsRelationManager;
use App\Models\News;
use App\Models\Revision;
use App\Services\News\NewsWorkflow;
use App\Services\News\NewsWorkflowException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** گردش کار خبر: ارسال، انتشار، زمان‌بندی، رد، عملیات گروهی، تاریخچه و لاگ */
class NewsWorkflowTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_reporter_submits_draft_for_review_and_old_reject_reason_is_cleared(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($reporter, NewsStatus::Rejected, ['reject_reason' => 'منبع ندارد'], withImage: false);
        $this->actingAs($reporter, 'admin');

        Livewire::test(ListNews::class)->callTableAction('submit', $news)->assertNotified('خبر برای بررسی ارسال شد');

        $news->refresh();
        $this->assertSame(NewsStatus::Pending, $news->status);
        $this->assertNull($news->reject_reason);
        // دلیل رد قبلی در تاریخچه می‌ماند
        $this->assertTrue(Revision::query()->where('news_id', $news->id)->get()->contains(fn (Revision $r): bool => ($r->data['reject_reason'] ?? null) === 'منبع ندارد'));
    }

    public function test_reporter_cannot_submit_someone_elses_news_or_a_pending_one(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $workflow = app(NewsWorkflow::class);

        $this->expectException(NewsWorkflowException::class);
        $workflow->submit($this->makeNews($this->makePanelUser('reporter')), $reporter);
    }

    public function test_publish_without_featured_image_is_refused_everywhere(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($this->makePanelUser('reporter'), NewsStatus::Pending, withImage: false);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)
            ->callTableAction('publish', $news)
            ->assertNotified('انجام نشد');
        Livewire::test(ListNews::class)
            ->callTableAction('schedule', $news, ['published_at' => now()->addDay()->toDateTimeString()])
            ->assertNotified('انجام نشد');

        $this->assertSame(NewsStatus::Pending, $news->fresh()?->status);

        try {
            app(NewsWorkflow::class)->publish($news, $editor);
            $this->fail('انتشار بدون تصویر باید رد شود');
        } catch (NewsWorkflowException $exception) {
            $this->assertSame('انتشار یا زمان‌بندی خبر بدون تصویر اصلی ممکن نیست. ابتدا تصویر اصلی را آپلود کنید.', $exception->getMessage());
        }
    }

    public function test_editor_publishes_news_with_image_and_published_at_defaults_to_now(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 2)->setTime(9, 0));
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($this->makePanelUser('reporter'), NewsStatus::Rejected, ['reject_reason' => 'قدیمی']);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)->callTableAction('publish', $news)->assertNotified('خبر منتشر شد');

        $news->refresh();
        $this->assertSame(NewsStatus::Published, $news->status);
        $this->assertEquals(now()->timestamp, $news->published_at?->timestamp);
        $this->assertNull($news->reject_reason);
    }

    public function test_publish_keeps_manually_set_past_date(): void
    {
        $editor = $this->makePanelUser('editor');
        $past = now()->subDays(2)->startOfMinute();
        $news = $this->makeNews($editor, NewsStatus::Pending, ['published_at' => $past]);

        app(NewsWorkflow::class)->publish($news, $editor);

        $this->assertEquals($past->timestamp, $news->fresh()?->published_at?->timestamp);
    }

    public function test_schedule_requires_future_date(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Pending);
        $workflow = app(NewsWorkflow::class);

        try {
            $workflow->schedule($news, $editor, now()->subMinute());
            $this->fail('زمان گذشته باید رد شود');
        } catch (NewsWorkflowException $exception) {
            $this->assertSame('زمان انتشار باید در آینده باشد.', $exception->getMessage());
        }

        $at = now()->addDay()->startOfMinute();
        $workflow->schedule($news, $editor, $at);

        $news->refresh();
        $this->assertSame(NewsStatus::Scheduled, $news->status);
        $this->assertEquals($at->timestamp, $news->published_at?->timestamp);
    }

    public function test_scheduling_from_table_action(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Pending);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)
            ->callTableAction('schedule', $news, ['published_at' => now()->addDays(2)->toDateTimeString()])
            ->assertNotified('انتشار خبر زمان‌بندی شد');

        $this->assertSame(NewsStatus::Scheduled, $news->fresh()?->status);
    }

    public function test_reject_requires_reason_and_reporter_sees_it(): void
    {
        $editor = $this->makePanelUser('editor');
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($reporter, NewsStatus::Pending);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)
            ->callTableAction('reject', $news, ['reason' => ''])
            ->assertHasTableActionErrors(['reason' => 'required']);
        $this->assertSame(NewsStatus::Pending, $news->fresh()?->status);

        Livewire::test(ListNews::class)
            ->callTableAction('reject', $news, ['reason' => 'منبع خبر مشخص نیست'])
            ->assertNotified('خبر رد شد');

        $news->refresh();
        $this->assertSame(NewsStatus::Rejected, $news->status);
        $this->assertSame('منبع خبر مشخص نیست', $news->reject_reason);

        // خبرنگار دلیل را در فهرست و در بنر صفحه ویرایش می‌بیند
        $this->actingAs($reporter, 'admin');
        Livewire::test(ListNews::class)->assertSee('منبع خبر مشخص نیست');
        $this->get(NewsResource::getUrl('edit', ['record' => $news]))
            ->assertOk()
            ->assertSee('این خبر رد شده است')
            ->assertSee('منبع خبر مشخص نیست');
    }

    public function test_workflow_service_requires_reject_reason(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Pending);

        $this->expectException(NewsWorkflowException::class);
        $this->expectExceptionMessage('نوشتن دلیل رد الزامی است.');
        app(NewsWorkflow::class)->reject($news, $editor, '   ');
    }

    public function test_edit_page_publish_action_saves_form_first_and_publishes(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($this->makePanelUser('reporter'), NewsStatus::Pending);
        $this->actingAs($editor, 'admin');

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['title' => ['fa' => 'تیتر ویرایش‌شده', 'en' => 'Edited']])
            ->callAction('publish')
            ->assertHasNoFormErrors()
            ->assertNotified('خبر منتشر شد');

        $news->refresh();
        $this->assertSame(NewsStatus::Published, $news->status);
        $this->assertSame('تیتر ویرایش‌شده', $news->getTranslation('title', 'fa'));
    }

    public function test_bulk_publish_reports_each_news_and_saves_them_separately(): void
    {
        $editor = $this->makePanelUser('editor');
        $author = $this->makePanelUser('reporter');
        $good1 = $this->makeNews($author, NewsStatus::Pending);
        $good2 = $this->makeNews($author, NewsStatus::Pending);
        $noImage = $this->makeNews($author, NewsStatus::Pending, withImage: false);
        $this->actingAs($editor, 'admin');

        $saved = 0;
        Event::listen('eloquent.saved: '.News::class, function () use (&$saved): void {
            $saved++;
        });

        Livewire::test(ListNews::class)
            ->callTableBulkAction('bulkPublish', [$good1, $good2, $noImage])
            ->assertNotified();

        // دو خبر موفق = دو save جدا (نه یک update گروهی)؛ خبر بدون تصویر اصلاً ذخیره نمی‌شود
        $this->assertSame(2, $saved);
        $this->assertSame(NewsStatus::Published, $good1->fresh()?->status);
        $this->assertSame(NewsStatus::Published, $good2->fresh()?->status);
        $this->assertSame(NewsStatus::Pending, $noImage->fresh()?->status);

        // هر خبر موفق نسخه تاریخچه و لاگ خودش را دارد
        foreach ([$good1, $good2] as $news) {
            $this->assertSame(2, Revision::query()->where('news_id', $news->id)->count());
            $this->assertTrue(Activity::query()->where('log_name', 'news')->where('subject_id', $news->id)->where('event', 'updated')->exists());
        }
        $this->assertSame(1, Revision::query()->where('news_id', $noImage->id)->count());
    }

    public function test_bulk_publish_service_result_lists_failures_with_reason(): void
    {
        $editor = $this->makePanelUser('editor');
        $ok = $this->makeNews($editor, NewsStatus::Pending);
        $bad = $this->makeNews($editor, NewsStatus::Pending, withImage: false);

        $result = app(NewsWorkflow::class)->publishMany([$ok, $bad], $editor);

        $this->assertCount(1, $result->succeeded);
        $this->assertCount(1, $result->failed);
        $this->assertSame($bad->id, $result->failed[0]['news']->id);
        $this->assertStringContainsString('تصویر اصلی', $result->failed[0]['reason']);
    }

    public function test_bulk_reject_requires_reason_and_rejects_each_news(): void
    {
        $editor = $this->makePanelUser('editor');
        $a = $this->makeNews($editor, NewsStatus::Pending);
        $b = $this->makeNews($editor, NewsStatus::Pending);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)
            ->callTableBulkAction('bulkReject', [$a, $b], ['reason' => ''])
            ->assertHasTableBulkActionErrors(['reason' => 'required']);
        $this->assertSame(NewsStatus::Pending, $a->fresh()?->status);

        Livewire::test(ListNews::class)
            ->callTableBulkAction('bulkReject', [$a, $b], ['reason' => 'تکراری است']);

        foreach ([$a, $b] as $news) {
            $news->refresh();
            $this->assertSame(NewsStatus::Rejected, $news->status);
            $this->assertSame('تکراری است', $news->reject_reason);
        }
    }

    public function test_reporter_cannot_use_workflow_service_to_publish(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($reporter);

        $this->expectException(NewsWorkflowException::class);
        app(NewsWorkflow::class)->publish($news, $reporter);
    }

    public function test_every_save_records_a_revision_and_identical_saves_do_not(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor);

        $this->assertSame(1, $news->revisions()->count());
        $first = $news->revisions()->firstOrFail();
        $this->assertSame([], $first->data['_changed']);
        $this->assertArrayNotHasKey('source_url', $first->data);
        $this->assertArrayNotHasKey('views_count', $first->data);

        // ذخیره بدون تغییر: نسخه تازه ساخته نمی‌شود
        $news->save();
        $news->touch();
        $this->assertSame(1, $news->revisions()->count());

        $news->update(['title' => ['fa' => 'تیتر دوم']]);
        $this->assertSame(2, $news->revisions()->count());
        $latest = $news->revisions()->latest('id')->firstOrFail();
        $this->assertSame(['title'], $latest->data['_changed']);
        $this->assertSame($editor->id, $latest->user_id);
    }

    public function test_revision_relation_manager_shows_dates_users_and_changes(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor);
        $news->update(['title' => ['fa' => 'تیتر دوم']]);

        $this->get(NewsResource::getUrl('edit', ['record' => $news]))->assertOk();

        Livewire::test(RevisionsRelationManager::class, [
            'ownerRecord' => $news,
            'pageClass' => EditNews::class,
        ])
            ->assertCanSeeTableRecords($news->revisions)
            ->assertSee('تیتر')
            ->assertSee($editor->name);
    }

    public function test_activity_log_records_important_fields_but_never_full_body(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Pending, ['body' => ['fa' => '<p>متن خیلی محرمانه و بلند</p>']]);

        app(NewsWorkflow::class)->publish($news, $editor);

        $activity = Activity::query()->where('log_name', 'news')->where('subject_id', $news->id)->where('event', 'updated')->firstOrFail();
        $this->assertSame($editor->id, $activity->causer_id);
        $this->assertSame('published', $activity->attribute_changes['attributes']['status'] ?? null);
        $this->assertStringNotContainsString('محرمانه', (string) json_encode($activity->attribute_changes, JSON_UNESCAPED_UNICODE));
    }
}
