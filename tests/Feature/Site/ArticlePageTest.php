<?php

namespace Tests\Feature\Site;

use App\Enums\CommentStatus;
use App\Enums\NewsStatus;
use App\Models\Category;
use App\Models\Comment;
use App\Models\Feature;
use App\Models\News;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\Tag;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** صفحه‌ی خبر: نمایش، ریدایرکت نامک، لینک کوتاه، نظرها، فرم نظر و نظرسنجی */
class ArticlePageTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private User $author;

    private News $news;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
        $this->author = User::factory()->create(['username' => 'reporter1']);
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

    private function toggleFeature(string $key, bool $enabled): void
    {
        $feature = Feature::query()->where('key', $key)->firstOrFail();
        $feature->is_enabled = $enabled;
        $feature->save();
        Cache::flush();
    }

    private function path(?News $news = null): string
    {
        return ($news ?? $this->news)->publicPath();
    }

    public function test_article_page_renders_with_breadcrumb_author_and_tags(): void
    {
        $tag = Tag::create(['name' => ['fa' => 'برچسب آزمایشی'], 'slug' => 'bar-chasb']);
        $this->news->tags()->attach($tag->id);
        Cache::flush();

        $this->get($this->path())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/news/show')
            ->where('article.id', $this->news->id)
            ->where('article.author.name', $this->author->name)
            ->where('article.author.url', '/author/reporter1')
            ->where('article.tags.0.name', 'برچسب آزمایشی')
            ->where('article.breadcrumb.0.url', '/')
            ->where('article.short_path', '/n/'.$this->news->id)
            ->has('article.image.src'));
    }

    public function test_wrong_slug_redirects_permanently_to_the_correct_one(): void
    {
        $this->get('/news/'.$this->news->id.'/old-slug')
            ->assertStatus(301)
            ->assertRedirect($this->path());

        // شناسه نادرست یا خبر پیش‌نویس ۴۰۴ است
        $this->get('/news/999999/x')->assertNotFound();
        $draft = $this->makeNews($this->author, NewsStatus::Draft);
        $this->get($this->path($draft))->assertNotFound();
    }

    public function test_news_in_hidden_category_is_not_found(): void
    {
        $hidden = $this->makeCategory('پنهان', null, false);
        $news = $this->published(['category_id' => $hidden->id]);

        $this->get($this->path($news))->assertNotFound();
    }

    public function test_short_link_redirects_to_full_url(): void
    {
        $this->get('/n/'.$this->news->id)->assertStatus(301)->assertRedirect($this->path());
        $this->get('/n/999999')->assertNotFound();
    }

    public function test_only_approved_comments_show_and_staff_reply_has_fixed_name(): void
    {
        $approved = Comment::create(['news_id' => $this->news->id, 'guest_name' => 'علی', 'body' => 'نظر تأییدشده', 'status' => CommentStatus::Approved]);
        Comment::create(['news_id' => $this->news->id, 'guest_name' => 'رد', 'body' => 'نظر منتظر', 'status' => CommentStatus::Pending]);
        Comment::create(['news_id' => $this->news->id, 'user_id' => $this->author->id, 'parent_id' => $approved->id, 'body' => 'پاسخ رسمی', 'status' => CommentStatus::Approved, 'is_staff_reply' => true]);

        $this->get($this->path())->assertInertia(fn (Assert $page) => $page
            ->has('comments', 1)
            ->where('comments.0.name', 'علی')
            ->where('comments.0.replies.0.name', 'پاسخ آوا نیوز')
            ->where('comments.0.replies.0.staff', true));

        // نام و شناسه‌ی کاربر داخلی هرگز به مرورگر نمی‌رود
        $this->get($this->path())->assertDontSee($this->author->email);

        $this->toggleFeature('comments', false);
        $this->get($this->path())->assertInertia(fn (Assert $page) => $page->has('comments', 0));
    }

    public function test_guest_comment_is_saved_as_pending_with_cleaned_text(): void
    {
        $this->post('/news/'.$this->news->id.'/comments', ['name' => 'مهمان', 'body' => '<b>سلام</b> دنیا'])->assertRedirect();

        $comment = Comment::query()->firstOrFail();
        $this->assertSame(CommentStatus::Pending, $comment->status);
        $this->assertSame('سلام دنیا', $comment->body);
        $this->assertNull($comment->user_id);
    }

    public function test_member_comment_uses_account_and_no_captcha(): void
    {
        config(['captcha.enabled' => true]);
        $member = User::factory()->create();

        $this->actingAs($member)->post('/news/'.$this->news->id.'/comments', ['body' => 'نظر عضو'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($member->id, Comment::query()->firstOrFail()->user_id);
    }

    public function test_guest_needs_captcha_when_enabled(): void
    {
        config(['captcha.enabled' => true]);

        $this->post('/news/'.$this->news->id.'/comments', ['body' => 'بدون کد'])->assertSessionHasErrors('captcha');
        $this->post('/news/'.$this->news->id.'/comments', ['body' => 'کد غلط', 'captcha' => '00000'])->assertSessionHasErrors('captcha');
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_honeypot_short_body_and_feature_off_are_rejected(): void
    {
        $url = '/news/'.$this->news->id.'/comments';

        $this->post($url, ['body' => 'متن درست', 'website' => 'http://spam'])->assertSessionHasErrors('website');
        $this->post($url, ['body' => 'ab'])->assertSessionHasErrors('body');
        $this->assertSame(0, Comment::query()->count());

        $this->toggleFeature('comments', false);
        $this->post($url, ['body' => 'متن درست'])->assertNotFound();
    }

    public function test_duplicate_comment_from_same_ip_is_ignored(): void
    {
        $url = '/news/'.$this->news->id.'/comments';
        $this->post($url, ['body' => 'یک نظر تکراری']);
        $this->post($url, ['body' => 'یک نظر تکراری']);

        $this->assertSame(1, Comment::query()->count());
    }

    /** @return array{0: Poll, 1: PollOption, 2: PollOption} */
    private function makePoll(?\DateTimeInterface $endsAt = null): array
    {
        $poll = Poll::create(['question' => ['fa' => 'سؤال؟'], 'is_active' => true, 'news_id' => $this->news->id, 'ends_at' => $endsAt]);
        $a = PollOption::create(['poll_id' => $poll->id, 'title' => ['fa' => 'الف'], 'sort_order' => 1]);
        $b = PollOption::create(['poll_id' => $poll->id, 'title' => ['fa' => 'ب'], 'sort_order' => 2]);

        return [$poll, $a, $b];
    }

    public function test_poll_hides_results_until_voted_and_allows_one_vote(): void
    {
        [$poll, $a] = $this->makePoll();

        $this->get($this->path())->assertInertia(fn (Assert $page) => $page
            ->where('poll.voted', false)
            ->where('poll.options.0.percent', null));

        $this->post('/polls/'.$poll->id.'/vote', ['option' => $a->id])->assertSessionHasNoErrors();
        $this->assertSame(1, $a->fresh()?->votes_count);

        $this->get($this->path())->assertInertia(fn (Assert $page) => $page
            ->where('poll.voted', true)
            ->where('poll.options.0.percent', '۱۰۰'));

        // رأی دوم از همان آی‌پی رد می‌شود
        $this->post('/polls/'.$poll->id.'/vote', ['option' => $a->id])->assertSessionHasErrors('option');
        $this->assertSame(1, $a->fresh()?->votes_count);
    }

    public function test_poll_rejects_closed_poll_foreign_option_and_feature_off(): void
    {
        [$closed, $option] = $this->makePoll(now()->subMinute());
        $this->post('/polls/'.$closed->id.'/vote', ['option' => $option->id])->assertNotFound();

        [$poll] = $this->makePoll();
        $this->post('/polls/'.$poll->id.'/vote', ['option' => $option->id])->assertSessionHasErrors('option');

        $this->toggleFeature('polls', false);
        $this->post('/polls/'.$poll->id.'/vote', ['option' => $option->id])->assertNotFound();
        $this->get($this->path())->assertInertia(fn (Assert $page) => $page->where('poll', null));
    }

    public function test_poll_of_unpublished_or_deleted_news_rejects_votes(): void
    {
        [$poll, $option] = $this->makePoll();

        foreach ([NewsStatus::Draft, NewsStatus::Pending, NewsStatus::Scheduled, NewsStatus::Rejected] as $status) {
            $this->news->forceFill(['status' => $status->value])->saveQuietly();
            $this->post('/polls/'.$poll->id.'/vote', ['option' => $option->id])->assertNotFound();
        }

        // زمان‌بندی‌شده برای آینده هم هنوز منتشر نیست
        $this->news->forceFill(['status' => NewsStatus::Published->value, 'published_at' => now()->addHour()])->saveQuietly();
        $this->post('/polls/'.$poll->id.'/vote', ['option' => $option->id])->assertNotFound();

        $this->news->forceFill(['published_at' => now()->subHour()])->saveQuietly();
        $this->news->delete();
        $this->post('/polls/'.$poll->id.'/vote', ['option' => $option->id])->assertNotFound();
        $this->assertSame(0, $option->fresh()?->votes_count);

        // خبر دوباره منتشر و دیدنی: رأی پذیرفته می‌شود
        $this->news->restore();
        $this->post('/polls/'.$poll->id.'/vote', ['option' => $option->id])->assertSessionHasNoErrors();
        $this->assertSame(1, $option->fresh()?->votes_count);
    }

    public function test_category_news_appears_in_related_and_page_queries_are_stable(): void
    {
        $category = Category::query()->findOrFail($this->news->category_id);
        $this->published(['category_id' => $category->id]);
        Cache::flush();
        // ثبت بازدید (آمارگیر) در شمارش کوئری‌های خود صفحه نیاید
        Queue::fake();

        DB::enableQueryLog();
        $this->get($this->path())->assertOk()->assertInertia(fn (Assert $page) => $page->has('related', 1));
        $before = count(DB::getQueryLog());

        foreach (range(1, 4) as $i) {
            $this->published(['category_id' => $category->id]);
        }
        Cache::flush();
        DB::flushQueryLog();
        $this->get($this->path())->assertOk();

        // بدون N+1: مرتبط‌های بیشتر کوئری اضافه نمی‌کنند
        $this->assertSame($before, count(DB::getQueryLog()));
    }
}
