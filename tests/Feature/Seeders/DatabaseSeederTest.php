<?php

namespace Tests\Feature\Seeders;

use App\Models\Category;
use App\Models\Feature;
use App\Models\Menu;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        'roles', 'permissions', 'categories', 'features', 'settings',
        'price_items', 'pages', 'menus', 'menu_items',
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
        $this->assertSame(23, $afterFirstRun['features']);
        $this->assertSame(5, $afterFirstRun['price_items']);
        $this->assertSame(2, $afterFirstRun['pages']);
        $this->assertSame(2, $afterFirstRun['menus']);
        $this->assertSame(10, $afterFirstRun['menu_items']);
        $this->assertSame(31, $afterFirstRun['categories']);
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

    public function test_subcategories_inherit_active_state_and_member_has_no_permissions(): void
    {
        $this->seed();

        $this->assertTrue(Category::where('slug_fa', 'سیاست-داخلی')->firstOrFail()->is_active);
        $this->assertFalse(Category::where('slug_fa', 'سینما')->firstOrFail()->is_active);
        $this->assertCount(0, Role::findByName('member', 'web')->permissions);
    }
}
