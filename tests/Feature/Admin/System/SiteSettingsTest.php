<?php

namespace Tests\Feature\Admin\System;

use App\Filament\Pages\SiteSettings;
use App\Services\Cache\SiteCache;
use App\Services\Media\BrandingStorage;
use App\Services\Media\InvalidImageException;
use App\Services\Media\SvgSanitizer;
use App\Services\SettingService;
use App\Support\PublicSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** تنظیمات سایت، آپلود امن لوگو و favicon، پاک‌سازی SVG و فهرست سفید تنظیمات عمومی */
class SiteSettingsTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const CLEAN_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="#f27420"/><path d="M0 0L10 10"/></svg>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Storage::fake('public');
    }

    /** @return array<string, mixed> */
    private function valid(array $overrides = []): array
    {
        return $overrides + [
            'site_name' => ['fa' => 'آوا نیوز', 'en' => 'Ava News'],
            'slider_count' => 5,
            'breaking_hours' => 6,
        ];
    }

    private function admin(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
    }

    // ---- دسترسی و ذخیره ----

    public function test_only_super_admin_opens_the_page(): void
    {
        foreach (['super_admin' => true, 'chief_editor' => false, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $response = $this->actingAs($this->makePanelUser($role), 'admin')->get(SiteSettings::getUrl());
            $allowed ? $response->assertOk() : $response->assertForbidden();
        }
    }

    public function test_page_loads_current_values(): void
    {
        app(SettingService::class)->set('site_name', ['fa' => 'نام فعلی', 'en' => 'Current']);
        app(SettingService::class)->set('social_telegram', 'https://t.me/ava');
        app(SettingService::class)->set('slider_count', 7);
        $this->admin();

        Livewire::test(SiteSettings::class)
            ->assertSet('data.site_name.fa', 'نام فعلی')
            ->assertSet('data.social_telegram', 'https://t.me/ava')
            ->assertSet('data.slider_count', 7);
    }

    public function test_save_stores_every_group_through_the_setting_service_and_refreshes_the_cache(): void
    {
        $settings = app(SettingService::class);
        $settings->set('site_name', ['fa' => 'قدیمی', 'en' => 'Old']);
        $settings->all(); // کش را پر می‌کند
        $this->admin();

        Livewire::test(SiteSettings::class)
            ->fillForm($this->valid([
                'site_name' => ['fa' => 'آوا تازه', 'en' => 'New Ava'],
                'site_tagline' => ['fa' => 'شعار', 'en' => 'Tagline'],
                'footer_text' => ['fa' => 'پایین', 'en' => 'Footer'],
                'short_intro' => ['fa' => 'معرفی', 'en' => 'Intro'],
                'contact_email' => 'info@example.com',
                'contact_phone' => '+98 21 1234',
                'contact_address' => ['fa' => 'تهران', 'en' => 'Tehran'],
                'social_telegram' => 'https://t.me/ava',
                'slider_count' => 8,
                'breaking_hours' => 12,
            ]))
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('تنظیمات ذخیره شد');

        // کش فوراً تازه است (بدون flush دستی)
        $this->assertEquals(['fa' => 'آوا تازه', 'en' => 'New Ava'], app(SettingService::class)->get('site_name'));
        $this->assertSame('info@example.com', setting('contact_email'));
        $this->assertEquals(['fa' => 'تهران', 'en' => 'Tehran'], setting('contact_address'));
        $this->assertSame([8, 12], [setting('slider_count'), setting('breaking_hours')]);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'settings', 'event' => 'updated']);
    }

    public function test_unchanged_save_reports_no_change_and_writes_nothing(): void
    {
        $this->admin();
        Livewire::test(SiteSettings::class)->fillForm($this->valid())->call('save');
        $before = DB::table('activity_log')->count();

        Livewire::test(SiteSettings::class)->fillForm($this->valid())->call('save')->assertNotified('تغییری نبود');

        // لاگ برای ذخیره‌ی بدون تغییر هم یک ردیف دارد، ولی کلیدی در آن نیست
        $this->assertLessThanOrEqual($before + 1, DB::table('activity_log')->count());
    }

    public function test_activity_log_has_key_names_only_not_values(): void
    {
        $this->admin();

        Livewire::test(SiteSettings::class)->fillForm($this->valid(['contact_email' => 'secret.person@example.com']))->call('save');

        $logs = (string) json_encode(DB::table('activity_log')->where('log_name', 'settings')->get()->all());
        $this->assertStringContainsString('contact_email', $logs);
        $this->assertStringNotContainsString('secret.person', $logs);
    }

    public function test_site_name_is_required_in_both_languages(): void
    {
        $this->admin();

        Livewire::test(SiteSettings::class)->fillForm($this->valid(['site_name' => ['fa' => '', 'en' => 'Ava']]))->call('save')->assertHasFormErrors(['site_name.fa']);
        Livewire::test(SiteSettings::class)->fillForm($this->valid(['site_name' => ['fa' => 'آوا', 'en' => '']]))->call('save')->assertHasFormErrors(['site_name.en']);
    }

    public function test_content_numbers_are_bounded(): void
    {
        $this->admin();

        foreach ([0, 21, -1, 'abc', 2.5] as $bad) {
            Livewire::test(SiteSettings::class)->fillForm($this->valid(['slider_count' => $bad]))->call('save')->assertHasFormErrors(['slider_count']);
        }
        foreach ([0, 73, 'x'] as $bad) {
            Livewire::test(SiteSettings::class)->fillForm($this->valid(['breaking_hours' => $bad]))->call('save')->assertHasFormErrors(['breaking_hours']);
        }

        Livewire::test(SiteSettings::class)->fillForm($this->valid(['slider_count' => 1, 'breaking_hours' => 72]))->call('save')->assertHasNoFormErrors();
        Livewire::test(SiteSettings::class)->fillForm($this->valid(['slider_count' => 20, 'breaking_hours' => 1]))->call('save')->assertHasNoFormErrors();
    }

    public function test_changing_slider_count_and_breaking_hours_refreshes_the_site_cache(): void
    {
        $cache = app(SiteCache::class);
        $sliderBefore = $cache->version(SiteCache::GROUP_SLIDER);
        $breakingBefore = $cache->version(SiteCache::GROUP_BREAKING);
        $this->admin();

        Livewire::test(SiteSettings::class)->fillForm($this->valid(['slider_count' => 9, 'breaking_hours' => 3]))->call('save');

        $this->assertNotSame($sliderBefore, $cache->version(SiteCache::GROUP_SLIDER));
        $this->assertNotSame($breakingBefore, $cache->version(SiteCache::GROUP_BREAKING));
    }

    public function test_contact_fields_are_validated(): void
    {
        $this->admin();

        Livewire::test(SiteSettings::class)->fillForm($this->valid(['contact_email' => 'not-an-email']))->call('save')->assertHasFormErrors(['contact_email']);
        Livewire::test(SiteSettings::class)->fillForm($this->valid(['contact_phone' => 'call me <script>']))->call('save')->assertHasFormErrors(['contact_phone']);
        Livewire::test(SiteSettings::class)->fillForm($this->valid(['contact_phone' => '۰۲۱-۱۲۳۴']))->call('save')->assertHasNoFormErrors();
    }

    // ---- شبکه‌های اجتماعی ----

    public function test_social_links_must_be_https_on_the_networks_own_domain(): void
    {
        $this->admin();

        foreach ([
            ['social_telegram', 'http://t.me/ava'],
            ['social_telegram', 'https://evil.com/t.me'],
            ['social_telegram', 'https://t.me@evil.com/x'],
            ['social_telegram', 'javascript:alert(1)'],
            ['social_telegram', 'https://nott.me/ava'],
            ['social_instagram', 'https://facebook.com/ava'],
            ['social_x', 'https://eitaa.com/ava'],
            ['social_eitaa', 'https://user:pass@eitaa.com/ava'],
        ] as [$field, $value]) {
            Livewire::test(SiteSettings::class)->fillForm($this->valid([$field => $value]))->call('save')->assertHasFormErrors([$field]);
        }

        Livewire::test(SiteSettings::class)
            ->fillForm($this->valid([
                'social_telegram' => 'https://t.me/ava_news',
                'social_instagram' => 'https://www.instagram.com/ava',
                'social_x' => 'https://x.com/ava',
                'social_eitaa' => 'https://eitaa.com/ava',
            ]))
            ->call('save')
            ->assertHasNoFormErrors();

        // خالی مجاز است (پاک کردن لینک)
        Livewire::test(SiteSettings::class)->fillForm($this->valid(['social_telegram' => '']))->call('save')->assertHasNoFormErrors();
        $this->assertSame('', setting('social_telegram'));
    }

    // ---- آپلود لوگو و favicon ----

    public function test_raster_logo_is_processed_to_webp_and_saved(): void
    {
        $this->admin();

        Livewire::test(SiteSettings::class)
            ->fillForm($this->valid(['logo_light' => UploadedFile::fake()->image('logo.png', 400, 200)]))
            ->call('save')
            ->assertHasNoFormErrors();

        $path = (string) setting('logo_light');
        $this->assertStringStartsWith('media/', $path);
        $this->assertStringEndsWith('.webp', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertNotSame('logo.png', basename($path));
    }

    public function test_clean_svg_is_stored_under_a_random_name(): void
    {
        $this->admin();

        Livewire::test(SiteSettings::class)
            ->fillForm($this->valid(['favicon' => UploadedFile::fake()->createWithContent('icon.svg', self::CLEAN_SVG)]))
            ->call('save')
            ->assertHasNoFormErrors();

        $path = (string) setting('favicon');
        $this->assertMatchesRegularExpression('#^branding/[A-Za-z0-9]{40}\.svg$#', $path);
        $stored = Storage::disk('public')->get($path);
        $this->assertStringContainsString('<rect', (string) $stored);
        $this->assertStringContainsString('<path', (string) $stored);
    }

    public function test_hostile_svg_is_cleaned_before_it_is_stored(): void
    {
        $this->admin();
        $hostile = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><a href="javascript:alert(3)"><rect width="5" height="5" onclick="x()"/></a><foreignObject><div>x</div></foreignObject></svg>';

        Livewire::test(SiteSettings::class)
            ->fillForm($this->valid(['logo_dark' => UploadedFile::fake()->createWithContent('logo.svg', $hostile)]))
            ->call('save');

        $path = (string) setting('logo_dark');
        if ($path === '') {
            // ردِ کامل هم رفتار امن است
            $this->assertSame('', $path);

            return;
        }

        $stored = strtolower((string) Storage::disk('public')->get($path));
        foreach (['<script', 'onload', 'onclick', 'javascript:', 'foreignobject', 'alert('] as $bad) {
            $this->assertStringNotContainsString($bad, $stored, $bad);
        }
    }

    public function test_fake_images_oversized_svg_and_other_files_are_rejected(): void
    {
        $this->admin();

        foreach ([
            fn () => UploadedFile::fake()->createWithContent('logo.png', 'this is not a png'),
            fn () => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg">'.str_repeat('<g/>', 60000).'</svg>'),
            fn () => UploadedFile::fake()->createWithContent('logo.svg', '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>'),
            fn () => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf'),
            fn () => UploadedFile::fake()->create('logo.gif', 10, 'image/gif'),
        ] as $make) {
            Livewire::test(SiteSettings::class)->fillForm($this->valid(['logo_light' => $make()]))->call('save');

            $this->assertSame('', (string) setting('logo_light'));
        }
    }

    public function test_php_code_inside_an_svg_never_reaches_storage(): void
    {
        $this->admin();
        $polyglot = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/><?php system($_GET["c"]); ?></svg>';

        Livewire::test(SiteSettings::class)
            ->fillForm($this->valid(['logo_light' => UploadedFile::fake()->createWithContent('logo.svg', $polyglot)]))
            ->call('save');

        $path = (string) setting('logo_light');
        $this->assertTrue($path === '' || ! str_contains(strtolower((string) Storage::disk('public')->get($path)), '<?php'));
    }

    public function test_a_forged_path_cannot_become_the_logo(): void
    {
        $this->admin();
        Storage::disk('public')->put('private-looking/secret.txt', 'x');

        foreach (['private-looking/secret.txt', '../../.env', 'branding/'.str_repeat('a', 40).'.svg', 'media/not-ours.webp'] as $forged) {
            Livewire::test(SiteSettings::class)->set('data.logo_light', ['u' => $forged])->call('save');

            $this->assertNotSame($forged, (string) setting('logo_light'), $forged);
        }
    }

    public function test_replacing_a_logo_never_deletes_the_old_file(): void
    {
        $this->admin();
        Livewire::test(SiteSettings::class)->fillForm($this->valid(['logo_light' => UploadedFile::fake()->image('a.png', 100, 100)]))->call('save');
        $first = (string) setting('logo_light');

        Livewire::test(SiteSettings::class)->set('data.logo_light', [])->fillForm($this->valid(['logo_light' => UploadedFile::fake()->image('b.png', 100, 100)]))->call('save');

        $this->assertNotSame($first, (string) setting('logo_light'));
        Storage::disk('public')->assertExists($first);
    }

    // ---- SvgSanitizer ----

    public function test_svg_sanitizer_keeps_shapes_and_removes_dangerous_parts(): void
    {
        $sanitizer = new SvgSanitizer;

        $clean = $sanitizer->sanitize(self::CLEAN_SVG);
        $this->assertStringContainsString('<rect', $clean);

        $external = $sanitizer->sanitize('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><image xlink:href="https://evil.example/x.png"/><use xlink:href="https://evil.example/s.svg#a"/><rect width="1" height="1"/></svg>');
        $this->assertStringNotContainsString('evil.example', $external);
        $this->assertStringContainsString('<rect', $external);
    }

    public function test_svg_sanitizer_rejects_garbage_and_oversized_input(): void
    {
        $sanitizer = new SvgSanitizer;

        foreach (['', 'plain text', '<html><body>hi</body></html>', "<svg>\xff\xfe</svg>", '<!DOCTYPE svg [<!ENTITY a "b">]><svg>&a;</svg>', str_repeat('a', SvgSanitizer::MAX_BYTES + 1)] as $input) {
            try {
                $sanitizer->sanitize($input);
                $this->fail('باید رد می‌شد: '.mb_substr($input, 0, 30));
            } catch (InvalidImageException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- تنظیمات عمومی ----

    public function test_public_settings_expose_logo_urls_not_disk_paths_and_still_hide_private_keys(): void
    {
        $settings = app(SettingService::class);
        $settings->set('logo_light', 'branding/'.str_repeat('b', 40).'.svg');
        $settings->set('logo_dark', '');
        $settings->set('contact_email', 'info@example.com');
        $settings->set('ai_daily_budget_usd', 5);

        $public = PublicSettings::from($settings);

        $this->assertSame(app(BrandingStorage::class)->url('branding/'.str_repeat('b', 40).'.svg'), $public['logo_light']);
        $this->assertStringStartsWith('/storage/branding/', $public['logo_light']);
        $this->assertSame('', $public['logo_dark']);
        $this->assertSame('', $public['favicon']);
        $this->assertSame('info@example.com', $public['contact_email']);
        $this->assertArrayNotHasKey('ai_daily_budget_usd', $public);
        $this->assertArrayNotHasKey('breaking_hours', $public);
    }
}
