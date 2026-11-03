<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\NewsResource;
use App\Filament\Resources\SeoOptimizer\Pages\ListSeoOptimizer;
use App\Filament\Resources\SeoOptimizer\SeoOptimizerResource;
use App\Jobs\RecalculateSeoScoresJob;
use App\Models\News;
use App\Services\Seo\NewsSeoScorer;
use App\Services\Seo\SeoAnalyzer;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** بهینه‌ساز سئو: فهرست خبرهای منتشرشده با امتیاز و ایراد، فیلتر، دکمه‌ی محاسبه‌ی دوباره، دسترسی */
class SeoOptimizerTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    private function published(string $title, int $score, array $issues = []): News
    {
        $news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Published, ['title' => ['fa' => $title, 'en' => "T {$title}"]]);
        DB::table('news')->where('id', $news->id)->update(['seo_score' => $score, 'seo_issues' => json_encode($issues)]);

        return $news->fresh() ?? $news;
    }

    public function test_only_published_news_are_listed_sorted_worst_first(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $good = $this->published('خبر خوب', 90);
        $weak = $this->published('خبر ضعیف', 10, [SeoAnalyzer::TAGS]);
        $draft = $this->makeNews($this->makePanelUser('chief_editor'), NewsStatus::Draft);
        $trashed = $this->published('حذف‌شده', 5);
        $trashed->delete();

        Livewire::test(ListSeoOptimizer::class)
            ->assertCanSeeTableRecords([$weak, $good], inOrder: true)
            ->assertCanNotSeeTableRecords([$draft, $trashed]);
    }

    public function test_score_label_and_issue_names_are_shown_in_persian(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $this->published('خبر ضعیف', 10, [SeoAnalyzer::TAGS, SeoAnalyzer::BODY_LENGTH]);
        $this->published('خبر متوسط', 55);
        $this->published('خبر عالی', 95);

        Livewire::test(ListSeoOptimizer::class)
            ->assertSee('۱۰ — ضعیف')
            ->assertSee('۵۵ — متوسط')
            ->assertSee('۹۵ — خوب')
            ->assertSee(SeoAnalyzer::LABELS[SeoAnalyzer::TAGS])
            ->assertSee(SeoAnalyzer::LABELS[SeoAnalyzer::BODY_LENGTH])
            ->assertSee('بدون ایراد');
    }

    public function test_news_without_a_score_is_flagged_as_not_calculated(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $news = $this->published('بی‌امتیاز', 1);
        DB::table('news')->where('id', $news->id)->update(['seo_score' => null, 'seo_issues' => null]);

        Livewire::test(ListSeoOptimizer::class)
            ->assertSee('محاسبه نشده')
            ->assertSee('امتیازها را دوباره محاسبه کنید');
    }

    public function test_filter_by_score_range(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $weak = $this->published('الف', 39);
        $averageLow = $this->published('ب', 40);
        $averageHigh = $this->published('پ', 69);
        $good = $this->published('ت', 70);
        $none = $this->published('ث', 1);
        DB::table('news')->where('id', $none->id)->update(['seo_score' => null]);

        Livewire::test(ListSeoOptimizer::class)
            ->filterTable('score', 'weak')->assertCanSeeTableRecords([$weak])->assertCanNotSeeTableRecords([$averageLow, $averageHigh, $good, $none])
            ->filterTable('score', 'average')->assertCanSeeTableRecords([$averageLow, $averageHigh])->assertCanNotSeeTableRecords([$weak, $good, $none])
            ->filterTable('score', 'good')->assertCanSeeTableRecords([$good])->assertCanNotSeeTableRecords([$weak, $averageLow, $averageHigh, $none])
            ->filterTable('score', 'none')->assertCanSeeTableRecords([$none])->assertCanNotSeeTableRecords([$weak, $good]);
    }

    public function test_filter_by_issue_type_and_ignores_unknown_values(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $noTags = $this->published('بدون برچسب', 50, [SeoAnalyzer::TAGS]);
        $noAlt = $this->published('بدون alt', 50, [SeoAnalyzer::IMAGE_ALT]);
        $both = $this->published('هر دو', 50, [SeoAnalyzer::TAGS, SeoAnalyzer::IMAGE_ALT]);

        Livewire::test(ListSeoOptimizer::class)
            ->filterTable('issue', SeoAnalyzer::TAGS)
            ->assertCanSeeTableRecords([$noTags, $both])->assertCanNotSeeTableRecords([$noAlt])
            ->filterTable('issue', SeoAnalyzer::IMAGE_ALT)
            ->assertCanSeeTableRecords([$noAlt, $both])->assertCanNotSeeTableRecords([$noTags]);

        // مقدار دستکاری‌شده (خارج از فهرست سفید) فیلتر نمی‌شود و به کوئری راه ندارد
        Livewire::test(ListSeoOptimizer::class)
            ->filterTable('issue', '"] OR 1=1 --')
            ->assertCanSeeTableRecords([$noTags, $noAlt, $both]);
    }

    public function test_edit_link_goes_to_the_news_form(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->published('خبر', 30);

        Livewire::test(ListSeoOptimizer::class)
            ->assertTableActionVisible('edit', $news)
            ->assertTableActionHasUrl('edit', NewsResource::getUrl('edit', ['record' => $news]), $news);
    }

    public function test_recalculate_button_queues_the_job_and_shows_the_run(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Queue::fake();

        Livewire::test(ListSeoOptimizer::class)
            ->callAction(TestAction::make('recalculate'))
            ->assertNotified('محاسبه در صف قرار گرفت');

        Queue::assertPushed(RecalculateSeoScoresJob::class, 1);
        $this->assertSame('running', app(NewsSeoScorer::class)->lastRun()['status'] ?? null);

        Livewire::test(ListSeoOptimizer::class)->assertSee('محاسبه در حال انجام است');
    }

    public function test_recalculate_really_fixes_missing_scores_end_to_end(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $news = $this->published('خبر', 1);
        DB::table('news')->where('id', $news->id)->update(['seo_score' => null, 'seo_issues' => null]);

        Livewire::test(ListSeoOptimizer::class)->callAction(TestAction::make('recalculate'));

        $this->assertNotNull($news->fresh()?->seo_score);
        Livewire::test(ListSeoOptimizer::class)->assertSee('آخرین محاسبه‌ی گروهی');
    }

    public function test_only_editors_and_above_can_open_the_optimizer(): void
    {
        foreach (['editor' => true, 'chief_editor' => true, 'super_admin' => true, 'reporter' => false] as $role => $allowed) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $response = $this->get(SeoOptimizerResource::getUrl());
            $allowed ? $response->assertOk() : $response->assertForbidden();
        }
    }

    public function test_optimizer_is_read_only(): void
    {
        $news = $this->published('خبر', 30);
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $this->assertFalse(SeoOptimizerResource::canCreate());
        $this->assertFalse(SeoOptimizerResource::canEdit($news));
        $this->assertFalse(SeoOptimizerResource::canDelete($news));
        $this->assertFalse(SeoOptimizerResource::canDeleteAny());
    }
}
