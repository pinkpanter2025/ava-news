<?php

namespace Tests\Feature\Console;

use App\Models\News;
use App\Models\PageVisit;
use App\Services\SettingService;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** دستور ava:prune-page-visits: حذف بازدیدهای خام قدیمی بدون دست‌زدن به آمار روزانه */
class PrunePageVisitsCommandTest extends TestCase
{
    use RefreshDatabase;

    private function visit(CarbonInterface $at, string $hash): PageVisit
    {
        return PageVisit::create([
            'visitable_type' => News::class,
            'visitable_id' => 1,
            'path' => '/news/1',
            'visitor_hash' => $hash,
            'visited_at' => $at,
        ]);
    }

    private function dailyStat(): void
    {
        DB::table('visit_daily_stats')->insert([
            'visitable_type' => News::class,
            'visitable_id' => 1,
            'date' => now()->subDays(200)->toDateString(),
            'views' => 42,
            'unique_visitors' => 30,
        ]);
    }

    public function test_deletes_only_visits_older_than_90_days_by_default_and_keeps_daily_stats(): void
    {
        $old = $this->visit(now()->subDays(91), 'old');
        $edge = $this->visit(now()->subDays(89), 'edge');
        $fresh = $this->visit(now()->subDay(), 'fresh');
        $this->dailyStat();

        $this->artisan('ava:prune-page-visits')->assertSuccessful();

        $this->assertDatabaseMissing('page_visits', ['id' => $old->id]);
        $this->assertDatabaseHas('page_visits', ['id' => $edge->id]);
        $this->assertDatabaseHas('page_visits', ['id' => $fresh->id]);
        $this->assertSame(42, (int) DB::table('visit_daily_stats')->value('views'));
    }

    public function test_retention_days_come_from_the_setting(): void
    {
        app(SettingService::class)->set('visit_retention_days', 30);
        $old = $this->visit(now()->subDays(31), 'old');
        $kept = $this->visit(now()->subDays(29), 'kept');

        $this->artisan('ava:prune-page-visits')->assertSuccessful();

        $this->assertDatabaseMissing('page_visits', ['id' => $old->id]);
        $this->assertDatabaseHas('page_visits', ['id' => $kept->id]);
    }

    public function test_invalid_setting_falls_back_to_90_days(): void
    {
        app(SettingService::class)->set('visit_retention_days', 0);
        $notOldEnough = $this->visit(now()->subDays(60), 'a');
        $old = $this->visit(now()->subDays(100), 'b');

        $this->artisan('ava:prune-page-visits')->assertSuccessful();

        $this->assertDatabaseHas('page_visits', ['id' => $notOldEnough->id]);
        $this->assertDatabaseMissing('page_visits', ['id' => $old->id]);
    }

    public function test_days_option_overrides_the_setting(): void
    {
        $visit = $this->visit(now()->subDays(20), 'a');

        $this->artisan('ava:prune-page-visits', ['--days' => 10])->assertSuccessful();

        $this->assertDatabaseMissing('page_visits', ['id' => $visit->id]);
    }

    public function test_it_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains($event->command, 'ava:prune-page-visits'));

        $this->assertNotNull($event);
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
