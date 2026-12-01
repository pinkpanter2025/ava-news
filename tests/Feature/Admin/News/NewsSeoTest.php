<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\CreateNews;
use App\Filament\Resources\News\Pages\EditNews;
use App\Jobs\RecalculateSeoScoresJob;
use App\Models\Media;
use App\Models\News;
use App\Models\Revision;
use App\Models\Tag;
use App\Services\News\RevisionRestorer;
use App\Services\Seo\NewsSeoScorer;
use App\Services\Seo\NewsSettingsSeoAnalyzer;
use App\Services\Seo\SeoAnalyzer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** نوار سئوی زنده در فرم خبر، ذخیره‌ی seo_score و کلمه کلیدی، محاسبه‌ی گروهی */
class NewsSeoTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    private function tag(string $name): Tag
    {
        return Tag::create(['name' => ['fa' => $name], 'slug' => 'tag-'.md5($name)]);
    }

    // ---- ذخیره‌ی امتیاز ----

    public function test_score_and_issues_are_stored_when_news_is_created(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);

        $stored = News::query()->findOrFail($news->id);
        $this->assertIsInt($stored->seo_score);
        $this->assertGreaterThanOrEqual(0, $stored->seo_score);
        $this->assertLessThanOrEqual(100, $stored->seo_score);
        $this->assertContains(SeoAnalyzer::KEYWORD_IN_TITLE, $stored->seo_issues ?? []);
        $this->assertContains(SeoAnalyzer::TAGS, $stored->seo_issues ?? []);
    }

    public function test_form_saves_focus_keyword_and_recomputes_the_score(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, [
                'title' => ['fa' => 'رشد شاخص بورس تهران در معاملات امروز بازار', 'en' => null],
                'focus_keyword' => ['fa' => 'بورس تهران', 'en' => null],
                'tags' => [$this->tag('الف')->id, $this->tag('ب')->id],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $news = News::query()->firstOrFail();
        $this->assertSame('بورس تهران', $news->getTranslation('focus_keyword', 'fa'));
        $this->assertNotContains(SeoAnalyzer::KEYWORD_IN_TITLE, $news->seo_issues ?? []);
        // برچسب‌ها بعد از ذخیره‌ی خبر همگام می‌شوند؛ امتیاز با شمارش برچسب دوباره حساب شده است
        $this->assertNotContains(SeoAnalyzer::TAGS, $news->seo_issues ?? []);
    }

    public function test_editing_the_keyword_updates_the_stored_score_and_edit_form_loads_it(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Draft, ['title' => ['fa' => 'رشد شاخص بورس تهران در معاملات امروز بازار', 'en' => 'Tehran stock index rises']]);
        $before = $news->fresh()?->seo_score;

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['focus_keyword' => ['fa' => 'بورس تهران']])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $news->fresh();
        $this->assertGreaterThan($before, $fresh?->seo_score);
        $this->assertNotContains(SeoAnalyzer::KEYWORD_IN_TITLE, $fresh?->seo_issues ?? []);

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->assertSet('data.focus_keyword.fa', 'بورس تهران');
    }

    public function test_keyword_is_plain_single_line_text_with_a_length_cap(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['focus_keyword' => ['fa' => "<b>بورس</b>\n<script>x()</script> تهران", 'en' => null]]))
            ->call('create')
            ->assertHasNoFormErrors();

        $keyword = News::query()->firstOrFail()->getTranslation('focus_keyword', 'fa');
        $this->assertStringNotContainsString('<', $keyword);
        $this->assertStringNotContainsString("\n", $keyword);

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['title' => ['fa' => 'خبر دیگر', 'en' => null], 'focus_keyword' => ['fa' => str_repeat('ب', 101), 'en' => null]]))
            ->call('create')
            ->assertHasFormErrors(['focus_keyword.fa']);
    }

    public function test_featured_alt_and_tags_changes_refresh_the_score(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);
        $this->assertContains(SeoAnalyzer::IMAGE_ALT, $news->fresh()?->seo_issues ?? []);

        /** @var Media $media */
        $media = $news->featuredMedia;
        $media->setTranslation('alt', 'fa', 'متن جایگزین')->save();
        $news->touch();
        $news->setTranslation('title', 'fa', 'عنوان تازه برای محاسبه دوباره')->save();
        $this->assertNotContains(SeoAnalyzer::IMAGE_ALT, $news->fresh()?->seo_issues ?? []);

        $news->tags()->sync([$this->tag('پ')->id, $this->tag('ت')->id]);
        app(NewsSeoScorer::class)->refresh($news);
        $this->assertNotContains(SeoAnalyzer::TAGS, $news->fresh()?->seo_issues ?? []);
    }

    public function test_refreshing_the_score_does_not_create_revisions_logs_or_touch_updated_at(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);
        $revisions = Revision::query()->count();
        $logs = DB::table('activity_log')->count();
        $updatedAt = $news->fresh()?->updated_at;

        $this->travel(5)->minutes();
        app(NewsSeoScorer::class)->refresh($news->fresh());

        $this->assertSame($revisions, Revision::query()->count());
        $this->assertSame($logs, DB::table('activity_log')->count());
        $this->assertTrue($updatedAt?->equalTo($news->fresh()?->updated_at));
    }

    public function test_restoring_a_revision_keeps_the_focus_keyword(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Draft, ['focus_keyword' => ['fa' => 'کلمه کلیدی']]);
        $news->setTranslation('title', 'fa', 'تیتر ویرایش‌شده')->save();
        $first = Revision::query()->where('news_id', $news->id)->orderBy('id')->firstOrFail();

        app(RevisionRestorer::class)->restore($first, $editor);

        $this->assertSame('کلمه کلیدی', $news->fresh()?->getTranslation('focus_keyword', 'fa'));
    }

    // ---- نوار زنده ----

    public function test_live_bar_shows_score_label_and_checks_for_persian(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor);

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->assertSee('سئوی فارسی')
            ->assertSee('از ۱۰۰')
            ->assertSeeHtml('role="progressbar"')
            ->assertSeeHtml('data-seo-check="'.SeoAnalyzer::TITLE_LENGTH.'"')
            ->assertSee('✓')
            ->assertSee('✗')
            ->assertSee('ابتدا کلمه کلیدی اصلی را در فیلد');
    }

    public function test_live_bar_updates_with_the_form_state(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Draft, ['title' => ['fa' => 'رشد شاخص بورس تهران در معاملات امروز بازار', 'en' => 'Tehran stock index rises']]);

        $component = Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->assertSeeHtml('data-seo-check="keyword_in_title" data-passed="0"');

        $component
            ->set('data.focus_keyword.fa', 'بورس تهران')
            ->assertSeeHtml('data-seo-check="keyword_in_title" data-passed="1"');
    }

    public function test_settings_tab_has_live_seo_bars_that_update_for_shared_tag_settings(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $first = $this->tag('برچسب اول');
        $second = $this->tag('برچسب دوم');

        $component = Livewire::test(CreateNews::class);
        $html = $component->html();

        $this->assertSame(2, substr_count($html, 'data-seo-bar="fa"'));
        $this->assertSame(2, substr_count($html, 'data-seo-bar="en"'));
        $this->assertSame(2, substr_count($html, 'data-seo-scope="تنظیمات"'));
        $this->assertStringNotContainsString('data-seo-check="settings_title_length"', $html);

        $component->set('data.tags', [$first->id, $second->id]);
        $html = $component->html();

        // نسخه‌ی انگلیسی تا روشن‌شدن en_enabled امتیاز نمی‌گیرد؛ نوار تنظیمات فارسی با برچسب‌ها تازه می‌شود
        $this->assertSame(1, substr_count($html, 'data-seo-check="settings_tags" data-passed="1"'));

        $component->set('data.en_enabled', true);

        $this->assertSame(2, substr_count($component->html(), 'data-seo-check="settings_tags" data-passed="1"'));
    }

    public function test_settings_seo_analyzer_only_scores_settings_fields_used_by_article_metadata(): void
    {
        $state = [
            'title' => '',
            'lead' => '',
            'body' => [],
            'category_id' => 1,
            'tags' => [1, 2],
            'type' => 'text',
            'featured_image' => 'news/cover.webp',
            'featured_alt' => ['fa' => 'تصویر خبر', 'en' => 'News image'],
            'author_id' => 1,
            'status' => NewsStatus::Scheduled->value,
            'published_at' => now(),
        ];

        $report = app(NewsSettingsSeoAnalyzer::class)->analyze($state, 'fa');

        $this->assertSame([
            'settings_category',
            'settings_tags',
            'settings_image',
            'settings_image_alt',
            'settings_type',
            'settings_author',
            'settings_published_at',
        ], array_map(fn ($check): string => $check->key, $report->checks));
        $this->assertSame(100, $report->score);
    }

    public function test_english_bar_is_hidden_until_english_version_is_on(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor);

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->assertSeeHtml('data-seo-bar="en" data-seo-state="disabled"')
            ->assertSee('کلید «نسخه انگلیسی» را روشن کنید')
            ->set('data.en_enabled', true)
            ->assertSeeHtml('data-seo-bar="en" data-seo-state="ready"');
    }

    public function test_live_bar_does_not_run_database_queries_per_analysis(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor);

        $component = Livewire::test(EditNews::class, ['record' => $news->getRouteKey()]);

        DB::enableQueryLog();
        $component->set('data.focus_keyword.fa', 'عبارت');
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'from `news`') && str_contains($query, 'body'))->count();

        // نوار فقط state فرم را تحلیل می‌کند؛ متن خبر دوباره از دیتابیس خوانده نمی‌شود
        $this->assertSame(0, $queries);
    }

    // ---- محاسبه‌ی گروهی ----

    public function test_chunk_refresh_walks_all_news_in_id_order_and_ends_with_null(): void
    {
        $editor = $this->makePanelUser('editor');
        $a = $this->makeNews($editor);
        $b = $this->makeNews($editor);
        $c = $this->makeNews($editor);
        DB::table('news')->update(['seo_score' => null, 'seo_issues' => null]);

        $scorer = app(NewsSeoScorer::class);
        $step = $scorer->refreshChunk(0);

        $this->assertSame(['last' => $c->id, 'count' => 3], $step);
        $this->assertNull($scorer->refreshChunk($c->id));
        $this->assertSame(0, News::query()->whereNull('seo_score')->count());
        $this->assertNotNull($a->fresh()?->seo_score);
        $this->assertNotNull($b->fresh()?->seo_score);
    }

    public function test_recalculation_job_updates_everything_and_records_the_run(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->makeNews($editor);
        $this->makeNews($editor);
        DB::table('news')->update(['seo_score' => null, 'seo_issues' => null]);

        RecalculateSeoScoresJob::dispatchSync();

        $this->assertSame(0, News::query()->whereNull('seo_score')->count());
        $run = app(NewsSeoScorer::class)->lastRun();
        $this->assertSame('done', $run['status'] ?? null);
        $this->assertSame(2, $run['processed'] ?? null);
    }

    public function test_trashed_news_is_not_scored_by_the_job_but_keeps_its_value(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);
        $news->delete();
        DB::table('news')->where('id', $news->id)->update(['seo_score' => 77]);

        RecalculateSeoScoresJob::dispatchSync();

        $this->assertSame(77, News::withTrashed()->findOrFail($news->id)->seo_score);
    }
}
