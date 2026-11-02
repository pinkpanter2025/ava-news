<?php

namespace Tests\Feature\Admin\Content;

use App\Enums\NewsStatus;
use App\Filament\Resources\Media\MediaResource;
use App\Filament\Resources\Media\Pages\ManageMedia;
use App\Models\Media;
use App\Models\News;
use App\Services\Media\EditorImageStorage;
use App\Services\Media\ImageProcessor;
use App\Services\Media\MediaUsageSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** تصویر داخل متن خبر هم در «استفاده در خبرها» و قفل حذف رسانه حساب می‌شود (جدول media_news) */
class MediaUsageTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    /** رسانه واقعی با سه اندازه؛ تصویر داخل متن از اندازه medium استفاده می‌کند */
    private function realMedia(): Media
    {
        $file = UploadedFile::fake()->image('x.jpg', 900, 600);

        return app(ImageProcessor::class)->process((string) $file->getRealPath());
    }

    private function bodyWith(Media $media, string $extra = ''): string
    {
        return '<p>متن خبر</p><img src="/storage/'.$media->pathForSize(EditorImageStorage::BODY_SIZE).'" alt="تصویر">'.$extra;
    }

    /** @return array<int, string> شناسه رسانه => نوع استفاده برای یک خبر */
    private function usages(News $news): array
    {
        return DB::table('media_news')->where('news_id', $news->id)->pluck('usage', 'media_id')->all();
    }

    public function test_image_inside_the_body_is_recorded_on_save(): void
    {
        $editor = $this->makePanelUser('editor');
        $media = $this->realMedia();
        $news = $this->makeNews($editor, NewsStatus::Draft, ['body' => ['fa' => $this->bodyWith($media), 'en' => '<p>english</p>']]);

        $this->assertEquals([$media->id => MediaUsageSync::USAGE_BODY, $news->featured_media_id => MediaUsageSync::USAGE_FEATURED], $this->usages($news));
    }

    public function test_same_image_as_featured_and_in_body_is_recorded_as_both(): void
    {
        $editor = $this->makePanelUser('editor');
        $media = $this->realMedia();
        $news = $this->makeNews($editor, NewsStatus::Draft, ['featured_media_id' => $media->id, 'body' => ['fa' => $this->bodyWith($media)]]);

        $this->assertSame([$media->id => MediaUsageSync::USAGE_BOTH], $this->usages($news));
    }

    public function test_images_in_every_language_and_every_size_path_are_matched(): void
    {
        $editor = $this->makePanelUser('editor');
        $fa = $this->realMedia();
        $en = $this->realMedia();
        $thumb = $this->realMedia();
        $news = $this->makeNews($editor, NewsStatus::Draft, [
            'body' => [
                'fa' => $this->bodyWith($fa),
                'en' => $this->bodyWith($en),
            ],
        ]);
        // مسیر نسخه thumb هم به همان رسانه تطبیق می‌کند
        $news->update(['body' => [
            'fa' => $this->bodyWith($fa).'<img src="/storage/'.$thumb->pathForSize('thumb').'" alt="">',
            'en' => $this->bodyWith($en),
        ]]);

        $usages = $this->usages($news);
        $this->assertSame(MediaUsageSync::USAGE_BODY, $usages[$fa->id]);
        $this->assertSame(MediaUsageSync::USAGE_BODY, $usages[$en->id]);
        $this->assertSame(MediaUsageSync::USAGE_BODY, $usages[$thumb->id]);
    }

    public function test_unknown_or_external_images_are_not_recorded(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Draft, ['body' => ['fa' => '<p>x</p><img src="/storage/media/unknown/file.webp"><img src="https://evil.example.com/a.png">']]);

        // فقط تصویر اصلی ثبت می‌شود
        $this->assertSame([$news->featured_media_id => MediaUsageSync::USAGE_FEATURED], $this->usages($news));
    }

    public function test_usage_list_column_and_search_include_body_images(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $media = $this->realMedia();
        $unused = $this->realMedia();
        $this->makeNews($editor, NewsStatus::Draft, ['title' => ['fa' => 'خبر دارای تصویر داخل متن'], 'body' => ['fa' => $this->bodyWith($media)]]);

        $this->assertStringContainsString('خبر دارای تصویر داخل متن', MediaResource::usageList($media)->toHtml());
        $this->assertStringContainsString('داخل متن', MediaResource::usageList($media)->toHtml());
        $this->assertStringContainsString('هیچ خبری نیست', MediaResource::usageList($unused)->toHtml());

        Livewire::test(ManageMedia::class)
            ->assertTableColumnStateSet('usage', 'داخل متن ۱ خبر', $media)
            ->assertTableColumnStateSet('usage', 'بلااستفاده', $unused)
            ->searchTable('تصویر داخل متن')
            ->assertCanSeeTableRecords([$media])
            ->assertCanNotSeeTableRecords([$unused]);
    }

    public function test_image_used_in_body_cannot_be_deleted_until_removed_from_the_text(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $media = $this->realMedia();
        $free = $this->realMedia();
        $news = $this->makeNews($editor, NewsStatus::Draft, ['body' => ['fa' => $this->bodyWith($media)]]);

        $this->assertStringContainsString('داخل متن', (string) $media->deletionBlockReason());
        $this->assertFalse($media->delete());

        Livewire::test(ManageMedia::class)->callTableAction('delete', $media)->assertNotified();
        $this->assertNotNull(Media::query()->find($media->id));

        Livewire::test(ManageMedia::class)->callTableBulkAction('delete', [$media, $free]);
        $this->assertNotNull(Media::query()->find($media->id));
        $this->assertNull(Media::query()->find($free->id));

        // با حذف خبر (نرم) هم قفل می‌ماند تا با بازگردانی خبر تصویرش گم نشده باشد
        $news->delete();
        $this->assertNotNull($media->fresh()?->deletionBlockReason());

        // تصویر از متن برداشته شود، قفل باز می‌شود
        $news->restore();
        $news->update(['body' => ['fa' => '<p>بدون تصویر</p>']]);
        $this->assertArrayNotHasKey($media->id, $this->usages($news));
        $this->assertNull($media->fresh()?->deletionBlockReason());
        $this->assertTrue((bool) $media->fresh()?->delete());
    }

    public function test_force_deleting_the_news_removes_only_its_usage_rows(): void
    {
        $editor = $this->makePanelUser('editor');
        $media = $this->realMedia();
        $news = $this->makeNews($editor, NewsStatus::Draft, ['body' => ['fa' => $this->bodyWith($media)]]);
        $this->assertSame(2, DB::table('media_news')->count());

        $news->forceDelete();

        $this->assertSame(0, DB::table('media_news')->count());
        $this->assertNotNull(Media::query()->find($media->id));
    }

    public function test_backfill_command_rebuilds_usage_idempotently_without_touching_data(): void
    {
        $editor = $this->makePanelUser('editor');
        $media = $this->realMedia();
        $first = $this->makeNews($editor, NewsStatus::Draft, ['body' => ['fa' => $this->bodyWith($media)]]);
        $second = $this->makeNews($editor, NewsStatus::Draft);
        $second->delete();
        $newsCount = News::withTrashed()->count();
        $mediaCount = Media::query()->count();
        $expected = DB::table('media_news')->orderBy('media_id')->orderBy('news_id')->get(['media_id', 'news_id', 'usage'])->toArray();
        $this->assertCount(3, $expected);

        DB::table('media_news')->truncate();

        $this->artisan('ava:sync-media-usage')->expectsOutput('Media usage synced for 2 news.')->assertSuccessful();
        $rebuilt = DB::table('media_news')->orderBy('media_id')->orderBy('news_id')->get(['media_id', 'news_id', 'usage'])->toArray();
        $this->assertEquals($expected, $rebuilt);

        // اجرای دوباره چیزی را عوض نمی‌کند
        Artisan::call('ava:sync-media-usage');
        $this->assertEquals($expected, DB::table('media_news')->orderBy('media_id')->orderBy('news_id')->get(['media_id', 'news_id', 'usage'])->toArray());
        $this->assertSame($newsCount, News::withTrashed()->count());
        $this->assertSame($mediaCount, Media::query()->count());
        $this->assertEquals([$media->id => MediaUsageSync::USAGE_BODY, $first->featured_media_id => MediaUsageSync::USAGE_FEATURED], $this->usages($first));
    }

    public function test_editor_image_storage_path_matches_the_body_src(): void
    {
        $file = UploadedFile::fake()->image('inline.jpg', 900, 600);
        $path = app(EditorImageStorage::class)->store((string) $file->getRealPath(), null);

        $media = Media::query()->latest('id')->firstOrFail();
        $this->assertSame($media->pathForSize('medium'), $path);
        $news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Draft, ['body' => ['fa' => '<img src="/storage/'.$path.'">']]);

        $this->assertSame(MediaUsageSync::USAGE_BODY, $this->usages($news)[$media->id]);
    }
}
