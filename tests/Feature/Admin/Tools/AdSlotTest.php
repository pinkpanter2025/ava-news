<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\AdSlotType;
use App\Filament\Resources\AdSlots\AdSlotResource;
use App\Filament\Resources\AdSlots\Pages\EditAdSlot;
use App\Filament\Resources\AdSlots\Pages\ListAdSlots;
use App\Models\AdSlot;
use App\Models\User;
use App\Observers\AdSlotObserver;
use App\Services\AdminActionException;
use App\Services\Ads\AdSlotService;
use App\Services\Cache\SiteCache;
use App\Services\Media\ImageProcessor;
use Database\Seeders\AdSlotSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** تبلیغات: جایگاه‌های ثابت، تبلیغ کدی فقط مدیر کل، لاگ تغییر کد، بازه تاریخ، لینک امن و نسبت تصویر */
class AdSlotTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(AdSlotSeeder::class);
    }

    private function slot(string $key = 'home_top'): AdSlot
    {
        return AdSlot::query()->where('key', $key)->firstOrFail();
    }

    private function service(): AdSlotService
    {
        return app(AdSlotService::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function data(array $overrides = []): array
    {
        return $overrides + ['type' => 'image', 'url' => 'https://ads.example.com/x', 'is_active' => false];
    }

    private function imagePath(int $width, int $height): string
    {
        $file = UploadedFile::fake()->image('ad.png', $width, $height);

        return app(ImageProcessor::class)->process((string) $file->getRealPath())->path;
    }

    public function test_seeder_creates_six_inactive_slots_idempotently_without_overwriting_edits(): void
    {
        $this->assertSame(6, AdSlot::query()->count());
        $expected = ['home_top' => '970x90', 'home_sidebar' => '300x250', 'home_sidebar_2' => '300x250', 'article_sidebar' => '300x250', 'category_sidebar' => '300x250', 'mobile_home' => '320x100'];
        $this->assertEqualsCanonicalizing($expected, AdSlot::query()->pluck('size', 'key')->all());
        $this->assertEqualsCanonicalizing(array_keys($expected), AdSlot::query()->pluck('key')->all());
        $this->assertSame(0, AdSlot::query()->where('is_active', true)->count());
        $this->assertSame(6, AdSlot::query()->where('type', AdSlotType::Image)->count());

        $this->slot('home_top')->update(['is_active' => true, 'url' => 'https://ads.example.com/keep']);
        $this->seed(AdSlotSeeder::class);

        $this->assertSame(6, AdSlot::query()->count());
        $this->assertTrue($this->slot('home_top')->is_active);
        $this->assertSame('https://ads.example.com/keep', $this->slot('home_top')->url);
    }

    public function test_scope_live_checks_active_flag_and_date_window(): void
    {
        $now = now();
        $this->slot('home_top')->update(['is_active' => true]); // بدون بازه
        $this->slot('home_sidebar')->update(['is_active' => true, 'starts_at' => $now->subDay(), 'ends_at' => $now->addDay()]); // داخل بازه
        $this->slot('article_sidebar')->update(['is_active' => true, 'starts_at' => $now->addHour()]); // هنوز شروع نشده
        $this->slot('category_sidebar')->update(['is_active' => true, 'ends_at' => $now->subMinute()]); // منقضی
        $this->slot('mobile_home')->update(['is_active' => false, 'starts_at' => $now->subDay()]); // غیرفعال

        $this->assertEqualsCanonicalizing(['home_top', 'home_sidebar'], AdSlot::live()->pluck('key')->all());
    }

    public function test_access_by_role(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(AdSlotResource::canAccess());
        $this->get(AdSlotResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(AdSlotResource::canAccess(), $role);
            $this->get(AdSlotResource::getUrl())->assertOk();
        }
    }

    public function test_slots_cannot_be_created_or_deleted_even_by_super_admin(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $this->assertFalse(AdSlotResource::canCreate());
        $this->assertFalse(AdSlotResource::canDelete($this->slot()));
        $this->assertFalse(AdSlotResource::canDeleteAny());

        Livewire::test(ListAdSlots::class)
            ->assertTableActionDoesNotExist('delete')
            ->assertTableActionDoesNotExist('create')
            ->assertCanSeeTableRecords(AdSlot::all());
    }

    public function test_editor_edits_an_image_slot_and_key_and_size_stay_fixed(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $slot = $this->slot();

        Livewire::test(EditAdSlot::class, ['record' => $slot->getKey()])
            ->assertFormFieldHidden('code')
            ->fillForm(['url' => 'https://ads.example.com/promo', 'is_active' => false, 'key' => 'hacked', 'size' => '1x1', 'title' => 'x'])
            ->call('save')
            ->assertHasNoFormErrors();

        $slot->refresh();
        $this->assertSame('https://ads.example.com/promo', $slot->url);
        $this->assertSame('home_top', $slot->key);
        $this->assertSame('970x90', $slot->size);
        $this->assertSame('بالای صفحه اصلی', $slot->title);
    }

    public function test_editor_cannot_choose_code_type_in_the_form_or_by_tampering(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $slot = $this->slot();

        // گزینه‌ی «کد» اصلاً برای دبیر در فهرست نیست؛ مقدار دستکاری‌شده رد می‌شود
        Livewire::test(EditAdSlot::class, ['record' => $slot->getKey()])
            ->fillForm(['type' => 'code'])
            ->call('save')
            ->assertHasFormErrors(['type']);

        // حتی اگر به فرم برسد، سرور رد می‌کند
        foreach ([$this->data(['type' => 'code', 'code' => '<script>x()</script>']), $this->data(['code' => '<script>x()</script>']), $this->data(['type' => 'code'])] as $payload) {
            try {
                $this->service()->update($slot, $payload, $editor);
                $this->fail('دبیر نباید بتواند کد تبلیغ تنظیم کند');
            } catch (AdminActionException) {
                $this->assertNull($slot->fresh()?->code);
                $this->assertSame(AdSlotType::Image, $slot->fresh()?->type);
            }
        }

        // فیلد کد در فرم دبیر هرگز وجود ندارد و مقدار Livewire دستکاری‌شده نادیده گرفته می‌شود
        Livewire::test(EditAdSlot::class, ['record' => $slot->getKey()])
            ->set('data.code', '<script>x()</script>')
            ->call('save');
        $this->assertNull($slot->fresh()?->code);
    }

    public function test_editor_cannot_edit_a_code_slot(): void
    {
        $editor = $this->makePanelUser('editor');
        $superAdmin = $this->makePanelUser('super_admin');
        $slot = $this->slot('home_sidebar');
        $this->service()->update($slot, $this->data(['type' => 'code', 'code' => '<div id="ad">x</div>']), $superAdmin);

        $this->actingAs($editor, 'admin');
        $this->assertFalse($editor->can('update', $slot->fresh()));
        $this->assertFalse(AdSlotResource::canEdit($slot->fresh() ?? $slot));
        Livewire::test(EditAdSlot::class, ['record' => $slot->getKey()])->assertForbidden();
        Livewire::test(ListAdSlots::class)->assertTableActionHidden('edit', $slot->fresh());

        // سرور هم: ویرایش جایگاه کدی (حتی برای عوض کردن به تصویر و پاک کردن کد) فقط مدیر کل
        try {
            $this->service()->update($slot->fresh() ?? $slot, $this->data(['type' => 'image']), $editor);
            $this->fail('دبیر نباید جایگاه کدی را عوض کند');
        } catch (AdminActionException) {
            $this->assertSame('<div id="ad">x</div>', $slot->fresh()?->code);
            $this->assertSame(AdSlotType::Code, $slot->fresh()?->type);
        }
    }

    public function test_super_admin_sets_code_and_it_is_logged_with_hashes_not_text(): void
    {
        $superAdmin = $this->makePanelUser('super_admin');
        $this->actingAs($superAdmin, 'admin');
        $slot = $this->slot('home_sidebar');
        $code = '<script src="https://ads.example.com/a.js"></script>';

        Livewire::test(EditAdSlot::class, ['record' => $slot->getKey()])
            ->fillForm(['type' => 'code'])
            ->assertFormFieldVisible('code')
            ->fillForm(['code' => $code, 'is_active' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $slot->refresh();
        $this->assertSame(AdSlotType::Code, $slot->type);
        $this->assertSame($code, $slot->code);

        $log = Activity::query()->where('log_name', AdSlotObserver::LOG_NAME)->where('event', 'code_changed')->sole();
        $this->assertSame($superAdmin->id, $log->causer_id);
        $this->assertSame('home_sidebar', $log->getProperty('slot_key'));
        $this->assertSame($superAdmin->id, $log->getProperty('user_id'));
        $this->assertNull($log->getProperty('old_sha256'));
        $this->assertSame(hash('sha256', $code), $log->getProperty('new_sha256'));
        $this->assertSame(0, $log->getProperty('old_length'));
        $this->assertSame(mb_strlen($code), $log->getProperty('new_length'));
        $this->assertStringNotContainsString('ads.example.com', (string) json_encode($log->properties));

        // تغییر دوباره‌ی کد: هش قدیم و جدید
        $newCode = '<div>new</div>';
        $this->service()->update($slot, $this->data(['type' => 'code', 'code' => $newCode, 'is_active' => true]), $superAdmin);
        $second = Activity::query()->where('event', 'code_changed')->latest('id')->firstOrFail();
        $this->assertSame(hash('sha256', $code), $second->getProperty('old_sha256'));
        $this->assertSame(hash('sha256', $newCode), $second->getProperty('new_sha256'));

        // ذخیره‌ی بدون تغییر کد لاگ تازه نمی‌سازد
        $this->service()->update($slot->fresh() ?? $slot, $this->data(['type' => 'code', 'code' => $newCode, 'url' => 'https://ads.example.com/y', 'is_active' => true]), $superAdmin);
        $this->assertSame(2, Activity::query()->where('event', 'code_changed')->count());
    }

    public function test_switching_a_code_slot_back_to_image_clears_and_logs_the_code(): void
    {
        $superAdmin = $this->makePanelUser('super_admin');
        $slot = $this->slot();
        $this->service()->update($slot, $this->data(['type' => 'code', 'code' => '<b>x</b>']), $superAdmin);

        $this->service()->update($slot->fresh() ?? $slot, $this->data(['type' => 'image']), $superAdmin);

        $this->assertNull($slot->fresh()?->code);
        $this->assertSame(AdSlotType::Image, $slot->fresh()?->type);
        $log = Activity::query()->where('event', 'code_changed')->latest('id')->firstOrFail();
        $this->assertNull($log->getProperty('new_sha256'));
        $this->assertSame(hash('sha256', '<b>x</b>'), $log->getProperty('old_sha256'));
    }

    public function test_dangerous_links_are_rejected(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $slot = $this->slot();

        foreach (['javascript:alert(1)', 'data:text/html,x', '//evil.example.com', '/relative', 'ftp://x.example.com', 'https://user:pass@x.example.com', 'https://x.example.com/a b'] as $url) {
            try {
                $this->service()->update($slot, $this->data(['url' => $url]), $editor);
                $this->fail("لینک باید رد شود: {$url}");
            } catch (AdminActionException) {
                $this->assertNull($slot->fresh()?->url, $url);
            }
        }

        Livewire::test(EditAdSlot::class, ['record' => $slot->getKey()])
            ->fillForm(['url' => 'javascript:alert(1)'])
            ->call('save')
            ->assertHasFormErrors(['url']);
    }

    public function test_end_date_must_be_after_start_and_activation_needs_content(): void
    {
        $editor = $this->makePanelUser('editor');
        $slot = $this->slot();

        foreach ([['starts_at' => '2030-02-01 10:00:00', 'ends_at' => '2030-01-01 10:00:00'], ['starts_at' => '2030-02-01 10:00:00', 'ends_at' => '2030-02-01 10:00:00']] as $dates) {
            try {
                $this->service()->update($slot, $this->data($dates), $editor);
                $this->fail('بازه نامعتبر باید رد شود');
            } catch (AdminActionException $exception) {
                $this->assertStringContainsString('تاریخ پایان', $exception->getMessage());
            }
        }

        // فعال کردن جایگاه بدون تصویر ممکن نیست
        $this->expectException(AdminActionException::class);
        $this->service()->update($slot, $this->data(['is_active' => true]), $editor);
    }

    public function test_image_ratio_must_match_the_slot_and_path_must_be_ours(): void
    {
        $editor = $this->makePanelUser('editor');
        $slot = $this->slot(); // 970x90

        $good = $this->imagePath(970, 90);
        $this->service()->update($slot, $this->data(['image' => $good, 'is_active' => true, 'starts_at' => '2030-01-01 00:00:00', 'ends_at' => '2030-03-01 00:00:00']), $editor);
        $slot->refresh();
        $this->assertSame($good, $slot->image);
        $this->assertTrue($slot->is_active);
        $this->assertSame('2030-03-01', $slot->ends_at?->format('Y-m-d'));

        // نسبت ابعاد نادرست (مربع) رد می‌شود
        try {
            $this->service()->update($slot, $this->data(['image' => $this->imagePath(300, 300)]), $editor);
            $this->fail('نسبت ابعاد باید رد شود');
        } catch (AdminActionException $exception) {
            $this->assertStringContainsString('نسبت ابعاد', $exception->getMessage());
            $this->assertStringContainsString('970×90', $exception->getMessage());
            $this->assertSame($good, $slot->fresh()?->image);
        }

        // مسیر دلخواه که Media ما نیست (دستکاری) رد می‌شود
        $this->expectException(AdminActionException::class);
        $this->service()->update($slot, $this->data(['image' => 'media/evil.php']), $editor);
    }

    public function test_changes_bump_only_the_ads_cache(): void
    {
        $cache = app(SiteCache::class);
        $ads = $cache->version(SiteCache::GROUP_ADS);
        $categories = $cache->version(SiteCache::GROUP_CATEGORIES);

        $this->service()->update($this->slot(), $this->data(['url' => 'https://ads.example.com/z']), $this->makePanelUser('editor'));

        $this->assertNotSame($ads, $cache->version(SiteCache::GROUP_ADS));
        $this->assertSame($categories, $cache->version(SiteCache::GROUP_CATEGORIES));
    }

    public function test_code_ad_policy_does_not_depend_on_spatie_permissions(): void
    {
        $slot = $this->slot();
        $slot->update(['type' => AdSlotType::Code, 'code' => '<b>x</b>']);
        $chief = $this->makePanelUser('chief_editor');
        $chief->givePermissionTo('ads.update');

        $this->assertInstanceOf(User::class, $chief);
        $this->assertFalse($chief->can('update', $slot));
        $this->assertTrue($this->makePanelUser('super_admin')->can('update', $slot));
    }
}
