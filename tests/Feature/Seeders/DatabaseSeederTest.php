<?php

namespace Tests\Feature\Seeders;

use App\Models\Category;
use App\Models\Feature;
use App\Models\Menu;
use App\Models\Setting;
use App\Services\FeatureService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        'roles', 'permissions', 'categories', 'features', 'settings',
        'price_items', 'pages', 'menus', 'menu_items', 'ad_slots',
    ];

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $counts = [];

        foreach (self::TABLES as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    public function test_seeding_twice_does_not_change_row_counts(): void
    {
        $this->seed();
        $afterFirstRun = $this->rowCounts();

        $this->seed();

        $this->assertSame($afterFirstRun, $this->rowCounts());

        // اطمینان از اینکه اجرای اول واقعاً داده ساخته است
        $this->assertSame(5, $afterFirstRun['roles']);
        $this->assertSame(34, $afterFirstRun['features']);
        $this->assertSame(5, $afterFirstRun['price_items']);
        $this->assertSame(2, $afterFirstRun['pages']);
        $this->assertSame(3, $afterFirstRun['menus']);
        $this->assertSame(14, $afterFirstRun['menu_items']);
        $this->assertSame(31, $afterFirstRun['categories']);
        $this->assertSame(4, $afterFirstRun['ad_slots']);
    }

    public function test_manual_changes_are_not_overwritten_by_reseeding(): void
    {
        $this->seed();

        Feature::where('key', 'comments')->update(['is_enabled' => false]);
        Category::withTrashed()->where('slug_fa', 'سیاست')->firstOrFail()->update(['is_active' => false]);
        Category::withTrashed()->where('slug_fa', 'جامعه')->firstOrFail()->update(['is_active' => true]);
        // از طریق مدل (نه update خام) تا cast ستون json اعمال شود
        Setting::where('key', 'slider_count')->firstOrFail()->update(['value' => 8]);
        Role::findByName('reporter', 'web')->givePermissionTo('news.delete');
        Role::findByName('editor', 'web')->revokePermissionTo('news.publish');
        Menu::where('location', 'footer')->firstOrFail()->items()->first()?->delete();

        $this->seed();

        $this->assertFalse(Feature::where('key', 'comments')->firstOrFail()->is_enabled);
        $this->assertFalse(Category::where('slug_fa', 'سیاست')->firstOrFail()->is_active);
        $this->assertTrue(Category::where('slug_fa', 'جامعه')->firstOrFail()->is_active);
        $this->assertSame(8, Setting::where('key', 'slider_count')->firstOrFail()->value);
        $this->assertTrue(Role::findByName('reporter', 'web')->hasPermissionTo('news.delete'));
        $this->assertFalse(Role::findByName('editor', 'web')->hasPermissionTo('news.publish'));
        $this->assertSame(3, Menu::where('location', 'footer')->firstOrFail()->items()->count());
    }

    public function test_seeding_flushes_stale_feature_and_setting_caches(): void
    {
        // کش قبل از seed با جدول خالی پر شده است (مثلاً درخواستی بین migrate و seed)
        $this->assertFalse(app(FeatureService::class)->isEnabled('comments'));
        $this->assertNull(app(SettingService::class)->get('slider_count'));
        // فقط دو ردیف migration اعضا هست؛ بقیه‌ی ویژگی‌ها را seeder می‌سازد
        $this->assertSame(['member_registration' => true, 'member_login' => true, 'auto_prices' => true, 'auto_rss' => true, 'ai_pipeline' => true, 'daily_digest' => true, 'structured_data' => true, 'sitemap' => true, 'site_rss' => true, 'page_cache' => true, 'news_updated_at' => true], Cache::get(FeatureService::CACHE_KEY));

        // seeder با WithoutModelEvents اجرا می‌شود، پس رویدادهای مدل کش را پاک نمی‌کنند
        $this->seed();

        $this->assertNull(Cache::get(FeatureService::CACHE_KEY));
        $this->assertNull(Cache::get(SettingService::CACHE_KEY));
        $this->assertTrue(app(FeatureService::class)->isEnabled('comments'));
        $this->assertNotNull(app(SettingService::class)->get('slider_count'));
    }

    public function test_subcategories_inherit_active_state_and_member_has_no_permissions(): void
    {
        $this->seed();

        $this->assertTrue(Category::where('slug_fa', 'سیاست-داخلی')->firstOrFail()->is_active);
        $this->assertFalse(Category::where('slug_fa', 'سینما')->firstOrFail()->is_active);
        $this->assertCount(0, Role::findByName('member', 'web')->permissions);
    }
}
