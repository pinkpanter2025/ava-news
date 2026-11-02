<?php

namespace Tests\Feature\Console;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Models\Revision;
use App\Services\News\NewsWorkflow;
use App\Services\News\NewsWorkflowException;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** دستور ava:publish-scheduled: انتشار خودکار خبرهای زمان‌بندی‌شده */
class PublishScheduledNewsCommandTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    /** خبر زمان‌بندی‌شده برای $minutes دقیقه بعد (observer اجازه تاریخ گذشته نمی‌دهد؛ تست زمان را جلو می‌برد) */
    private function scheduledIn(int $minutes, bool $withImage = true): News
    {
        return $this->makeNews(
            $this->makePanelUser('reporter'),
            NewsStatus::Scheduled,
            ['published_at' => now()->addMinutes($minutes)->startOfMinute()],
            $withImage,
        );
    }

    public function test_it_publishes_due_news_and_leaves_future_news_alone(): void
    {
        $due = $this->scheduledIn(10);
        $future = $this->scheduledIn(120);
        $scheduledAt = $due->published_at;

        $this->travel(30)->minutes();

        $this->artisan('ava:publish-scheduled')
            ->expectsOutputToContain('Published news #'.$due->id)
            ->expectsOutputToContain('Published: 1. Rejected: 0.')
            ->assertExitCode(0);

        $due->refresh();
        $this->assertSame(NewsStatus::Published, $due->status);
        // تاریخ انتشار همان زمان‌بندی‌شده می‌ماند، نه لحظه اجرای دستور
        $this->assertEquals($scheduledAt?->timestamp, $due->published_at?->timestamp);
        $this->assertSame(NewsStatus::Scheduled, $future->fresh()?->status);
    }

    public function test_news_without_image_is_not_published_and_is_reported_and_logged(): void
    {
        $withoutImage = $this->scheduledIn(10);
        // مسیرهای عادی چنین خبری را نمی‌سازند؛ داده قدیمی یا دستکاری مستقیم دیتابیس را شبیه‌سازی می‌کنیم
        DB::table('news')->where('id', $withoutImage->id)->update(['featured_media_id' => null]);
        $ok = $this->scheduledIn(10);
        $this->travel(30)->minutes();

        Log::spy();

        $this->artisan('ava:publish-scheduled')
            ->expectsOutputToContain('Skipped news #'.$withoutImage->id.': no featured image')
            ->expectsOutputToContain('Published: 1. Rejected: 1.')
            ->assertExitCode(0);

        $this->assertSame(NewsStatus::Scheduled, $withoutImage->fresh()?->status);
        $this->assertSame(NewsStatus::Published, $ok->fresh()?->status);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Scheduled news was not published.'
            && $context['news_id'] === $withoutImage->id
            && $context['reason'] === 'no featured image')->once();
    }

    public function test_running_again_does_not_publish_or_record_anything_twice(): void
    {
        $news = $this->scheduledIn(10);
        $this->travel(30)->minutes();

        $this->artisan('ava:publish-scheduled')->assertExitCode(0);

        $revisions = Revision::query()->where('news_id', $news->id)->count();
        $activities = Activity::query()->count();

        $this->artisan('ava:publish-scheduled')
            ->expectsOutputToContain('Published: 0. Rejected: 0.')
            ->assertExitCode(0);

        $this->assertSame($revisions, Revision::query()->where('news_id', $news->id)->count());
        $this->assertSame($activities, Activity::query()->count());
    }

    public function test_stale_id_is_not_published_twice_by_the_workflow(): void
    {
        $news = $this->scheduledIn(10);
        $this->travel(30)->minutes();
        $workflow = app(NewsWorkflow::class);

        $workflow->publishDue($news->id);

        // نمونه دوم دستور همان شناسه را از پیش خوانده بود؛ قفل و بررسی دوباره وضعیت جلوی انتشار دوباره را می‌گیرد
        $this->expectException(NewsWorkflowException::class);
        $workflow->publishDue($news->id);
    }

    public function test_publishing_records_revision_and_activity_with_system_as_causer(): void
    {
        $news = $this->scheduledIn(10);
        $this->travel(30)->minutes();
        $revisionsBefore = Revision::query()->where('news_id', $news->id)->count();

        $this->artisan('ava:publish-scheduled')->assertExitCode(0);

        $latest = Revision::query()->where('news_id', $news->id)->latest('id')->firstOrFail();
        $this->assertSame($revisionsBefore + 1, Revision::query()->where('news_id', $news->id)->count());
        $this->assertSame('published', $latest->data['status']);
        $this->assertNull($latest->user_id);

        $activity = Activity::query()->where('log_name', News::LOG_NAME)->where('event', 'published')->firstOrFail();
        $this->assertSame($news->id, $activity->subject_id);
        $this->assertNull($activity->causer_id);
        $this->assertStringContainsString('انتشار خودکار', (string) $activity->description);
        $this->assertSame('scheduler', $activity->properties['source']);

        // لاگ خودکار مدل هم تغییر وضعیت را ثبت کرده است
        $this->assertTrue(Activity::query()->where('subject_id', $news->id)->where('event', 'updated')->get()
            ->contains(fn (Activity $row): bool => ($row->attribute_changes?->get('attributes')['status'] ?? null) === 'published'));
    }

    public function test_trashed_scheduled_news_is_skipped_and_limit_is_respected(): void
    {
        $trashed = $this->scheduledIn(5);
        $trashed->delete();
        $first = $this->scheduledIn(10);
        $second = $this->scheduledIn(11);
        $this->travel(30)->minutes();

        $this->artisan('ava:publish-scheduled', ['--limit' => 1])
            ->expectsOutputToContain('Published: 1. Rejected: 0.')
            ->assertExitCode(0);

        $this->assertSame(NewsStatus::Published, $first->fresh()?->status);
        $this->assertSame(NewsStatus::Scheduled, $second->fresh()?->status);
        $this->assertSame(NewsStatus::Scheduled, News::withTrashed()->findOrFail($trashed->id)->status);

        // اجرای بعدی باقی‌مانده را منتشر می‌کند
        $this->artisan('ava:publish-scheduled')->assertExitCode(0);
        $this->assertSame(NewsStatus::Published, $second->fresh()?->status);
    }

    public function test_command_is_registered_every_minute_without_overlapping(): void
    {
        /** @var list<Event> $events */
        $events = app(Schedule::class)->events();
        $matching = array_values(array_filter($events, fn (Event $event): bool => str_contains((string) $event->command, 'ava:publish-scheduled')));

        $this->assertCount(1, $matching);
        $this->assertSame('* * * * *', $matching[0]->expression);
        $this->assertTrue($matching[0]->withoutOverlapping);
    }
}
