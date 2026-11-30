<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\ListNews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** فهرست اخبار: ستون‌ها، جستجو، فیلترها و بهینه بودن کوئری */
class NewsListTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_search_matches_persian_and_english_titles(): void
    {
        $editor = $this->makePanelUser('editor');
        $fa = $this->makeNews($editor, NewsStatus::Draft, ['title' => ['fa' => 'زمین‌لرزه تهران', 'en' => 'Quake']]);
        $en = $this->makeNews($editor, NewsStatus::Draft, ['title' => ['fa' => 'اقتصاد', 'en' => 'Economy report']]);
        $other = $this->makeNews($editor, NewsStatus::Draft, ['title' => ['fa' => 'ورزش', 'en' => 'Sport']]);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)
            ->searchTable('زمین')
            ->assertCanSeeTableRecords([$fa])
            ->assertCanNotSeeTableRecords([$en, $other])
            ->searchTable('economy')
            ->assertCanSeeTableRecords([$en])
            ->assertCanNotSeeTableRecords([$fa, $other])
            // علامت % جستجو را به الگوی «همه» تبدیل نمی‌کند
            ->searchTable('%')
            ->assertCanNotSeeTableRecords([$fa, $en, $other]);
    }

    public function test_filters_status_category_author_type_breaking_and_date_range(): void
    {
        $editor = $this->makePanelUser('editor');
        $reporter = $this->makePanelUser('reporter');
        $politics = $this->makeCategory('سیاسی');
        $sport = $this->makeCategory('ورزشی');

        $a = $this->makeNews($reporter, NewsStatus::Published, ['category_id' => $politics->id, 'published_at' => now()->setDate(2026, 10, 1)]);
        $b = $this->makeNews($editor, NewsStatus::Pending, ['category_id' => $sport->id, 'is_breaking' => true, 'type' => 'video']);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)
            ->filterTable('status', 'published')->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b])
            ->removeTableFilters()
            ->filterTable('category_id', $sport->id)->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a])
            ->removeTableFilters()
            ->filterTable('author_id', $reporter->id)->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b])
            ->removeTableFilters()
            ->filterTable('type', 'video')->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a])
            ->removeTableFilters()
            ->filterTable('is_breaking', true)->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a])
            ->removeTableFilters()
            ->filterTable('date_range', ['from' => '2026-09-25', 'until' => '2026-10-05'])->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b]);
    }

    public function test_columns_show_persian_status_breaking_and_date(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Published, ['is_breaking' => true, 'published_at' => now()->setDate(2026, 11, 2)->setTime(14, 30)]);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)
            ->assertSee('منتشرشده')
            ->assertSee('۱۴۰۵/۰۸/۱۱ ۱۴:۳۰');

        Livewire::test(ListNews::class)->assertTableColumnStateSet('is_breaking', 'فوری', $news);
    }

    public function test_news_list_hides_secondary_columns_by_default_but_keeps_them_selectable(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->makeNews($editor);
        $this->actingAs($editor, 'admin');

        $table = Livewire::test(ListNews::class)->instance()->getTable();
        $visible = [];
        $hidden = [];
        foreach ($table->getColumns() as $column) {
            $column->isToggledHiddenByDefault() ? $hidden[] = $column->getName() : $visible[] = $column->getName();
        }

        $this->assertSame(['thumb', 'title', 'status', 'published_at'], $visible);
        $this->assertEqualsCanonicalizing(['raw_source', 'source', 'category', 'author.name', 'is_breaking', 'views_count', 'reject_reason'], $hidden);
        foreach ($table->getColumns() as $column) {
            if ($column->isToggledHiddenByDefault()) {
                $this->assertTrue($column->isToggleable(), $column->getName());
            }
        }
    }

    public function test_list_query_count_does_not_grow_with_rows(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        foreach (range(1, 2) as $_) {
            $this->makeNews($editor, NewsStatus::Published);
        }
        Livewire::test(ListNews::class);
        $few = $this->countQueries(fn () => Livewire::test(ListNews::class));

        foreach (range(1, 12) as $_) {
            $this->makeNews($editor, NewsStatus::Published);
        }
        $many = $this->countQueries(fn () => Livewire::test(ListNews::class));

        $this->assertSame($few, $many);
    }

    public function test_list_is_paginated(): void
    {
        $editor = $this->makePanelUser('editor');
        foreach (range(1, 12) as $_) {
            $this->makeNews($editor);
        }
        $this->actingAs($editor, 'admin');

        $component = Livewire::test(ListNews::class)->set('tableRecordsPerPage', 10);

        // فقط ۱۰ ردیف در صفحه اول بارگذاری می‌شود، نه همه ۱۲ خبر
        $this->assertCount(10, $component->instance()->getTableRecords());
    }

    private function countQueries(\Closure $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
