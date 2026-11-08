<?php

namespace Tests\Feature\Site;

use App\Models\Menu;
use App\Models\MenuItem;
use App\Services\SettingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** فوتر چندستونه: ستون‌ها از دو منوی فوتر (عنوان ستون = عنوان منو) و تنظیمات سایت می‌آیند */
class FooterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Cache::flush();
    }

    public function test_footer_columns_and_titles_come_from_the_two_footer_menus(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('site.footer_titles.footer_categories', 'دسته‌بندی‌ها')
            ->where('site.footer_titles.footer', 'لینک‌های سریع')
            ->has('site.menus.footer_categories', 4)
            ->has('site.menus.footer'));

        $this->get('/en')->assertInertia(fn (Assert $page) => $page
            ->where('site.footer_titles.footer_categories', 'Categories')
            ->where('site.footer_titles.footer', 'Quick Links'));
    }

    public function test_editing_a_menu_title_or_item_changes_the_footer_immediately(): void
    {
        $this->get('/')->assertOk();

        $menu = Menu::query()->where('location', 'footer_categories')->firstOrFail();
        $menu->setTranslation('title', 'fa', 'موضوعات');
        $menu->save();

        $item = MenuItem::query()->where('menu_id', $menu->id)->orderBy('sort_order')->firstOrFail();
        $item->is_active = false;
        $item->save();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('site.footer_titles.footer_categories', 'موضوعات')
            ->has('site.menus.footer_categories', 3));
    }

    public function test_contact_and_social_data_for_the_footer_come_from_site_settings(): void
    {
        $settings = app(SettingService::class);
        $settings->set('contact_email', 'desk@example.org');
        $settings->set('contact_phone', '021-12345678');
        $settings->set('contact_address', ['fa' => 'تهران، خیابان آزمایش', 'en' => 'Test St, Tehran']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('settings.contact_email', 'desk@example.org')
            ->where('settings.contact_phone', '021-12345678')
            ->where('settings.contact_address.fa', 'تهران، خیابان آزمایش'));
    }
}
