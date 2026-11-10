<?php

namespace Tests\Feature\Admin\System;

use App\Filament\Pages\SiteSettings;
use App\Models\SocialLink;
use App\Services\AdminActionException;
use App\Services\Seo\SiteIdentity;
use App\Services\SettingService;
use App\Services\Social\SocialLinkService;
use App\Support\PublicSettings;
use App\Support\SocialIcons;
use Database\Seeders\SocialLinkSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** شبکه‌های اجتماعی پویا: افزودن/حذف/ترتیب، آدرس https، آیکون آماده یا SVG پاک‌سازی‌شده، خروجی عمومی و انتقال چهار شبکه قدیمی */
class SocialLinksTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><circle cx="5" cy="5" r="4"/></svg>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Storage::fake('public');
    }

    private function service(): SocialLinkService
    {
        return app(SocialLinkService::class);
    }

    /** @return array<string, mixed> */
    private function row(array $overrides = []): array
    {
        return $overrides + ['name' => 'تلگرام', 'url' => 'https://t.me/ava', 'icon' => 'telegram', 'is_active' => true];
    }

    // ---- انتقال قدیمی ----

    public function test_seeder_moves_the_four_old_settings_with_first_or_create_and_is_idempotent(): void
    {
        app(SettingService::class)->set('social_telegram', 'https://t.me/old_channel');

        $this->seed(SocialLinkSeeder::class);
        SocialLink::query()->where('icon', 'telegram')->update(['name' => 'ویرایش مدیر']);
        $this->seed(SocialLinkSeeder::class);

        $this->assertSame(['telegram', 'instagram', 'x', 'eitaa'], SocialLink::query()->orderBy('sort_order')->pluck('icon')->all());
        $telegram = SocialLink::query()->where('icon', 'telegram')->firstOrFail();
        $this->assertSame(['ویرایش مدیر', 'https://t.me/old_channel', true], [$telegram->name, $telegram->url, $telegram->is_active]);
        // آدرس‌نداشته هم روشن است و در فوتر آیکون کم‌رنگ می‌گیرد
        $x = SocialLink::query()->where('icon', 'x')->firstOrFail();
        $this->assertSame([null, true], [$x->url, $x->is_active]);
    }

    // ---- سرویس ----

    public function test_sync_creates_updates_reorders_and_deletes(): void
    {
        $this->service()->sync([$this->row(), $this->row(['name' => 'اینستاگرام', 'url' => 'https://instagram.com/ava', 'icon' => 'instagram'])]);
        [$first, $second] = SocialLink::query()->orderBy('sort_order')->get()->all();

        // جابه‌جایی ترتیب + ویرایش یکی + افزودن سومی؛ تلگرام حذف
        $result = $this->service()->sync([
            ['id' => $second->id] + $this->row(['name' => 'اینستا', 'url' => 'https://instagram.com/ava', 'icon' => 'instagram']),
            $this->row(['name' => 'یوتیوب', 'url' => 'https://youtube.com/@ava', 'icon' => 'youtube', 'is_active' => false]),
        ]);

        $this->assertSame(['created' => 1, 'updated' => 1, 'deleted' => 1], $result);
        $this->assertNull(SocialLink::query()->find($first->id));
        $this->assertSame(['اینستا', 'یوتیوب'], SocialLink::query()->orderBy('sort_order')->pluck('name')->all());
        $this->assertSame([1, 2], SocialLink::query()->orderBy('sort_order')->pluck('sort_order')->all());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'settings', 'event' => 'social_links_updated']);
    }

    public function test_unchanged_sync_writes_nothing_and_unknown_ids_become_new_rows(): void
    {
        $this->service()->sync([$this->row()]);
        $link = SocialLink::query()->firstOrFail();
        $updatedAt = $link->updated_at;
        $this->travel(5)->minutes();

        $result = $this->service()->sync([['id' => $link->id] + $this->row()]);
        $this->assertSame(['created' => 0, 'updated' => 0, 'deleted' => 0], $result);
        $this->assertEquals($updatedAt, $link->fresh()?->updated_at);

        // شناسه‌ی ساختگی نمی‌تواند ردیف دیگری را بازنویسی کند
        $this->service()->sync([['id' => 99999] + $this->row(['name' => 'جدید', 'url' => 'https://x.com/ava', 'icon' => 'x'])]);
        $this->assertSame(['جدید'], SocialLink::query()->pluck('name')->all());
    }

    /** @return array<string, array{0: string}> */
    public static function badUrls(): array
    {
        return [
            'http' => ['http://t.me/ava'], 'javascript' => ['javascript:alert(1)'], 'data' => ['data:text/html,x'],
            'no scheme' => ['t.me/ava'], 'credentials' => ['https://user:pass@t.me/ava'], 'ip' => ['https://127.0.0.1/x'],
            'no dot host' => ['https://localhost/x'], 'space host' => ['https://bad host.com/x'],
            'too long' => ['https://t.me/'.'a'],
        ];
    }

    #[DataProvider('badUrls')]
    public function test_service_rejects_unsafe_urls(string $url): void
    {
        if ($url === 'https://t.me/a') {
            $url = 'https://t.me/'.str_repeat('a', 300);
        }

        $this->expectException(AdminActionException::class);

        $this->service()->sync([$this->row(['url' => $url])]);
    }

    public function test_service_rejects_bad_names_icons_and_too_many_rows(): void
    {
        foreach ([['name' => ''], ['name' => str_repeat('ب', 61)], ['icon' => 'myspace'], ['icon' => 'custom', 'custom_icon' => ''], ['icon' => 'custom', 'custom_icon' => 'media/2026/x.webp']] as $bad) {
            try {
                $this->service()->sync([$this->row($bad)]);
                $this->fail('باید رد می‌شد: '.json_encode($bad));
            } catch (AdminActionException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(AdminActionException::class);
        $this->service()->sync(array_fill(0, SocialLinkService::MAX_LINKS + 1, $this->row()));
    }

    public function test_a_failed_sync_changes_nothing(): void
    {
        $this->service()->sync([$this->row()]);

        try {
            $this->service()->sync([$this->row(['name' => 'ok', 'url' => 'https://x.com/a', 'icon' => 'x']), $this->row(['url' => 'http://bad.com'])]);
        } catch (AdminActionException) {
        }

        $this->assertSame(['تلگرام'], SocialLink::query()->pluck('name')->all());
    }

    // ---- خروجی عمومی ----

    public function test_public_list_has_only_active_links_in_order_and_refreshes_after_a_change(): void
    {
        $this->service()->sync([
            $this->row(),
            $this->row(['name' => 'خاموش', 'url' => 'https://x.com/a', 'icon' => 'x', 'is_active' => false]),
            $this->row(['name' => 'آپارات', 'url' => 'https://aparat.com/ava', 'icon' => 'aparat']),
        ]);

        $list = PublicSettings::from(app(SettingService::class))['social_links'];
        $this->assertSame(['تلگرام', 'آپارات'], array_column($list, 'name'));
        $this->assertSame(['name', 'url', 'icon', 'icon_url'], array_keys($list[0]));
        $this->assertNull($list[0]['icon_url']);

        // کش با هر تغییر تازه می‌شود
        SocialLink::query()->where('name', 'تلگرام')->firstOrFail()->update(['is_active' => false]);
        $this->assertSame(['آپارات'], array_column($this->service()->publicList(), 'name'));
    }

    public function test_public_list_never_exposes_a_row_with_an_unsafe_url(): void
    {
        // ردیفی که با دست‌کاری مستقیم دیتابیس آدرس ناامن گرفته
        SocialLink::query()->create(['name' => 'بد', 'url' => 'javascript:alert(1)', 'icon' => 'x', 'sort_order' => 1, 'is_active' => true]);

        $this->assertSame([], $this->service()->publicList());
    }

    public function test_old_social_keys_are_no_longer_public(): void
    {
        app(SettingService::class)->set('social_telegram', 'https://t.me/old');

        $public = PublicSettings::from(app(SettingService::class));

        $this->assertArrayNotHasKey('social_telegram', $public);
        $this->assertArrayHasKey('social_links', $public);
    }

    // ---- فرم تنظیمات ----

    private function admin(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
    }

    public function test_link_without_address_is_kept_and_shown_as_an_inactive_icon(): void
    {
        $this->service()->sync([
            $this->row(['url' => '']),
            $this->row(['name' => 'ایکس', 'url' => '  ', 'icon' => 'x']),
            $this->row(['name' => 'آپارات', 'url' => 'https://aparat.com/ava', 'icon' => 'aparat']),
        ]);

        $this->assertNull(SocialLink::query()->where('name', 'تلگرام')->value('url'));
        $list = $this->service()->publicList();
        // هر سه همیشه به فوتر می‌رسند؛ بدون آدرس = url null (آیکون کم‌رنگ و غیرقابل کلیک)
        $this->assertSame([null, null, 'https://aparat.com/ava'], array_column($list, 'url'));
        // داده‌ی ساختاریافته (sameAs) فقط آدرس‌های واقعی را دارد
        $this->assertSame(['https://aparat.com/ava'], app(SiteIdentity::class)->socialUrls());

        // وارد کردن آدرس در پنل: خودکار فعال
        $rows = $this->service()->forForm();
        $this->service()->sync([['url' => 'https://t.me/ava'] + $rows[0], $rows[1], $rows[2]]);
        $this->assertSame(['https://t.me/ava', null, 'https://aparat.com/ava'], array_column($this->service()->publicList(), 'url'));
    }

    public function test_form_accepts_an_empty_address(): void
    {
        $this->admin();

        Livewire::test(SiteSettings::class)
            ->fillForm($this->baseForm(['a' => ['id' => null, 'name' => 'بله', 'url' => '', 'icon' => 'bale', 'is_active' => true, 'custom_icon' => []]]))
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull(SocialLink::query()->where('name', 'بله')->value('url'));
    }

    /** @return array<string, mixed> */
    private function baseForm(array $social): array
    {
        return ['site_name' => ['fa' => 'آوا', 'en' => 'Ava'], 'slider_count' => 5, 'breaking_hours' => 6, 'social_links' => $social];
    }

    public function test_form_loads_saves_adds_removes_and_reorders(): void
    {
        $this->service()->sync([$this->row(), $this->row(['name' => 'ایکس', 'url' => 'https://x.com/ava', 'icon' => 'x'])]);
        $this->admin();
        $rows = $this->service()->forForm();

        Livewire::test(SiteSettings::class)->assertCount('data.social_links', 2);

        // ترتیب معکوس، حذف نشده؛ و یکی تازه
        Livewire::test(SiteSettings::class)
            ->fillForm($this->baseForm([]))
            ->set('data.social_links', [
                'a' => array_merge($rows[1], ['custom_icon' => []]),
                'b' => array_merge($rows[0], ['custom_icon' => []]),
                'c' => ['id' => null, 'name' => 'ایتا', 'url' => 'https://eitaa.com/ava', 'icon' => 'eitaa', 'is_active' => true, 'custom_icon' => []],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['ایکس', 'تلگرام', 'ایتا'], SocialLink::query()->orderBy('sort_order')->pluck('name')->all());

        // حذف یکی از فرم
        $rows = $this->service()->forForm();
        Livewire::test(SiteSettings::class)
            ->fillForm($this->baseForm([]))
            ->set('data.social_links', ['a' => array_merge($rows[0], ['custom_icon' => []])])
            ->call('save');
        $this->assertSame(['ایکس'], SocialLink::query()->pluck('name')->all());
    }

    public function test_form_rejects_an_http_address_and_keeps_old_rows(): void
    {
        $this->service()->sync([$this->row()]);
        $this->admin();
        $row = $this->service()->forForm()[0];

        Livewire::test(SiteSettings::class)
            ->fillForm($this->baseForm(['a' => array_merge($row, ['url' => 'http://t.me/ava', 'custom_icon' => []])]))
            ->call('save')
            ->assertHasFormErrors(['social_links.a.url']);

        $this->assertSame('https://t.me/ava', SocialLink::query()->firstOrFail()->url);
    }

    public function test_custom_svg_icon_is_sanitized_and_stored(): void
    {
        $this->admin();

        Livewire::test(SiteSettings::class)
            ->fillForm($this->baseForm(['a' => [
                'id' => null, 'name' => 'شبکه من', 'url' => 'https://example.org/me', 'icon' => SocialIcons::CUSTOM, 'is_active' => true,
                'custom_icon' => [UploadedFile::fake()->createWithContent('i.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script><circle r="4"/></svg>')],
            ]]))
            ->call('save')
            ->assertHasNoFormErrors();

        $link = SocialLink::query()->firstOrFail();
        $this->assertMatchesRegularExpression('#^branding/[A-Za-z0-9]{40}\.svg$#', (string) $link->custom_icon);
        $stored = strtolower((string) Storage::disk('public')->get((string) $link->custom_icon));
        $this->assertStringContainsString('<circle', $stored);
        $this->assertStringNotContainsString('script', $stored);
        $this->assertStringNotContainsString('onload', $stored);
        $this->assertStringStartsWith('/storage/branding/', (string) $this->service()->publicList()[0]['icon_url']);
    }

    public function test_custom_icon_without_a_file_or_with_a_forged_path_is_refused(): void
    {
        $this->admin();
        Storage::disk('public')->put('private/secret.svg', self::SVG);

        foreach ([[], ['u' => 'private/secret.svg'], ['u' => 'media/2026/11/forged.webp']] as $forged) {
            Livewire::test(SiteSettings::class)
                ->fillForm($this->baseForm(['a' => ['id' => null, 'name' => 'x', 'url' => 'https://example.org/me', 'icon' => SocialIcons::CUSTOM, 'is_active' => true]]))
                ->set('data.social_links.a.custom_icon', $forged)
                ->call('save');

            $this->assertSame(0, SocialLink::query()->count());
        }
    }

    public function test_removing_a_link_keeps_its_svg_file(): void
    {
        $path = 'branding/'.str_repeat('k', 40).'.svg';
        Storage::disk('public')->put($path, self::SVG);
        $this->service()->sync([$this->row(['icon' => 'custom', 'custom_icon' => $path])]);

        $this->service()->sync([]);

        $this->assertSame(0, SocialLink::query()->count());
        Storage::disk('public')->assertExists($path);
    }

    public function test_only_super_admin_can_save(): void
    {
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');

        Livewire::test(SiteSettings::class)->assertForbidden();
        $this->assertSame(0, SocialLink::query()->count());
    }
}
