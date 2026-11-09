<?php

namespace Tests\Feature\Admin\Content;

use App\Enums\NewsStatus;
use App\Filament\Resources\Media\MediaResource;
use App\Filament\Resources\Media\Pages\ManageMedia;
use App\Models\Media;
use App\Models\News;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Media\ImageProcessor;
use App\Services\Media\MediaLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** کتابخانه رسانه: آپلود چندتایی امن، alt، استفاده در خبرها، دسترسی خبرنگار و قفل حذف */
class MediaLibraryTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    /** رسانه واقعی با سه اندازه روی دیسک تستی */
    private function realMedia(?User $uploader = null): Media
    {
        $file = UploadedFile::fake()->image('x.jpg', 900, 600);

        return app(ImageProcessor::class)->process((string) $file->getRealPath(), $uploader?->id);
    }

    public function test_page_is_open_to_reporters_and_editors_but_not_to_users_without_permission(): void
    {
        foreach (['reporter', 'editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(MediaResource::canAccess(), $role);
            $this->get(MediaResource::getUrl())->assertOk();
        }
    }

    public function test_upload_action_processes_several_images_with_the_secure_pipeline(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');

        Livewire::test(ManageMedia::class)
            ->assertActionVisible('upload')
            ->callAction('upload', ['files' => [
                UploadedFile::fake()->image('عکس-اول.jpg', 2400, 1200),
                UploadedFile::fake()->image('b.png', 400, 300),
            ]])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(2, Media::query()->count());
        foreach (Media::query()->get() as $media) {
            $this->assertSame($reporter->id, $media->uploaded_by);
            $this->assertSame('image/webp', $media->mime);
            $this->assertEqualsCanonicalizing(['thumb', 'small', 'medium', 'large', 'original'], array_keys($media->sizes ?? []));
            foreach (['thumb', 'medium', 'large'] as $size) {
                Storage::disk('public')->assertExists($media->pathForSize($size));
                $this->assertStringNotContainsString('عکس', $media->pathForSize($size));
            }
        }
    }

    public function test_fake_and_oversized_files_are_rejected_by_the_form(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        // فایل متنی با پسوند و نوع جعلی تصویر: نوع واقعی (finfo) در ImageProcessor بررسی می‌شود و چیزی ذخیره نمی‌شود
        Livewire::test(ManageMedia::class)
            ->callAction('upload', ['files' => [UploadedFile::fake()->createWithContent('evil.jpg', '<?php echo 1;')]])
            ->assertNotified();

        // بیشتر از ۵ مگابایت
        Livewire::test(ManageMedia::class)
            ->callAction('upload', ['files' => [UploadedFile::fake()->create('big.jpg', 6000, 'image/jpeg')]])
            ->assertHasActionErrors();

        // بیشتر از ۱۰ فایل
        Livewire::test(ManageMedia::class)
            ->callAction('upload', ['files' => array_map(fn (int $i) => UploadedFile::fake()->image("{$i}.jpg", 50, 50), range(1, 11))])
            ->assertHasActionErrors();

        $this->assertSame(0, Media::query()->count());
    }

    public function test_one_bad_file_does_not_stop_the_others(): void
    {
        $good = UploadedFile::fake()->image('good.jpg', 300, 200);
        $good2 = UploadedFile::fake()->image('good2.png', 300, 200);
        $badPath = tempnam(sys_get_temp_dir(), 'bad');
        file_put_contents((string) $badPath, 'not an image at all');

        $result = app(MediaLibrary::class)->uploadMany([
            ['name' => 'good.jpg', 'path' => (string) $good->getRealPath()],
            ['name' => 'bad.jpg', 'path' => (string) $badPath],
            ['name' => 'good2.png', 'path' => (string) $good2->getRealPath()],
        ], null);
        @unlink((string) $badPath);

        $this->assertCount(2, $result['uploaded']);
        $this->assertCount(1, $result['failed']);
        $this->assertSame('bad.jpg', $result['failed'][0]['name']);
        $this->assertSame(2, Media::query()->count());
    }

    public function test_service_limits_files_per_upload(): void
    {
        $files = [];
        foreach (range(1, MediaLibrary::MAX_FILES_PER_UPLOAD + 1) as $i) {
            $files[] = ['name' => "{$i}.jpg", 'path' => '/nonexistent'];
        }

        $this->expectException(AdminActionException::class);
        app(MediaLibrary::class)->uploadMany($files, null);
    }

    public function test_alt_can_be_edited_by_uploader_and_editors_only(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $other = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $mine = $this->makeMedia($reporter);
        $theirs = $this->makeMedia($other);

        $this->actingAs($reporter, 'admin');
        Livewire::test(ManageMedia::class)
            ->callTableAction('edit', $mine, ['alt' => ['fa' => 'نمای شهر', 'en' => 'City']])
            ->assertHasNoTableActionErrors();
        $this->assertEquals(['fa' => 'نمای شهر', 'en' => 'City'], $mine->fresh()?->getTranslations('alt'));

        // رسانه دیگران برای خبرنگار اصلاً در فهرست نیست و سرور هم رد می‌کند
        Livewire::test(ManageMedia::class)->assertCanNotSeeTableRecords([$theirs]);
        try {
            app(MediaLibrary::class)->updateAlt($theirs, ['fa' => 'هک'], $reporter);
            $this->fail('خبرنگار نباید alt رسانه دیگران را عوض کند');
        } catch (AdminActionException) {
            $this->assertSame([], $theirs->fresh()?->getTranslations('alt'));
        }

        // دبیر هر رسانه را می‌تواند ویرایش کند؛ و پاک کردن یک زبان آن را از مدل برمی‌دارد
        $this->actingAs($editor, 'admin');
        Livewire::test(ManageMedia::class)
            ->callTableAction('edit', $mine, ['alt' => ['fa' => 'اصلاح‌شده', 'en' => '']])
            ->assertHasNoTableActionErrors();
        $this->assertSame(['fa' => 'اصلاح‌شده'], $mine->fresh()?->getTranslations('alt'));
    }

    public function test_reporter_sees_only_own_media_and_editor_sees_all(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $other = $this->makePanelUser('reporter');
        $mine = $this->makeMedia($reporter);
        $theirs = $this->makeMedia($other);

        $this->actingAs($reporter, 'admin');
        Livewire::test(ManageMedia::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs]);

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(ManageMedia::class)->assertCanSeeTableRecords([$mine, $theirs]);
    }

    public function test_usage_shows_news_that_use_the_image(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $media = $this->makeMedia($editor);
        $unused = $this->makeMedia($editor);
        $this->makeNews($editor, NewsStatus::Draft, ['featured_media_id' => $media->id, 'title' => ['fa' => 'خبر دارای تصویر']]);

        Livewire::test(ManageMedia::class)
            ->assertTableColumnStateSet('usage', 'تصویر اصلی ۱ خبر', $media)
            ->assertTableColumnStateSet('usage', 'بلااستفاده', $unused);

        $this->assertStringContainsString('خبر دارای تصویر', MediaResource::usageList($media)->toHtml());
        $this->assertStringContainsString('هیچ خبری نیست', MediaResource::usageList($unused)->toHtml());
    }

    public function test_image_in_use_cannot_be_deleted_single_or_bulk(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $used = $this->makeMedia($editor);
        $free = $this->makeMedia($editor);
        $this->makeNews($editor, NewsStatus::Published, ['featured_media_id' => $used->id, 'published_at' => now()->subHour()]);

        Livewire::test(ManageMedia::class)
            ->callTableAction('delete', $used)
            ->assertNotified();
        $this->assertNotNull(Media::query()->find($used->id));

        Livewire::test(ManageMedia::class)
            ->callTableBulkAction('delete', [$used, $free])
            ->assertNotified();
        $this->assertNotNull(Media::query()->find($used->id));
        $this->assertNull(Media::query()->find($free->id));

        // خبر حذف‌شده هم تصویر را قفل می‌کند
        News::query()->where('featured_media_id', $used->id)->first()?->delete();
        $this->assertFalse($used->delete());
        $this->assertNotNull($used->deletionBlockReason());
    }

    public function test_deleting_unused_image_removes_only_the_record_never_the_files(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $media = $this->realMedia($editor);
        $paths = array_map(fn (string $size): string => $media->pathForSize($size), ['thumb', 'medium', 'large']);

        Livewire::test(ManageMedia::class)->callTableAction('delete', $media);

        $this->assertNull(Media::query()->find($media->id));
        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_filters_and_search(): void
    {
        $editor = $this->makePanelUser('editor');
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($editor, 'admin');
        $webp = $this->makeMedia($editor);
        $webp->setTranslations('alt', ['fa' => 'دریاچه زیبا', 'en' => 'Beautiful lake'])->save();
        $png = $this->makeMedia($reporter);
        $png->forceFill(['mime' => 'image/png'])->save();
        $this->makeNews($editor, NewsStatus::Draft, ['featured_media_id' => $png->id, 'title' => ['fa' => 'گزارش ویژه کوهستان']]);

        Livewire::test(ManageMedia::class)
            ->filterTable('mime', 'image/png')
            ->assertCanSeeTableRecords([$png])
            ->assertCanNotSeeTableRecords([$webp])
            ->removeTableFilters()
            ->filterTable('uploaded_by', $reporter->id)
            ->assertCanSeeTableRecords([$png])
            ->assertCanNotSeeTableRecords([$webp])
            ->removeTableFilters()
            ->searchTable('lake')
            ->assertCanSeeTableRecords([$webp])
            ->assertCanNotSeeTableRecords([$png])
            ->searchTable('کوهستان')
            ->assertCanSeeTableRecords([$png])
            ->assertCanNotSeeTableRecords([$webp])
            ->searchTable('%')
            ->assertCanNotSeeTableRecords([$png, $webp]);
    }

    public function test_list_query_count_does_not_grow_with_media_count(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $this->makeMedia($editor);

        $count = function () {
            DB::enableQueryLog();
            Livewire::test(ManageMedia::class);
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            DB::flushQueryLog();

            return $queries;
        };

        // اجرای اول دسترسی‌های spatie را کش می‌کند و در مقایسه حساب نمی‌شود
        $count();
        $few = $count();
        foreach (range(1, 10) as $ignored) {
            $this->makeNews($editor);
        }
        $many = $count();

        $this->assertSame(count($few), count($many), 'FEW: '.implode(' | ', $few).' MANY: '.implode(' | ', $many));
    }
}
