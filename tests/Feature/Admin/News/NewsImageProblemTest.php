<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\ListNews;
use App\Models\ImportBatch;
use App\Models\ImportMapEntry;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** فیلتر «بدون عکس / عکس خراب» و فهرست ممیزی عکس خبرهای واردشده */
class NewsImageProblemTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_filter_finds_news_without_image_and_with_broken_media_in_any_status(): void
    {
        $editor = $this->makePanelUser('editor');
        $ok = $this->makeNews($editor, NewsStatus::Published);
        $none = $this->makeNews($editor, NewsStatus::Pending, withImage: false);
        $broken = $this->makeNews($editor, NewsStatus::Published);
        Media::query()->whereKey($broken->featured_media_id)->update(['size' => 0]);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)
            ->filterTable('image_problem', true)
            ->assertCanSeeTableRecords([$none, $broken])
            ->assertCanNotSeeTableRecords([$ok]);
    }

    public function test_audit_command_lists_imported_news_with_reason_and_missing_files(): void
    {
        $editor = $this->makePanelUser('editor');
        $batch = ImportBatch::create(['file_name' => 'x.sqlite3', 'file_hash' => 'h', 'status' => 'done']);
        $noImage = $this->makeNews($editor, NewsStatus::Pending, withImage: false);
        $missing = $this->makeNews($editor, NewsStatus::Published);
        $good = $this->makeNews($editor, NewsStatus::Published);
        // فایل thumb هیچ‌کدام ساخته نشده؛ برای سالم، سه مسیر را با فایل واقعی می‌سازیم
        foreach ([$noImage, $missing, $good] as $i => $news) {
            ImportMapEntry::create(['batch_id' => $batch->id, 'entity' => 'news', 'source_key' => "k{$i}", 'target_id' => $news->id, 'created' => true, 'meta' => $news === $noImage ? ['reason' => 'external_domain_or_invalid', 'image' => 'https://other.example/a.jpg'] : null]);
        }
        Storage::disk('public')->delete(Media::query()->findOrFail($missing->featured_media_id)->path);
        $goodMedia = Media::query()->findOrFail($good->featured_media_id);
        foreach ([$goodMedia->path, $goodMedia->pathForSize('medium'), $goodMedia->pathForSize('thumb')] as $path) {
            Storage::disk('public')->put($path, str_repeat('x', 500));
        }

        $this->artisan('ava:audit-news-images')
            ->expectsOutputToContain('external_domain_or_invalid')
            ->expectsOutputToContain('فایل گم است')
            ->expectsOutputToContain('تعداد: 2')
            ->assertSuccessful();
    }
}
