<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Jobs\RecordVisitJob;
use App\Models\News;
use App\Models\PageVisit;
use App\Models\User;
use App\Support\BotDetector;
use App\Support\VisitorHash;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** آمارگیر داخلی: ثبت در صف، حذف ربات و کارکنان، گمنامی و شمارنده‌ها */
class VisitTrackingTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36';

    private News $news;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
        $this->author = User::factory()->create();
        $this->news = $this->makeNews($this->author, NewsStatus::Draft, ['published_at' => now()->subHour()]);
        $this->news->status = NewsStatus::Published;
        $this->news->save();
    }

    /** @param array<string, string> $server */
    private function visit(string $ip = '10.0.0.1', string $agent = self::BROWSER, array $server = []): TestResponse
    {
        return $this->withHeaders(['User-Agent' => $agent] + $server)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->get($this->news->publicPath());
    }

    private function views(): int
    {
        return (int) DB::table('news')->where('id', $this->news->id)->value('views_count');
    }

    public function test_visit_is_counted_in_all_three_places(): void
    {
        $updatedBefore = $this->news->fresh()?->updated_at;

        $this->visit()->assertOk();

        $this->assertSame(1, $this->views());
        $this->assertSame(1, PageVisit::query()->count());
        $stat = DB::table('visit_daily_stats')->where('visitable_id', $this->news->id)->first();
        $this->assertSame(1, (int) $stat?->views);
        $this->assertSame(1, (int) $stat?->unique_visitors);
        // شمارش بازدید نباید «به‌روزرسانی» خبر حساب شود
        $this->assertEquals($updatedBefore, $this->news->fresh()?->updated_at);
    }

    public function test_visit_is_queued_not_written_inline(): void
    {
        Queue::fake();

        $this->visit()->assertOk();

        Queue::assertPushed(RecordVisitJob::class, 1);
        $this->assertSame(0, $this->views());
    }

    public function test_raw_ip_and_user_agent_are_never_stored(): void
    {
        $this->visit('203.0.113.77');

        $row = PageVisit::query()->firstOrFail();
        $this->assertSame(64, strlen($row->visitor_hash));
        $this->assertStringNotContainsString('203.0.113.77', json_encode($row->getAttributes(), JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertStringNotContainsString('Mozilla', json_encode($row->getAttributes()) ?: '');
    }

    public function test_hash_changes_with_ip_agent_and_day(): void
    {
        $now = now();
        $a = VisitorHash::make('1.1.1.1', 'x', $now);

        $this->assertSame($a, VisitorHash::make('1.1.1.1', 'x', $now));
        $this->assertNotSame($a, VisitorHash::make('1.1.1.2', 'x', $now));
        $this->assertNotSame($a, VisitorHash::make('1.1.1.1', 'y', $now));
        // نمک روزانه: فردا همان کاربر هش دیگری دارد
        $this->assertNotSame($a, VisitorHash::make('1.1.1.1', 'x', $now->copy()->addDay()));
    }

    public function test_same_visitor_is_counted_once_in_the_repeat_window_but_other_visitors_count(): void
    {
        $this->visit('10.0.0.1');
        $this->visit('10.0.0.1');
        $this->assertSame(1, $this->views());

        $this->visit('10.0.0.2');
        $this->assertSame(2, $this->views());
        $stat = DB::table('visit_daily_stats')->where('visitable_id', $this->news->id)->first();
        $this->assertSame(2, (int) $stat?->unique_visitors);

        // بعد از پنجره‌ی ۳۰ دقیقه بازدید دوباره شمرده می‌شود، ولی بازدیدکننده‌ی یکتا دوباره نمی‌شود
        $this->travel(31)->minutes();
        $this->visit('10.0.0.1');
        $this->assertSame(3, $this->views());
        $stat = DB::table('visit_daily_stats')->where('visitable_id', $this->news->id)->first();
        $this->assertSame(3, (int) $stat?->views);
        $this->assertSame(2, (int) $stat?->unique_visitors);
    }

    public function test_bots_and_empty_user_agents_are_ignored(): void
    {
        foreach (['Googlebot/2.1 (+http://www.google.com/bot.html)', 'curl/8.4.0', 'python-requests/2.31', 'facebookexternalhit/1.1', ''] as $agent) {
            $this->visit('10.0.0.9', $agent)->assertOk();
        }

        $this->assertSame(0, $this->views());
        $this->assertSame(0, PageVisit::query()->count());
        $this->assertTrue(BotDetector::isBot(null));
        $this->assertFalse(BotDetector::isBot(self::BROWSER));
    }

    public function test_staff_are_ignored_but_members_count(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor)->withHeaders(['User-Agent' => self::BROWSER])->get($this->news->publicPath())->assertOk();
        $this->assertSame(0, $this->views());

        $member = User::factory()->create();
        $this->actingAs($member)->withHeaders(['User-Agent' => self::BROWSER])->get($this->news->publicPath())->assertOk();
        $this->assertSame(1, $this->views());
    }

    public function test_prefetch_not_found_and_redirects_are_not_counted(): void
    {
        $this->visit('10.0.0.5', self::BROWSER, ['Sec-Purpose' => 'prefetch'])->assertOk();
        $this->withHeaders(['User-Agent' => self::BROWSER])->get('/news/'.$this->news->id.'/wrong-slug')->assertStatus(301);
        $this->withHeaders(['User-Agent' => self::BROWSER])->get('/news/99999/x')->assertNotFound();

        $this->assertSame(0, PageVisit::query()->count());
    }

    public function test_external_referrer_is_stored_as_host_only(): void
    {
        $this->visit('10.0.0.6', self::BROWSER, ['Referer' => 'https://t.co/path?utm=secret'])->assertOk();

        $this->assertSame('t.co', PageVisit::query()->firstOrFail()->referrer);
    }
}
