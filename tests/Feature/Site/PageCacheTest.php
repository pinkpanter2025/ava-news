<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Feature;
use App\Models\News;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\User;
use App\Services\SettingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** کش کامل صفحه برای مهمان‌ها: فقط مهمان، پاک شدن خودکار، بی‌اثر بودن روی آمار و داده‌ی مخصوص بازدیدکننده */
class PageCacheTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36';

    private User $author;

    private News $news;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
        $this->author = User::factory()->create();
        $this->news = $this->published();
    }

    /** @param array<string, mixed> $overrides */
    private function published(array $overrides = []): News
    {
        $news = $this->makeNews($this->author, NewsStatus::Draft, $overrides + ['published_at' => now()->subHour()]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    private function setFeature(string $key, bool $enabled): void
    {
        $feature = Feature::query()->where('key', $key)->firstOrFail();
        $feature->is_enabled = $enabled;
        $feature->save();
    }

    public function test_second_guest_request_is_served_from_cache_without_database_work(): void
    {
        $first = $this->get($this->news->publicPath())->assertOk()->assertHeader('X-Page-Cache', 'MISS');

        DB::enableQueryLog();
        $second = $this->get($this->news->publicPath())->assertOk()->assertHeader('X-Page-Cache', 'HIT');
        $newsQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from `news`'))->count();

        // محتوای صفحه یکی است (دارایی‌های Livewire بعد از میان‌افزار و برای هر درخواست جدا تزریق می‌شود)
        $this->assertSame($this->pagePayload($first), $this->pagePayload($second));
        // پاسخ کش‌شده کوئری خبر نمی‌زند (فقط نشست و مانند آن)
        $this->assertSame(0, $newsQueries);
    }

    public function test_members_and_staff_never_read_or_write_the_cache(): void
    {
        $this->get($this->news->publicPath())->assertHeader('X-Page-Cache', 'MISS');

        $this->actingAs(User::factory()->create())->get($this->news->publicPath())->assertOk()->assertHeaderMissing('X-Page-Cache');
        $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->news->publicPath())->assertOk()->assertHeaderMissing('X-Page-Cache');
    }

    public function test_editing_or_publishing_news_clears_cached_pages_automatically(): void
    {
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS');
        $this->get('/')->assertHeader('X-Page-Cache', 'HIT');
        $this->get($this->news->publicPath())->assertHeader('X-Page-Cache', 'MISS');

        $this->news->title = ['fa' => 'تیتر ویرایش‌شده', 'en' => 'Edited'];
        $this->news->save();

        $this->get($this->news->publicPath())->assertHeader('X-Page-Cache', 'MISS')->assertSee('تیتر ویرایش‌شده');
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS');

        $this->published();
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS')->assertHeader('X-Page-Cache', 'MISS');
    }

    public function test_settings_and_feature_changes_clear_the_cache(): void
    {
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS');
        $this->get('/')->assertHeader('X-Page-Cache', 'HIT');

        app(SettingService::class)->set('site_name', ['fa' => 'نام تازه', 'en' => 'New']);
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS')->assertSee('نام تازه');

        $this->get('/')->assertHeader('X-Page-Cache', 'HIT');
        $this->setFeature('dark_mode', false);
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS');
    }

    public function test_feature_switch_turns_the_cache_off(): void
    {
        $this->setFeature('page_cache', false);

        $this->get($this->news->publicPath())->assertOk()->assertHeaderMissing('X-Page-Cache');
        $this->get($this->news->publicPath())->assertOk()->assertHeaderMissing('X-Page-Cache');
    }

    public function test_page_with_a_poll_is_never_cached_because_it_is_per_visitor(): void
    {
        $poll = Poll::create(['question' => ['fa' => 'نظر شما؟'], 'news_id' => $this->news->id, 'is_active' => true]);
        PollOption::create(['poll_id' => $poll->id, 'title' => ['fa' => 'بله'], 'sort_order' => 1]);
        PollOption::create(['poll_id' => $poll->id, 'title' => ['fa' => 'خیر'], 'sort_order' => 2]);

        $this->get($this->news->publicPath())->assertHeader('X-Page-Cache', 'BYPASS');
        $this->get($this->news->publicPath())->assertHeader('X-Page-Cache', 'BYPASS');
    }

    public function test_visits_are_still_counted_on_cached_responses(): void
    {
        foreach ([1, 2, 3] as $visitor) {
            // بازدیدکننده‌ی یکتا با IP متفاوت (آمارگیر یک بازدیدکننده را یک بار می‌شمارد)
            $this->withHeaders(['User-Agent' => self::BROWSER])->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$visitor}"])->get($this->news->publicPath())->assertOk();
        }

        // سه بازدید، با وجود اینکه دو تای آخر از کش آمده‌اند
        $this->assertSame(3, (int) DB::table('news')->where('id', $this->news->id)->value('views_count'));
    }

    public function test_html_and_inertia_json_are_cached_separately(): void
    {
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS');
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];

        $this->withHeaders($headers)->get('/')->assertHeader('X-Page-Cache', 'MISS');
        $json = $this->withHeaders($headers)->get('/')->assertHeader('X-Page-Cache', 'HIT');

        $this->assertStringContainsString('application/json', (string) $json->headers->get('Content-Type'));
        $this->assertSame('site/home', $json->json('component'));
        $this->get('/')->assertHeader('X-Page-Cache', 'HIT');
    }

    public function test_partial_reloads_and_flashed_errors_bypass_the_cache(): void
    {
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS');
        $this->get('/')->assertHeader('X-Page-Cache', 'HIT');

        // خطای فرم بعد از ریدایرکت مخصوص همان بازدیدکننده است
        $this->withSession(['errors' => new ViewErrorBag])->get('/')->assertHeaderMissing('X-Page-Cache');
        $this->withSession(['_flash' => ['old' => ['status'], 'new' => []], 'status' => 'saved'])->get('/')->assertHeaderMissing('X-Page-Cache');
    }

    public function test_dark_mode_cookie_and_language_get_their_own_entries_and_tracking_params_share_one(): void
    {
        $this->get('/')->assertHeader('X-Page-Cache', 'MISS');
        $this->get('/?utm_source=telegram&fbclid=1')->assertHeader('X-Page-Cache', 'HIT');

        $this->withUnencryptedCookie('appearance', 'dark')->get('/')->assertHeader('X-Page-Cache', 'MISS');
        $this->withUnencryptedCookie('appearance', 'dark')->get('/')->assertHeader('X-Page-Cache', 'HIT');
        $this->get('/en')->assertHeader('X-Page-Cache', 'MISS');
        $this->get('/')->assertHeader('X-Page-Cache', 'HIT');
    }

    public function test_search_contact_and_form_posts_are_not_cached(): void
    {
        $this->get('/search?q=test')->assertHeaderMissing('X-Page-Cache');
        $this->get('/contact')->assertHeaderMissing('X-Page-Cache');
        $this->get('/sitemap.xml')->assertHeaderMissing('X-Page-Cache');
    }

    public function test_cached_pages_do_not_store_cookies(): void
    {
        $this->get($this->news->publicPath())->assertHeader('X-Page-Cache', 'MISS');

        $stored = collect(Cache::get(Arr::first(
            array_filter(array_keys($this->cacheKeys()), fn (string $key): bool => str_starts_with($key, 'ava:pagecache:') && ! str_ends_with($key, ':version')),
        )));

        $this->assertArrayNotHasKey('Set-Cookie', (array) $stored->get('headers'));
    }

    /** @return array<string, mixed> */
    private function cacheKeys(): array
    {
        $store = Cache::getStore();

        return $store instanceof ArrayStore ? (new \ReflectionProperty($store, 'storage'))->getValue($store) : [];
    }

    private function pagePayload(TestResponse $response): string
    {
        preg_match('#<script data-page="app" type="application/json">(.*?)</script>#s', (string) $response->getContent(), $match);

        return $match[1] ?? '';
    }
}
