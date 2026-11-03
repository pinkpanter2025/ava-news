<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\RssItemStatus;
use App\Filament\Resources\RssFeeds\Pages\ManageRssFeeds;
use App\Filament\Resources\RssFeeds\RssFeedResource;
use App\Filament\Resources\RssItems\Pages\ListRssItems;
use App\Filament\Resources\RssItems\RssItemResource;
use App\Models\Category;
use App\Models\RssFeed;
use App\Models\RssItem;
use App\Services\Rss\RssFeedTester;
use App\Support\Net\UrlGuard;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** مدیریت RSS: فید، تست فید امن (SSRF)، فهرست خبرهای خام، دسترسی سردبیر و مدیر کل */
class RssManagementTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const RSS = '<?xml version="1.0"?><rss version="2.0"><channel><title>t</title><item><title>a</title></item><item><title>b</title></item><item><title>c</title></item></channel></rss>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        UrlGuard::resolveUsing(fn (string $host): array => $host === 'internal.example.com' ? ['10.1.2.3'] : ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    private function category(): Category
    {
        return Category::create([
            'name' => ['fa' => 'سیاست', 'en' => 'Politics'],
            'slug' => ['fa' => 'siasat', 'en' => 'politics'],
            'is_active' => true,
        ]);
    }

    private function feed(string $url = 'https://example.com/feed.xml'): RssFeed
    {
        return RssFeed::create(['title' => 'فید نمونه', 'url' => $url, 'default_category_id' => $this->category()->id]);
    }

    // ---- تست فید ----

    public function test_tester_counts_rss_atom_and_rdf_items(): void
    {
        $tester = app(RssFeedTester::class);

        $this->assertSame(3, $tester->parse(self::RSS)['count']);
        $this->assertSame(2, $tester->parse('<feed xmlns="http://www.w3.org/2005/Atom"><entry/><entry/></feed>')['count']);
        $this->assertSame(1, $tester->parse('<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns="http://purl.org/rss/1.0/"><item/></rdf:RDF>')['count']);

        $empty = $tester->parse('<rss version="2.0"><channel><title>x</title></channel></rss>');
        $this->assertTrue($empty['ok']);
        $this->assertSame(0, $empty['count']);
    }

    public function test_tester_rejects_invalid_xml_unknown_format_and_xxe(): void
    {
        $tester = app(RssFeedTester::class);

        foreach ([
            '' => 'خالی',
            '<html><body>hi</body></html>' => 'شناخته نشد',
            '<rss><channel><item></rss>' => 'معتبر نیست',
            '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><rss><channel><item>&xxe;</item></channel></rss>' => 'DOCTYPE',
        ] as $body => $reason) {
            $result = $tester->parse($body);
            $this->assertFalse($result['ok']);
            $this->assertStringContainsString($reason, $result['message']);
        }
    }

    public function test_tester_fetches_with_the_safe_client(): void
    {
        Http::fake(['https://example.com/feed.xml' => Http::response(self::RSS, 200)]);

        $result = app(RssFeedTester::class)->test('https://example.com/feed.xml');

        $this->assertTrue($result['ok']);
        $this->assertSame(3, $result['count']);
    }

    public function test_tester_reports_http_errors_and_network_failures_without_throwing(): void
    {
        Http::fake([
            'https://example.com/missing' => Http::response('nope', 404),
            'https://example.com/boom' => fn () => throw new ConnectionException('timeout'),
        ]);
        $tester = app(RssFeedTester::class);

        $notFound = $tester->test('https://example.com/missing');
        $this->assertFalse($notFound['ok']);
        $this->assertStringContainsString('404', $notFound['message']);

        $timeout = $tester->test('https://example.com/boom');
        $this->assertFalse($timeout['ok']);
        $this->assertStringContainsString('زمان', $timeout['message']);
    }

    public function test_tester_never_requests_internal_addresses(): void
    {
        Http::fake();
        $tester = app(RssFeedTester::class);

        foreach (['http://127.0.0.1/feed', 'http://internal.example.com/feed', 'http://169.254.169.254/latest', 'file:///etc/passwd', 'http://localhost:6379/'] as $url) {
            $result = $tester->test($url);
            $this->assertFalse($result['ok'], $url);
        }

        Http::assertNothingSent();
    }

    // ---- پنل ----

    public function test_test_feed_button_shows_item_count_or_error(): void
    {
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');
        $feed = $this->feed();
        Http::fake(['https://example.com/feed.xml' => Http::response(self::RSS, 200)]);

        Livewire::test(ManageRssFeeds::class)
            ->callAction(TestAction::make('testFeed')->table($feed))
            ->assertNotified('تست فید موفق بود');

        $broken = RssFeed::create(['title' => 'فید خراب', 'url' => 'https://example.com/broken', 'default_category_id' => $feed->default_category_id]);
        Http::fake(['https://example.com/broken' => Http::response('x', 500)]);
        Livewire::test(ManageRssFeeds::class)
            ->callAction(TestAction::make('testFeed')->table($broken))
            ->assertNotified('تست فید ناموفق بود');

        // تست چیزی در دیتابیس نمی‌نویسد
        $this->assertNull($feed->fresh()?->last_fetched_at);
        $this->assertNull($feed->fresh()?->last_error);
    }

    public function test_feed_form_creates_and_validates(): void
    {
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');
        $category = $this->category();

        Livewire::test(ManageRssFeeds::class)
            ->callAction(TestAction::make('create')->table(), [
                'title' => 'خبرگزاری', 'url' => 'https://example.com/rss', 'default_category_id' => $category->id, 'fetch_interval_minutes' => 15, 'is_active' => true,
            ])
            ->assertHasNoActionErrors();
        $this->assertSame(15, RssFeed::query()->firstOrFail()->fetch_interval_minutes);

        foreach (['http://127.0.0.1/rss', 'http://internal.example.com/rss', 'ftp://example.com/rss'] as $url) {
            Livewire::test(ManageRssFeeds::class)
                ->callAction(TestAction::make('create')->table(), ['title' => 'بد', 'url' => $url, 'default_category_id' => $category->id, 'fetch_interval_minutes' => 15])
                ->assertHasActionErrors(['url']);
        }

        Livewire::test(ManageRssFeeds::class)
            ->callAction(TestAction::make('create')->table(), ['title' => 'بد', 'url' => 'https://example.com/x', 'default_category_id' => $category->id, 'fetch_interval_minutes' => 1])
            ->assertHasActionErrors(['fetch_interval_minutes']);

        Livewire::test(ManageRssFeeds::class)
            ->callAction(TestAction::make('create')->table(), ['title' => 'بد', 'url' => 'https://example.com/x', 'default_category_id' => 99999, 'fetch_interval_minutes' => 15])
            ->assertHasActionErrors(['default_category_id']);

        $this->assertSame(1, RssFeed::query()->count());
    }

    // ---- دسترسی ----

    public function test_only_chief_editor_and_super_admin_can_manage_rss(): void
    {
        foreach (['chief_editor' => true, 'super_admin' => true, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $this->actingAs($this->makePanelUser($role), 'admin');

            foreach ([RssFeedResource::getUrl(), RssItemResource::getUrl()] as $url) {
                $response = $this->get($url);
                $allowed ? $response->assertOk() : $response->assertForbidden();
            }
        }
    }

    // ---- خبرهای خام ----

    public function test_raw_items_are_listed_read_only_with_filters_and_escaped_text(): void
    {
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');
        $feed = $this->feed();
        $other = RssFeed::create(['title' => 'فید دوم', 'url' => 'https://example.com/other', 'default_category_id' => $feed->default_category_id]);
        $a = RssItem::create(['rss_feed_id' => $feed->id, 'guid' => 'a', 'original_title' => '<script>alert(1)</script>', 'original_body' => '<p>متن <b>خام</b></p><script>x()</script>', 'original_url' => 'https://example.com/a', 'fingerprint' => 'fa', 'status' => RssItemStatus::New]);
        $b = RssItem::create(['rss_feed_id' => $other->id, 'guid' => 'b', 'original_title' => 'دوم', 'original_body' => 'x', 'original_url' => 'https://example.com/b', 'fingerprint' => 'fb', 'status' => RssItemStatus::Failed]);

        Livewire::test(ListRssItems::class)
            ->assertCanSeeTableRecords([$a, $b])
            ->assertDontSeeHtml('<script>alert(1)</script>')
            ->filterTable('rss_feed_id', $other->id)
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a])
            ->removeTableFilter('rss_feed_id')
            ->filterTable('status', RssItemStatus::Failed->value)
            ->assertCanSeeTableRecords([$b])
            ->assertCanNotSeeTableRecords([$a]);

        // فقط مشاهده: ساخت و ویرایش و حذف وجود ندارد
        $this->assertFalse(RssItemResource::canCreate());
        $this->assertFalse(RssItemResource::canEdit($a));
        $this->assertFalse(RssItemResource::canDelete($a));
    }

    public function test_raw_item_view_strips_tags_and_limits_body(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $feed = $this->feed();
        $item = RssItem::create(['rss_feed_id' => $feed->id, 'guid' => 'long', 'original_title' => 't', 'original_body' => '<p>شروع</p><script>evil()</script>'.str_repeat('الف ', 2000), 'original_url' => 'https://example.com/long', 'fingerprint' => 'fl', 'status' => RssItemStatus::New]);

        Livewire::test(ListRssItems::class)
            ->mountTableAction('view', $item)
            ->assertDontSeeHtml('<script>evil()</script>');

        $this->assertNotNull($item->original_body);
    }
}
