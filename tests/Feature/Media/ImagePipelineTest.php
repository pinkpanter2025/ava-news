<?php

namespace Tests\Feature\Media;

use App\Console\Commands\RegenerateImagesCommand;
use App\Filament\Pages\SiteSettings;
use App\Jobs\RegenerateMediaImagesJob;
use App\Models\Media;
use App\Services\Media\BodyImageEnhancer;
use App\Services\Media\EditorImageStorage;
use App\Services\Media\ImageProcessor;
use App\Services\Media\ImageWatermarker;
use App\Services\SettingService;
use App\Support\PublicSettings;
use GdImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** خط تولید تصویر: نسخه‌های srcset، اصل تصویر، واترمارک روی نسخه‌ها، تبدیل تصاویر قدیمی و ابعاد تصویر داخل متن */
class ImagePipelineTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // همه‌ی فایل‌های این تست روی دیسک جعلی می‌روند، نه storage واقعی پروژه
        $this->setUpAdminPanel();
        Storage::fake('public');
    }

    private function process(int $width, int $height): Media
    {
        $file = UploadedFile::fake()->image('x.png', $width, $height);

        return app(ImageProcessor::class)->process((string) $file->getRealPath());
    }

    private function pixel(string $path, int $x, int $y): array
    {
        $image = imagecreatefromstring((string) Storage::disk('public')->get($path));
        $this->assertInstanceOf(GdImage::class, $image);
        $rgba = imagecolorat($image, $x, $y);

        return [($rgba >> 16) & 0xFF, ($rgba >> 8) & 0xFF, $rgba & 0xFF];
    }

    /** لوگوی آزمایشی قرمز و کاملاً کدر روی دیسک public */
    private function putLogo(string $path = 'branding/test-logo.png'): void
    {
        $logo = imagecreatetruecolor(200, 100);
        imagefill($logo, 0, 0, imagecolorallocate($logo, 255, 0, 0));
        ob_start();
        imagepng($logo);
        Storage::disk('public')->put($path, (string) ob_get_clean());
    }

    private function enableWatermark(array $extra = []): void
    {
        $this->putLogo();
        $settings = app(SettingService::class);
        $settings->set(ImageWatermarker::ENABLED_KEY, true);
        $settings->set(ImageWatermarker::IMAGE_KEY, 'branding/test-logo.png');
        $settings->set(ImageWatermarker::OPACITY_KEY, $extra['opacity'] ?? 100);
        $settings->set(ImageWatermarker::POSITION_KEY, $extra['position'] ?? 'bottom_left');
        $settings->set(ImageWatermarker::SCALE_KEY, 18);
    }

    public function test_srcset_lists_every_version_by_width_and_hides_the_original(): void
    {
        $media = $this->process(2400, 1200);

        $widths = array_map(fn (string $item): string => explode(' ', trim($item))[1], explode(', ', $media->srcset()));

        $this->assertSame(['320w', '640w', '960w', '1280w'], $widths);
        $this->assertStringNotContainsString('original', $media->srcset());
    }

    public function test_small_image_is_not_upscaled_and_shares_one_file_across_sizes(): void
    {
        $media = $this->process(300, 150);

        $this->assertSame(300, $media->sizes['large']['width']);
        $this->assertSame($media->sizes['thumb']['path'], $media->sizes['large']['path']);
        $this->assertCount(1, explode(', ', $media->srcset()));
    }

    public function test_watermark_is_off_by_default(): void
    {
        $this->putLogo();
        $media = $this->process(1600, 800);

        // پس‌زمینه‌ی تصویر آزمایشی ساده است؛ گوشه‌ی پایین چپ نباید قرمز شده باشد
        [$r, $g] = $this->pixel($media->sizes['large']['path'], 60, 600);
        $this->assertFalse($r > 200 && $g < 60);
    }

    public function test_watermark_lands_on_versions_but_never_on_the_original(): void
    {
        $this->enableWatermark();
        $media = $this->process(1600, 800);

        // نسخه‌ی ۱۲۸۰×۶۴۰: لوگو ۲۳۰ پیکسل عرض با فاصله‌ی ۳۸ از چپ و پایین
        [$r, $g, $b] = $this->pixel($media->sizes['large']['path'], 120, 640 - 70);
        $this->assertGreaterThan(200, $r);
        $this->assertLessThan(80, $g);
        $this->assertLessThan(80, $b);

        // اصل تصویر (۱۶۰۰×۸۰۰) همان نقطه را بدون لوگو دارد
        [$or, $og] = $this->pixel($media->sizes['original']['path'], 150, 800 - 90);
        $this->assertFalse($or > 200 && $og < 60);
    }

    public function test_watermark_position_opacity_and_small_images(): void
    {
        $this->enableWatermark(['position' => 'top_right', 'opacity' => 40]);
        $media = $this->process(1600, 800);

        [$r, $g] = $this->pixel($media->sizes['large']['path'], 1280 - 120, 70);
        // نیمه‌شفاف: قرمز غالب است ولی کاملاً خالص نیست
        $this->assertGreaterThan($g, $r);
        $this->assertLessThan(250, $r);
        [$cr, $cg] = $this->pixel($media->sizes['large']['path'], 120, 640 - 70);
        $this->assertFalse($cr > 200 && $cg < 60);

        // تصویر کوچک‌تر از حداقل عرض واترمارک نمی‌گیرد
        $thumb = $this->pixel($media->sizes['thumb']['path'], 320 - 40, 20);
        $this->assertFalse($thumb[0] > 200 && $thumb[1] < 60);
    }

    public function test_svg_logo_is_skipped_without_error(): void
    {
        $settings = app(SettingService::class);
        $settings->set(ImageWatermarker::ENABLED_KEY, true);
        $settings->set('logo_light', 'branding/'.str_repeat('a', 40).'.svg');
        Storage::disk('public')->put('branding/'.str_repeat('a', 40).'.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

        $media = $this->process(1600, 800);

        $this->assertNull(app(ImageWatermarker::class)->logoPath());
        Storage::disk('public')->assertExists($media->sizes['large']['path']);
    }

    /** رسانه‌ی ساخته‌شده با روش قدیمی: ۳۲۰/۸۰۰/۱۶۰۰ و بدون اصل */
    private function legacyMedia(): Media
    {
        $base = 'media/2026/10/'.str_repeat('b', 40);
        $paths = ['thumb' => [320, 160, "{$base}-thumb.webp"], 'medium' => [800, 400, "{$base}-medium.webp"], 'large' => [1600, 800, "{$base}.webp"]];
        $sizes = [];
        foreach ($paths as $name => [$width, $height, $path]) {
            $image = imagecreatetruecolor($width, $height);
            imagefill($image, 0, 0, imagecolorallocate($image, 20, 160, 20));
            ob_start();
            imagewebp($image, null, 80);
            Storage::disk('public')->put($path, (string) ob_get_clean());
            $sizes[$name] = ['path' => $path, 'width' => $width, 'height' => $height];
        }

        return Media::create(['path' => $paths['large'][2], 'disk' => 'public', 'mime' => 'image/webp', 'size' => 1000, 'width' => 1600, 'height' => 800, 'sizes' => $sizes]);
    }

    public function test_regenerating_a_legacy_image_adds_new_versions_without_touching_old_files(): void
    {
        $media = $this->legacyMedia();
        $oldPaths = collect($media->sizes)->pluck('path')->all();
        $oldPath = $media->path;

        $this->assertTrue(app(ImageProcessor::class)->regenerate($media));
        $media->refresh();

        // مسیر اصلی ثابت می‌ماند (لوگو، آواتار و تبلیغ به آن اشاره می‌کنند)
        $this->assertSame($oldPath, $media->path);
        $this->assertEqualsCanonicalizing(['thumb', 'small', 'medium', 'large', 'original', 'legacy'], array_keys($media->sizes));
        $this->assertSame([320, 640, 960, 1280], array_map(fn (string $key): int => $media->sizes[$key]['width'], ['thumb', 'small', 'medium', 'large']));
        // اصل = بزرگ‌ترین فایل قدیمی؛ فایل‌های قدیمی همه سر جایشان‌اند
        $this->assertSame($oldPath, $media->sizes['original']['path']);
        $this->assertSame(1600, $media->sizes['original']['width']);
        foreach ($oldPaths as $path) {
            Storage::disk('public')->assertExists($path);
        }
        $this->assertSame('media/2026/10/'.str_repeat('b', 40).'-medium.webp', $media->sizes['legacy']['medium']['path']);

        // اجرای دوباره ایدمپوتنت است و اصل/نسخه‌های قدیمی را عوض نمی‌کند
        $this->assertTrue(app(ImageProcessor::class)->regenerate($media));
        $this->assertSame($oldPath, $media->refresh()->sizes['original']['path']);
        $this->assertSame('media/2026/10/'.str_repeat('b', 40).'-medium.webp', $media->sizes['legacy']['medium']['path']);
    }

    public function test_regeneration_applies_the_current_watermark_settings(): void
    {
        $media = $this->legacyMedia();
        $this->enableWatermark();

        app(ImageProcessor::class)->regenerate($media);
        $media->refresh();

        [$r, $g] = $this->pixel($media->sizes['large']['path'], 120, 640 - 70);
        $this->assertTrue($r > 200 && $g < 80);
        [$or, $og] = $this->pixel($media->sizes['original']['path'], 150, 800 - 90);
        $this->assertFalse($or > 200 && $og < 60);
    }

    public function test_regenerate_returns_false_when_the_source_file_is_missing(): void
    {
        $media = $this->legacyMedia();
        Storage::disk('public')->delete($media->path);

        $this->assertFalse(app(ImageProcessor::class)->regenerate($media));
    }

    public function test_artisan_command_queues_one_job_per_image_and_only_missing_skips_converted_ones(): void
    {
        Queue::fake();
        $legacy = $this->legacyMedia();
        $converted = $this->process(1600, 800);

        $this->artisan('ava:regenerate-images')->assertSuccessful();
        Queue::assertPushed(RegenerateMediaImagesJob::class, 2);

        Queue::fake();
        $this->artisan('ava:regenerate-images', ['--only-missing' => true])->assertSuccessful();
        Queue::assertPushed(RegenerateMediaImagesJob::class, 1);
        Queue::assertPushed(RegenerateMediaImagesJob::class, fn (RegenerateMediaImagesJob $job): bool => $job->mediaId === $legacy->id);
        $this->assertNotSame($legacy->id, $converted->id);
    }

    public function test_artisan_command_sync_mode_converts_immediately(): void
    {
        $legacy = $this->legacyMedia();

        $this->artisan('ava:regenerate-images', ['--sync' => true])->assertSuccessful();

        $this->assertArrayHasKey('small', $legacy->refresh()->sizes);
    }

    public function test_job_regenerates_the_given_media(): void
    {
        $legacy = $this->legacyMedia();

        (new RegenerateMediaImagesJob($legacy->id))->handle(app(ImageProcessor::class));

        $this->assertArrayHasKey('original', $legacy->refresh()->sizes);
    }

    public function test_body_images_get_dimensions_lazy_loading_and_srcset(): void
    {
        $media = $this->process(2400, 1200);
        $url = '/storage/'.$media->sizes['medium']['path'];

        $html = app(BodyImageEnhancer::class)->enhance('<p>متن</p><img src="'.$url.'" alt="x"><img src="/storage/media/unknown.webp" alt="y">');

        $this->assertStringContainsString('width="960"', $html);
        $this->assertStringContainsString('height="480"', $html);
        $this->assertStringContainsString('srcset="', $html);
        $this->assertStringContainsString('960w', $html);
        $this->assertSame(2, substr_count($html, 'loading="lazy"'));
        // تصویر ناشناخته فقط تنبل می‌شود و ابعاد حدسی نمی‌گیرد
        $this->assertSame(1, substr_count($html, 'width='));
    }

    public function test_legacy_body_image_path_still_resolves_after_regeneration(): void
    {
        $media = $this->legacyMedia();
        $oldMediumUrl = '/storage/'.$media->sizes['medium']['path'];
        app(ImageProcessor::class)->regenerate($media);

        $html = app(BodyImageEnhancer::class)->enhance('<img src="'.$oldMediumUrl.'" alt="x">');

        // ابعاد خودِ فایل قدیمی (۸۰۰×۴۰۰) درج می‌شود نه ابعاد نسخه‌ی جدید
        $this->assertStringContainsString('width="800"', $html);
        $this->assertStringContainsString('height="400"', $html);
        $this->assertTrue(app(EditorImageStorage::class)->isKnownPath($media->sizes['legacy']['medium']['path']));
    }

    public function test_watermark_settings_can_be_saved_from_the_site_settings_page(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(SiteSettings::class)
            ->fillForm([
                'site_name' => ['fa' => 'آوا نیوز', 'en' => 'Ava News'],
                ImageWatermarker::ENABLED_KEY => true,
                ImageWatermarker::POSITION_KEY => 'center',
                ImageWatermarker::OPACITY_KEY => 45,
                ImageWatermarker::SCALE_KEY => 25,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = app(SettingService::class);
        $this->assertTrue($settings->get(ImageWatermarker::ENABLED_KEY));
        $this->assertSame('center', $settings->get(ImageWatermarker::POSITION_KEY));
        $this->assertSame(45, $settings->get(ImageWatermarker::OPACITY_KEY));
        $this->assertSame(25, $settings->get(ImageWatermarker::SCALE_KEY));
    }

    public function test_logo_dimensions_are_shared_with_the_site_for_width_and_height(): void
    {
        $this->putLogo('branding/site-logo.png');
        app(SettingService::class)->set('logo_light', 'branding/site-logo.png');
        Storage::disk('public')->put('branding/'.str_repeat('c', 40).'.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 40"/>');
        app(SettingService::class)->set('logo_dark', 'branding/'.str_repeat('c', 40).'.svg');

        $settings = PublicSettings::from(app(SettingService::class));

        $this->assertSame(['width' => 200, 'height' => 100], $settings['logo_light_size']);
        $this->assertSame(['width' => 120, 'height' => 40], $settings['logo_dark_size']);
    }

    public function test_command_class_is_registered(): void
    {
        $this->assertTrue(class_exists(RegenerateImagesCommand::class));
    }
}
