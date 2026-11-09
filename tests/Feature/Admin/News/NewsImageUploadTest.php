<?php

namespace Tests\Feature\Admin\News;

use App\Filament\Resources\News\Pages\CreateNews;
use App\Models\Media;
use App\Models\News;
use App\Services\Media\ImageProcessor;
use App\Services\Media\InvalidImageException;
use Filament\Forms\Components\RichEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** آپلود تصویر اصلی: بررسی نوع واقعی و حجم، تبدیل به WebP چنداندازه، نام تصادفی و حذف metadata */
class NewsImageUploadTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_upload_creates_webp_in_four_sizes_plus_original_with_random_names(): void
    {
        $category = $this->makeCategory();
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, [
                'featured_image' => UploadedFile::fake()->image('عکس-اصلی-من.jpg', 2400, 1200),
                'featured_alt' => ['fa' => 'نمای شهر', 'en' => 'City view'],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $news = News::query()->firstOrFail();
        $media = Media::query()->findOrFail($news->featured_media_id);

        $this->assertSame('image/webp', $media->mime);
        $this->assertSame($editor->id, $media->uploaded_by);
        $this->assertEquals(['fa' => 'نمای شهر', 'en' => 'City view'], $media->getTranslations('alt'));
        $this->assertEqualsCanonicalizing(['thumb', 'small', 'medium', 'large', 'original'], array_keys($media->sizes ?? []));
        $this->assertSame(1280, $media->width);
        $this->assertSame(640, $media->height);
        // اصل تصویر با اندازه‌ی کامل (بدون کوچک‌کردن) نگه داشته می‌شود
        $this->assertSame(2400, $media->sizes['original']['width']);
        Storage::disk('public')->assertExists($media->sizes['original']['path']);

        $widths = ['thumb' => 320, 'small' => 640, 'medium' => 960, 'large' => 1280];
        foreach ($widths as $size => $width) {
            $path = $media->pathForSize($size);
            Storage::disk('public')->assertExists($path);
            $this->assertStringEndsWith('.webp', $path);
            $this->assertStringNotContainsString('عکس', $path);
            $this->assertStringNotContainsString('jpg', $path);
            $this->assertSame($width, $media->sizes[$size]['width']);
            $this->assertSame('RIFF', substr(Storage::disk('public')->get($path), 0, 4));
        }

        $this->assertMatchesRegularExpression('#^media/\d{4}/\d{2}/[A-Za-z0-9]{40}-1280\.webp$#', $media->path);
    }

    public function test_small_images_are_not_upscaled(): void
    {
        // مرجع فایل نگه داشته می‌شود وگرنه فایل موقت قبل از پردازش پاک می‌شود
        $file = UploadedFile::fake()->image('s.png', 200, 100);
        $media = app(ImageProcessor::class)->process((string) $file->getRealPath());

        $this->assertSame(200, $media->width);
        $this->assertSame(200, $media->sizes['thumb']['width']);
    }

    public function test_exif_metadata_is_removed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'exif');
        $this->assertNotFalse($path);

        // JPEG واقعی با یک بخش APP1/Exif که رشته‌ای قابل ردیابی دارد
        $image = imagecreatetruecolor(64, 64);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        $payload = "Exif\0\0SECRET-GPS-LOCATION";
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
        file_put_contents($path, substr($jpeg, 0, 2).$app1.substr($jpeg, 2));
        $this->assertStringContainsString('SECRET-GPS-LOCATION', (string) file_get_contents($path));

        $media = app(ImageProcessor::class)->process($path);
        @unlink($path);

        foreach ([...array_keys(ImageProcessor::SIZES), ImageProcessor::ORIGINAL] as $size) {
            $contents = Storage::disk('public')->get($media->pathForSize($size));
            $this->assertStringNotContainsString('SECRET-GPS-LOCATION', (string) $contents);
            $this->assertStringNotContainsString('Exif', (string) $contents);
        }
    }

    public function test_non_image_file_is_rejected_by_the_form(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['featured_image' => UploadedFile::fake()->create('سند.pdf', 100, 'application/pdf')]))
            ->call('create')
            ->assertHasFormErrors(['featured_image']);

        $this->assertSame(0, Media::query()->count());
        $this->assertSame(0, News::query()->count());
    }

    public function test_file_over_five_megabytes_is_rejected_by_the_form(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['featured_image' => UploadedFile::fake()->image('big.png', 100, 100)->size(6000)]))
            ->call('create')
            ->assertHasFormErrors(['featured_image']);

        $this->assertSame(0, Media::query()->count());
    }

    public function test_fake_extension_with_non_image_content_is_rejected(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        // پسوند jpg و نوع ادعاشده image/jpeg، ولی محتوا کد PHP است
        $fake = UploadedFile::fake()->createWithContent('shell.jpg', '<?php echo "pwned";');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['featured_image' => $fake]))
            ->call('create')
            ->assertHasFormErrors(['featured_image']);

        $this->assertSame(0, Media::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles('media'));
    }

    public function test_gif_is_not_allowed(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['featured_image' => UploadedFile::fake()->image('a.gif', 50, 50)]))
            ->call('create')
            ->assertHasFormErrors(['featured_image']);
    }

    public function test_processor_rejects_oversized_wrong_type_and_corrupt_files(): void
    {
        $processor = app(ImageProcessor::class);

        $big = tempnam(sys_get_temp_dir(), 'big');
        $this->assertNotFalse($big);
        file_put_contents($big, str_repeat('a', ImageProcessor::MAX_BYTES + 1));

        $text = tempnam(sys_get_temp_dir(), 'txt');
        $this->assertNotFalse($text);
        file_put_contents($text, 'just text');

        // امضای PNG ولی بدنه خراب
        $corrupt = tempnam(sys_get_temp_dir(), 'bad');
        $this->assertNotFalse($corrupt);
        file_put_contents($corrupt, "\x89PNG\r\n\x1a\n".str_repeat("\0", 50));

        foreach ([$big => 'حجم تصویر', $text => 'فقط تصویر JPG', $corrupt => 'تصویر'] as $file => $messagePart) {
            try {
                $processor->process($file);
                $this->fail('فایل نامعتبر باید رد شود');
            } catch (InvalidImageException $exception) {
                $this->assertStringContainsString($messagePart, $exception->getMessage());
            }
            @unlink($file);
        }

        $this->assertSame(0, Media::query()->count());
    }

    public function test_tampered_featured_image_path_is_rejected(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['featured_image' => ['abc' => 'media/dolaye/nonexistent.webp']]))
            ->call('create');

        $this->assertSame(0, News::query()->count());
    }

    public function test_body_image_is_processed_to_webp_without_exif_and_with_random_name(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        // JPEG واقعی با EXIF و عرض بزرگ‌تر از اندازه medium
        $jpeg = tempnam(sys_get_temp_dir(), 'body');
        $this->assertNotFalse($jpeg);
        $image = imagecreatetruecolor(1200, 600);
        ob_start();
        imagejpeg($image);
        $bytes = (string) ob_get_clean();
        $payload = "Exif\0\0SECRET-GPS-LOCATION";
        file_put_contents($jpeg, substr($bytes, 0, 2)."\xFF\xE1".pack('n', strlen($payload) + 2).$payload.substr($bytes, 2));
        $upload = UploadedFile::fake()->createWithContent('عکس-من.jpg', (string) file_get_contents($jpeg));

        $url = null;
        Livewire::test(CreateNews::class)
            ->set('componentFileAttachments.data.body.fa', $upload)
            ->assertFormFieldExists('body.fa', function (RichEditor $field) use (&$url): bool {
                $url = $field->saveUploadedFileAttachmentAndGetUrl();

                return true;
            });
        @unlink($jpeg);

        // آدرس برگشتی به ویرایشگر همان فایل پردازش‌شده است
        $this->assertIsString($url);
        $media = Media::query()->firstOrFail();
        $this->assertSame($editor->id, $media->uploaded_by);
        $this->assertSame('image/webp', $media->mime);
        $this->assertSame(Storage::disk('public')->url($media->pathForSize('medium')), $url);

        $path = $media->pathForSize('medium');
        $this->assertMatchesRegularExpression('#^media/\d{4}/\d{2}/[A-Za-z0-9]{40}-960\.webp$#', $path);
        $this->assertStringNotContainsString('عکس', $path);

        $contents = (string) Storage::disk('public')->get($path);
        $this->assertSame('RIFF', substr($contents, 0, 4));
        $this->assertSame('WEBP', substr($contents, 8, 4));
        $this->assertStringNotContainsString('SECRET-GPS-LOCATION', $contents);
        $this->assertStringNotContainsString('Exif', $contents);
        $this->assertSame(960, $media->sizes['medium']['width']);
        // فایل اصلی آپلودی هرگز در news/body (روش قدیمی) ذخیره نمی‌شود
        $this->assertSame([], Storage::disk('public')->allFiles('news'));
    }

    public function test_body_image_that_processor_rejects_is_a_validation_error(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        // نوع واقعی فایل PHP است، هرچند نامش jpg است
        $fake = UploadedFile::fake()->createWithContent('shell.jpg', '<?php echo "pwned";');
        $failed = false;

        Livewire::test(CreateNews::class)
            ->set('componentFileAttachments.data.body.fa', $fake)
            ->assertFormFieldExists('body.fa', function (RichEditor $field) use (&$failed): bool {
                try {
                    $field->saveUploadedFileAttachmentAndGetUrl();
                } catch (ValidationException) {
                    // ImageProcessor محتوای غیرتصویری را رد می‌کند، هرچند نام فایل jpg باشد
                    $failed = true;
                }

                return true;
            });

        $this->assertTrue($failed);
        $this->assertSame(0, Media::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_body_images_use_public_disk_and_same_rules(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)->assertFormFieldExists('body.fa', function (RichEditor $field): bool {
            return $field->getFileAttachmentsDiskName() === 'public'
                && $field->getFileAttachmentsAcceptedFileTypes() === ['image/jpeg', 'image/png', 'image/webp']
                && $field->getFileAttachmentsMaxSize() === 5120;
        });
    }
}
