<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\NewsResource;
use App\Filament\Resources\News\Pages\ListNews;
use App\Models\Media;
use App\Models\News;
use App\Models\Revision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** فیلدهای داخلی در خروجی JSON/آرایه نمی‌آیند، ولی دسترسی مستقیم و پنل سالم می‌ماند */
class HiddenAttributesTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const NEWS_HIDDEN = ['reject_reason', 'author_id', 'is_auto_generated', 'rss_item_id', 'source_url'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_internal_news_fields_are_not_serialized_but_still_readable(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($reporter, NewsStatus::Rejected, [
            'reject_reason' => 'منبع ندارد',
            'is_auto_generated' => true,
            'source_url' => 'https://source.test/a',
        ]);

        $array = $news->fresh()?->toArray() ?? [];
        $json = (string) $news->fresh()?->toJson();

        foreach (self::NEWS_HIDDEN as $field) {
            $this->assertArrayNotHasKey($field, $array, "{$field} نباید در toArray باشد");
            $this->assertStringNotContainsString("\"{$field}\"", $json);
        }
        $this->assertStringNotContainsString('source.test', $json);

        // دسترسی مستقیم (صف تأیید، بنر دلیل رد، فهرست) سالم می‌ماند
        $fresh = $news->fresh();
        $this->assertSame('منبع ندارد', $fresh?->reject_reason);
        $this->assertSame($reporter->id, $fresh?->author_id);
        $this->assertTrue($fresh?->is_auto_generated);
        $this->assertSame('https://source.test/a', $fresh?->source_url);
    }

    public function test_media_and_revision_internal_fields_are_hidden(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);
        $media = Media::query()->findOrFail($news->featured_media_id);
        $media->forceFill(['uploaded_by' => $editor->id])->save();
        $revision = Revision::query()->where('news_id', $news->id)->firstOrFail();

        $this->assertArrayNotHasKey('uploaded_by', $media->fresh()?->toArray() ?? []);
        $this->assertSame($editor->id, $media->fresh()?->uploaded_by);

        $revisionArray = $revision->toArray();
        $this->assertArrayNotHasKey('data', $revisionArray);
        $this->assertArrayNotHasKey('user_id', $revisionArray);
        $this->assertIsArray($revision->data);
    }

    public function test_panel_screens_that_read_hidden_fields_still_work(): void
    {
        $editor = $this->makePanelUser('editor');
        $reporter = $this->makePanelUser('reporter');
        $rejected = $this->makeNews($reporter, NewsStatus::Rejected, ['reject_reason' => 'دلیل نمونه']);
        $this->actingAs($editor, 'admin');

        $this->get(NewsResource::getUrl('edit', ['record' => $rejected]))->assertOk()->assertSee('دلیل نمونه');
        Livewire::test(ListNews::class)->assertCanSeeTableRecords([$rejected])->assertSee('دلیل نمونه');
        $this->assertInstanceOf(News::class, $rejected);
    }
}
