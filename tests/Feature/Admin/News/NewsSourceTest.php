<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Enums\RssItemStatus;
use App\Filament\Resources\News\Pages\EditNews;
use App\Filament\Resources\News\Pages\ListNews;
use App\Filament\Resources\PendingNews\Pages\ListPendingNews;
use App\Models\ImportBatch;
use App\Models\ImportMapEntry;
use App\Models\News;
use App\Models\NewsImport;
use App\Models\RssFeed;
use App\Models\RssItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** نشان و فیلتر «منبع خبر»: دستی، RSS با نام فید، واردشده از بکاپ، ایمپورت اکسل */
class NewsSourceTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private User $editor;

    private News $manual;

    private News $rss;

    private News $otherRss;

    private News $backup;

    private News $excel;

    private RssFeed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->editor = $this->makePanelUser('editor');

        $this->feed = RssFeed::create(['title' => 'فید خبرگزاری الف', 'url' => 'https://example.test/a']);
        $otherFeed = RssFeed::create(['title' => 'فید دیگر', 'url' => 'https://example.test/b']);

        $this->manual = $this->makeNews($this->editor, NewsStatus::Pending);
        $this->rss = $this->makeNews($this->editor, NewsStatus::Pending, ['is_auto_generated' => true, 'rss_item_id' => $this->item($this->feed, 'a')->id]);
        $this->otherRss = $this->makeNews($this->editor, NewsStatus::Pending, ['is_auto_generated' => true, 'rss_item_id' => $this->item($otherFeed, 'b')->id]);

        $this->backup = $this->makeNews($this->editor, NewsStatus::Pending);
        $batch = ImportBatch::create(['file_name' => 'x.sqlite3', 'file_hash' => 'h', 'status' => 'done']);
        ImportMapEntry::create(['batch_id' => $batch->id, 'entity' => 'news', 'source_key' => '1', 'target_id' => $this->backup->id, 'created' => true]);

        $this->excel = $this->makeNews($this->editor, NewsStatus::Pending);
        $import = NewsImport::create(['user_id' => $this->editor->id, 'original_name' => 'n.xlsx', 'path' => 'n.xlsx']);
        News::query()->whereKey($this->excel->id)->toBase()->update(['news_import_id' => $import->id]);

        $this->actingAs($this->editor, 'admin');
    }

    private function item(RssFeed $feed, string $guid): RssItem
    {
        return RssItem::create(['rss_feed_id' => $feed->id, 'guid' => $guid, 'original_title' => 't', 'original_body' => 'b', 'original_url' => 'https://example.test/'.$guid, 'fingerprint' => $guid, 'status' => RssItemStatus::New]);
    }

    public function test_list_shows_source_badge_with_feed_name(): void
    {
        Livewire::test(ListNews::class)
            ->assertTableColumnStateSet('source', 'RSS · فید خبرگزاری الف', $this->rss)
            ->assertTableColumnStateSet('source', 'واردشده از بکاپ', $this->backup)
            ->assertTableColumnStateSet('source', 'ایمپورت اکسل', $this->excel)
            ->assertTableColumnStateSet('source', null, $this->manual);
    }

    public function test_pending_queue_shows_rss_badge(): void
    {
        Livewire::test(ListPendingNews::class)->assertTableColumnStateSet('source', 'RSS · فید خبرگزاری الف', $this->rss);
    }

    public function test_source_filter_by_type_and_feed(): void
    {
        $filter = fn (array $data) => Livewire::test(ListNews::class)->filterTable('source', $data);

        $filter(['type' => 'manual'])->assertCanSeeTableRecords([$this->manual])->assertCanNotSeeTableRecords([$this->rss, $this->otherRss, $this->backup, $this->excel]);
        $filter(['type' => 'rss'])->assertCanSeeTableRecords([$this->rss, $this->otherRss])->assertCanNotSeeTableRecords([$this->manual, $this->backup, $this->excel]);
        $filter(['type' => 'rss', 'feed' => $this->feed->id])->assertCanSeeTableRecords([$this->rss])->assertCanNotSeeTableRecords([$this->otherRss, $this->manual]);
        $filter(['type' => 'backup'])->assertCanSeeTableRecords([$this->backup])->assertCanNotSeeTableRecords([$this->manual, $this->rss, $this->excel]);
        $filter(['type' => 'excel'])->assertCanSeeTableRecords([$this->excel])->assertCanNotSeeTableRecords([$this->manual, $this->rss, $this->backup]);
    }

    public function test_news_form_shows_source_type(): void
    {
        Livewire::test(EditNews::class, ['record' => $this->rss->getKey()])->assertSee('نوع منبع: RSS · فید خبرگزاری الف');
        Livewire::test(EditNews::class, ['record' => $this->manual->getKey()])->assertSee('نوع منبع: دستی');
    }
}
