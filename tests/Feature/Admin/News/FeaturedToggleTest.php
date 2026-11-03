<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\ListNews;
use App\Models\News;
use App\Models\User;
use App\Services\News\NewsFormData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** تیک «گزیده» در فرم خبر و فیلتر آن در فهرست اخبار */
class FeaturedToggleTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    /** @param array<string, mixed> $extra */
    private function save(News $news, User $actor, array $extra): void
    {
        $news->load('featuredMedia');

        app(NewsFormData::class)->save($news, [
            'title' => $news->getTranslations('title'),
            'slug' => $news->getTranslations('slug'),
            'body' => $news->getTranslations('body'),
            'category_id' => $news->category_id,
            'type' => 'text',
            'featured_image' => $news->featuredMedia?->path,
            'is_breaking' => false,
            'published_at' => $news->published_at?->toDateTimeString(),
            'author_id' => $news->author_id,
        ] + $extra, $actor);
    }

    public function test_editor_can_toggle_featured_and_value_persists(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Draft);

        $this->save($news, $editor, ['is_featured' => true]);
        $this->assertTrue($news->fresh()?->is_featured);

        // نیامدن کلید یعنی بدون تغییر
        $this->save($news->fresh() ?? $news, $editor, []);
        $this->assertTrue($news->fresh()?->is_featured);

        $this->save($news->fresh() ?? $news, $editor, ['is_featured' => false]);
        $this->assertFalse($news->fresh()?->is_featured);
    }

    public function test_reporter_cannot_set_featured_even_with_tampered_request(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');
        $news = $this->makeNews($reporter, NewsStatus::Draft);

        $this->save($news, $reporter, ['is_featured' => true]);

        $this->assertFalse($news->fresh()?->is_featured);
    }

    public function test_news_list_can_filter_featured(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $featured = $this->makeNews($editor, NewsStatus::Draft);
        $featured->is_featured = true;
        $featured->save();
        $plain = $this->makeNews($editor, NewsStatus::Draft);

        Livewire::test(ListNews::class)
            ->filterTable('is_featured', true)
            ->assertCanSeeTableRecords([$featured])
            ->assertCanNotSeeTableRecords([$plain]);
    }
}
