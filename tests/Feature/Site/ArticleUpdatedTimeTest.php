<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Models\Feature;
use App\Models\News;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** «به‌روزرسانی: …» در صفحه‌ی خبر: فقط بعد از ویرایش محتوایی و بیش از ۱۰ دقیقه پس از انتشار */
class ArticleUpdatedTimeTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private News $news;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
        $author = User::factory()->create(['username' => 'reporter1']);
        $this->news = $this->makeNews($author, NewsStatus::Draft, ['published_at' => now()->subHours(3), 'en_enabled' => true]);
        $this->news->status = NewsStatus::Published;
        $this->news->save();
    }

    private function edit(string $title): void
    {
        $news = News::query()->findOrFail($this->news->id);
        $news->setTranslation('title', 'fa', $title)->save();
        Cache::flush();
    }

    public function test_feature_is_on_by_default_and_unedited_news_has_no_update_time(): void
    {
        $this->assertTrue(Feature::query()->where('key', 'news_updated_at')->value('is_enabled'));

        $this->get($this->news->publicPath())->assertInertia(fn (Assert $page) => $page->where('article.updated', null));
    }

    public function test_content_edit_after_ten_minutes_shows_update_time_in_both_languages(): void
    {
        $this->edit('عنوان ویرایش‌شده');

        $this->get($this->news->publicPath())->assertInertia(fn (Assert $page) => $page->where('article.updated', fn ($value): bool => is_string($value) && $value !== ''));

        $slug = rawurlencode((string) $this->news->getTranslation('slug', 'en', false));
        $this->get("/en/news/{$this->news->id}/{$slug}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('article.updated', fn ($value): bool => is_string($value) && $value !== ''));
    }

    public function test_edit_within_ten_minutes_of_publication_is_not_shown(): void
    {
        News::query()->whereKey($this->news->id)->toBase()->update(['published_at' => now()->subMinutes(5)]);
        $this->edit('اصلاح فوری');

        $this->get($this->news->publicPath())->assertInertia(fn (Assert $page) => $page->where('article.updated', null));
    }

    public function test_views_and_status_changes_do_not_count_as_an_update(): void
    {
        News::query()->whereKey($this->news->id)->increment('views_count');
        $news = News::query()->findOrFail($this->news->id);
        $news->is_breaking = true;
        $news->save();
        Cache::flush();

        $this->assertNull(News::query()->findOrFail($this->news->id)->content_updated_at);
        $this->get($this->news->publicPath())->assertInertia(fn (Assert $page) => $page->where('article.updated', null));
    }

    public function test_feature_off_hides_update_time(): void
    {
        $this->edit('عنوان ویرایش‌شده');
        $feature = Feature::query()->where('key', 'news_updated_at')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();

        $this->get($this->news->publicPath())->assertInertia(fn (Assert $page) => $page->where('article.updated', null));
    }

    public function test_schema_date_modified_follows_content_edit_not_views(): void
    {
        News::query()->whereKey($this->news->id)->increment('views_count');
        Cache::flush();
        $before = $this->get($this->news->publicPath())->getContent();
        $published = News::query()->findOrFail($this->news->id)->published_at->toIso8601String();
        $this->assertStringContainsString('"dateModified":"'.str_replace('/', '\/', $published).'"', $before);

        $this->edit('عنوان ویرایش‌شده');
        $modified = News::query()->findOrFail($this->news->id)->content_updated_at->toIso8601String();
        $after = $this->get($this->news->publicPath())->getContent();
        $this->assertStringContainsString('"dateModified":"'.str_replace('/', '\/', $modified).'"', $after);
    }
}
