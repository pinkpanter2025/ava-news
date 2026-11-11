<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/**
 * جستجوی تیتر و لید با ایندکس FULLTEXT.
 *
 * چرا DatabaseTruncation و نه RefreshDatabase: InnoDB ردیف‌های یک تراکنش باز را در FULLTEXT نمی‌بیند و RefreshDatabase
 * هر تست را در تراکنش می‌گذارد. این کلاس بعد از هر تست جدول‌های دیتابیس «تست» را خالی می‌کند تا چیزی به کلاس‌های بعدی نرسد.
 */
class FulltextSearchTest extends TestCase
{
    use BuildsNews;
    use DatabaseTruncation;
    use InteractsWithAdminPanel;

    /**
     * فقط جدول‌هایی که خود این تست پر می‌کند. جدول‌هایی مثل features و ad_slots را migration پر می‌کند (نه seeder)
     * و با خالی شدنشان تست‌های بعدی همین اجرا خراب می‌شوند.
     *
     * @var list<string>
     */
    protected array $tablesToTruncate = ['news', 'news_tag', 'tags', 'media', 'media_news', 'revisions', 'activity_log', 'users', 'categories', 'model_has_roles', 'comments', 'page_visits', 'visit_daily_stats', 'slider_items'];

    private User $author;

    /** خالی کردن جدول‌ها فقط روی دیتابیس تست مجاز است؛ هر دیتابیس دیگر یعنی تنظیم اشتباه و تست متوقف می‌شود */
    protected function beforeTruncatingDatabase(): void
    {
        if (! str_ends_with((string) DB::getDatabaseName(), '_testing')) {
            throw new RuntimeException('این تست فقط روی دیتابیس تست اجرا می‌شود.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['scout.news_fulltext' => true]);
        $this->setUpNews();
        Cache::flush();
        $this->author = User::factory()->create();
    }

    protected function tearDown(): void
    {
        $this->beforeTruncatingDatabase();
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    private function published(string $faTitle, ?string $enTitle = null, array $overrides = []): News
    {
        $news = $this->makeNews($this->author, NewsStatus::Draft, $overrides + [
            'title' => ['fa' => $faTitle] + ($enTitle === null ? [] : ['en' => $enTitle]),
            'published_at' => now()->subHour(),
        ]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    /** @return list<int> */
    private function found(string $term): array
    {
        $ids = [];
        $this->get('/search?q='.urlencode($term))->assertOk()->assertInertia(function (Assert $page) use (&$ids): void {
            $props = $page->toArray()['props'];
            $ids = array_map(fn (array $item): int => $item['id'], $props['items']);
        });
        sort($ids);

        return $ids;
    }

    public function test_title_search_uses_the_fulltext_index_and_finds_whole_words_and_prefixes(): void
    {
        $economy = $this->published('اقتصاد ایران در سال جدید رشد کرد', 'Iran economy grows');
        $sport = $this->published('قهرمانی تیم فوتبال در جام');

        $this->assertSame([$economy->id], $this->found('اقتصاد'));
        // جستجوی پیشوندی
        $this->assertSame([$economy->id], $this->found('اقتص'));
        // همه‌ی واژه‌ها باید باشند
        $this->assertSame([$sport->id], $this->found('فوتبال جام'));
        $this->assertSame([], $this->found('اقتصاد فوتبال'));
        // نسخه‌ی انگلیسی تیتر هم جستجو می‌شود
        $this->assertSame([$economy->id], $this->found('economy'));
    }

    public function test_the_query_really_uses_the_fulltext_index(): void
    {
        $this->published('اقتصاد ایران در سال جدید رشد کرد');

        $plan = DB::select("EXPLAIN SELECT id FROM news WHERE MATCH(search_title, search_lead) AGAINST ('+اقتصاد*' IN BOOLEAN MODE)");

        // قالب EXPLAIN بین نسخه‌ها فرق دارد (MySQL 9: درخت «Full-text index search»؛ MySQL 8.4: ردیف جدولی با type=fulltext)؛
        // در هر دو باید با همین ایندکس متن‌کامل باشد، نه اسکن جدول
        $json = (string) json_encode($plan, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('news_search_fulltext', $json);
        $this->assertTrue(str_contains($json, 'Full-text index search') || str_contains($json, '"type":"fulltext"'), $json);
    }

    public function test_lead_is_searched_and_drafts_and_hidden_news_are_not(): void
    {
        $withLead = $this->published('تیتر ساده', null, ['lead' => ['fa' => 'گزارش ویژه درباره بورس تهران']]);
        $draft = $this->makeNews($this->author, NewsStatus::Draft, ['title' => ['fa' => 'پیش‌نویس بورس مخفی']]);

        $this->assertSame([$withLead->id], $this->found('بورس'));
        $this->assertNotContains($draft->id, $this->found('بورس'));
    }

    public function test_short_words_fall_back_to_like_and_operators_are_neutralised(): void
    {
        $news = $this->published('رشد دو درصدی صادرات');

        // واژه‌ی دو نویسه‌ای در ایندکس InnoDB نیست؛ با LIKE پیدا می‌شود
        $this->assertSame([$news->id], $this->found('دو'));
        // علامت‌های عملگر FULLTEXT خطا نمی‌سازند و عملگر نمی‌شوند
        $this->assertSame([$news->id], $this->found('+صادرات -"رشد'));
        $this->assertSame([], $this->found('*** ~~~'));
        $this->assertSame([$news->id], $this->found('%'.'رشد'));
    }

    public function test_generated_columns_follow_title_edits_without_any_code(): void
    {
        $news = $this->published('عنوان قدیمی');
        $this->assertSame([], $this->found('جدیدتر'));

        $news->title = ['fa' => 'عنوان جدیدتر'];
        $news->save();

        $this->assertSame([$news->id], $this->found('جدیدتر'));
    }
}
