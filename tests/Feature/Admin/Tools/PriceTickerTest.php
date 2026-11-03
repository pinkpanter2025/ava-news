<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\PriceRecordSource;
use App\Filament\Resources\PriceItems\Pages\ManagePriceItems;
use App\Filament\Resources\PriceItems\PriceItemResource;
use App\Filament\Resources\PriceSources\Pages\ManagePriceSources;
use App\Filament\Resources\PriceSources\PriceSourceResource;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\PriceSource;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use App\Services\Prices\PriceService;
use App\Support\Net\UrlGuard;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** تیکر بازار: اقلام، ترتیب، ثبت دستی قیمت، درصد تغییر، تاریخچه و منابع قیمت */
class PriceTickerTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        UrlGuard::resolveUsing(fn (string $host): array => ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    private function item(string $key = 'usd', int $order = 0): PriceItem
    {
        return PriceItem::create([
            'key' => $key,
            'name' => ['fa' => "قلم {$key}", 'en' => strtoupper($key)],
            'unit' => 'تومان',
            'sort_order' => $order,
        ]);
    }

    // ---- ثبت دستی قیمت ----

    public function test_first_price_has_no_change_and_second_computes_percent_from_the_previous(): void
    {
        $editor = $this->makePanelUser('editor');
        $item = $this->item();
        $service = app(PriceService::class);

        $first = $service->record($item, '100000', $editor);
        $this->assertNull($first->change_percent);
        $this->assertSame(PriceRecordSource::Manual, $first->source);
        $this->assertNull($first->price_source_id);

        $this->travel(1)->minute();
        $second = $service->record($item, '110000', $editor);
        $this->assertSame('10.00', $second->change_percent);

        $this->travel(1)->minute();
        $third = $service->record($item, '99000', $editor);
        $this->assertSame('-10.00', $third->change_percent);

        $this->assertSame(3, PriceHistory::query()->where('price_item_id', $item->id)->count());
        $this->assertSame(99000.0, $service->latestPrice($item));
    }

    public function test_price_accepts_separators_and_decimals_but_rejects_garbage_zero_and_negative(): void
    {
        $editor = $this->makePanelUser('editor');
        $item = $this->item();
        $service = app(PriceService::class);

        $this->assertSame('1234567.50', $service->record($item, '1,234,567.5', $editor)->price);

        foreach (['abc', '0', '-5', '', '1e400', '9999999999999999999999'] as $bad) {
            try {
                $service->record($item, $bad, $editor);
                $this->fail("قیمت «{$bad}» باید رد شود.");
            } catch (AdminActionException) {
                $this->assertSame(1, PriceHistory::query()->count());
            }
        }
    }

    public function test_reporter_cannot_record_prices_or_see_the_page(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $item = $this->item();

        try {
            app(PriceService::class)->record($item, '100', $reporter);
            $this->fail('خبرنگار اجازه ثبت قیمت ندارد.');
        } catch (AdminActionException) {
            $this->assertSame(0, PriceHistory::query()->count());
        }

        $this->actingAs($reporter, 'admin')->get(PriceItemResource::getUrl())->assertForbidden();
    }

    public function test_record_price_action_in_the_panel_stores_manual_history(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $item = $this->item();

        Livewire::test(ManagePriceItems::class)
            ->callAction(TestAction::make('recordPrice')->table($item), ['price' => '250000'])
            ->assertNotified('قیمت ثبت شد');

        $this->assertSame('manual', PriceHistory::query()->firstOrFail()->source->value);

        Livewire::test(ManagePriceItems::class)
            ->callAction(TestAction::make('recordPrice')->table($item), ['price' => 'خراب'])
            ->assertHasActionErrors(['price']);
        $this->assertSame(1, PriceHistory::query()->count());
    }

    // ---- ترتیب ----

    public function test_move_up_and_down_swaps_neighbours_and_keeps_order_contiguous(): void
    {
        $editor = $this->makePanelUser('editor');
        $a = $this->item('a', 1);
        $b = $this->item('b', 2);
        $c = $this->item('c', 3);
        $service = app(PriceService::class);

        $service->move($c, 'up', $editor);
        $this->assertSame(['a', 'c', 'b'], PriceItem::query()->orderBy('sort_order')->pluck('key')->all());

        $service->move($a, 'up', $editor); // بالاترین: بی‌اثر
        $service->move($b, 'down', $editor); // پایین‌ترین: بی‌اثر
        $this->assertSame(['a', 'c', 'b'], PriceItem::query()->orderBy('sort_order')->pluck('key')->all());

        $service->move($a, 'down', $editor);
        $this->assertSame(['c', 'a', 'b'], PriceItem::query()->orderBy('sort_order')->pluck('key')->all());
        $this->assertSame([1, 2, 3], PriceItem::query()->orderBy('sort_order')->pluck('sort_order')->all());
    }

    public function test_new_item_goes_to_the_end_of_the_list(): void
    {
        $this->item('a', 1);
        $this->item('b', 5);

        $this->assertSame(6, $this->item('c', 0)->sort_order);
    }

    // ---- ساخت و ویرایش و حذف ----

    public function test_item_form_validates_key_and_creates_item(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        foreach (['USD', '1abc', 'a b', 'x'] as $badKey) {
            Livewire::test(ManagePriceItems::class)
                ->callAction(TestAction::make('create')->table(), ['key' => $badKey, 'name' => ['fa' => 'دلار'], 'unit' => 'تومان'])
                ->assertHasActionErrors(['key']);
        }

        Livewire::test(ManagePriceItems::class)
            ->callAction(TestAction::make('create')->table(), [
                'key' => 'gbp', 'name' => ['fa' => 'پوند', 'en' => 'Pound'], 'unit' => 'تومان', 'show_in_ticker' => true, 'show_in_table' => false,
            ])
            ->assertHasNoActionErrors();

        $item = PriceItem::query()->where('key', 'gbp')->firstOrFail();
        $this->assertTrue($item->show_in_ticker);
        $this->assertFalse($item->show_in_table);

        // کلید تکراری رد می‌شود
        Livewire::test(ManagePriceItems::class)
            ->callAction(TestAction::make('create')->table(), ['key' => 'gbp', 'name' => ['fa' => 'پوند ۲'], 'unit' => 'تومان'])
            ->assertHasActionErrors(['key']);
    }

    public function test_item_with_history_cannot_be_deleted_but_empty_item_can(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $withHistory = $this->item('usd');
        $empty = $this->item('eur');
        app(PriceService::class)->record($withHistory, '100', $editor);

        Livewire::test(ManagePriceItems::class)->callAction(TestAction::make('delete')->table($withHistory));
        $this->assertNotNull(PriceItem::query()->find($withHistory->id));
        $this->assertSame(1, PriceHistory::query()->count());

        // لایه مدل هم حذف را رد می‌کند (cascade تاریخچه را پاک می‌کرد)
        $this->assertFalse($withHistory->delete());
        $this->assertSame(1, PriceHistory::query()->count());

        Livewire::test(ManagePriceItems::class)->callAction(TestAction::make('delete')->table($empty));
        $this->assertNull(PriceItem::query()->find($empty->id));
    }

    // ---- نمودار و کش ----

    public function test_chart_series_is_chronological_and_limited(): void
    {
        $editor = $this->makePanelUser('editor');
        $item = $this->item();
        $service = app(PriceService::class);

        foreach ([100, 110, 121] as $price) {
            $service->record($item, (string) $price, $editor);
            $this->travel(1)->minute();
        }

        $series = $service->series($item, 2);

        $this->assertSame([110.0, 121.0], array_column($series, 'price'));
    }

    public function test_chart_view_renders_svg_and_escapes_text(): void
    {
        $editor = $this->makePanelUser('editor');
        $item = PriceItem::create(['key' => 'xss', 'name' => ['fa' => '<script>x</script>'], 'unit' => 'تومان']);
        app(PriceService::class)->record($item, '100', $editor);

        $html = view('filament.admin.price-history', [
            'item' => $item,
            'series' => app(PriceService::class)->series($item),
            'manual' => PriceRecordSource::Manual,
        ])->render();

        $this->assertStringContainsString('<svg', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
    }

    public function test_chart_view_handles_an_item_without_prices(): void
    {
        $html = view('filament.admin.price-history', ['item' => $this->item(), 'series' => [], 'manual' => PriceRecordSource::Manual])->render();

        $this->assertStringContainsString('هنوز قیمتی', $html);
    }

    public function test_changes_bump_the_prices_cache_version(): void
    {
        $editor = $this->makePanelUser('editor');
        $cache = app(SiteCache::class);
        $before = $cache->version(SiteCache::GROUP_PRICES);

        $item = $this->item();
        $afterItem = $cache->version(SiteCache::GROUP_PRICES);
        app(PriceService::class)->record($item, '100', $editor);
        $afterPrice = $cache->version(SiteCache::GROUP_PRICES);

        $this->assertNotSame($before, $afterItem);
        $this->assertNotSame($afterItem, $afterPrice);
    }

    // ---- منابع قیمت ----

    public function test_price_source_form_creates_a_source_with_a_public_url(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(ManagePriceSources::class)
            ->callAction(TestAction::make('create')->table(), [
                'name' => 'منبع نمونه', 'url' => 'https://example.com/prices.json', 'method' => 'GET', 'fetch_interval_minutes' => 30, 'is_active' => true,
            ])
            ->assertHasNoActionErrors();

        $source = PriceSource::query()->firstOrFail();
        $this->assertSame(30, $source->fetch_interval_minutes);
        $this->assertNull($source->last_error);
    }

    public function test_price_source_rejects_internal_urls_bad_interval_and_method(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        foreach (['http://127.0.0.1/x', 'http://localhost/x', 'ftp://example.com/x', 'file:///etc/passwd', 'http://169.254.169.254/latest', 'https://example.com:8443/x', 'javascript:alert(1)'] as $url) {
            Livewire::test(ManagePriceSources::class)
                ->callAction(TestAction::make('create')->table(), ['name' => 'بد', 'url' => $url, 'method' => 'GET', 'fetch_interval_minutes' => 30])
                ->assertHasActionErrors(['url']);
        }

        Livewire::test(ManagePriceSources::class)
            ->callAction(TestAction::make('create')->table(), ['name' => 'بد', 'url' => 'https://example.com/x', 'method' => 'GET', 'fetch_interval_minutes' => 1])
            ->assertHasActionErrors(['fetch_interval_minutes']);

        Livewire::test(ManagePriceSources::class)
            ->callAction(TestAction::make('create')->table(), ['name' => 'بد', 'url' => 'https://example.com/x', 'method' => 'DELETE', 'fetch_interval_minutes' => 30])
            ->assertHasActionErrors(['method']);

        $this->assertSame(0, PriceSource::query()->count());
    }

    public function test_price_source_hostname_resolving_to_a_private_ip_is_rejected(): void
    {
        UrlGuard::resolveUsing(fn (string $host): array => ['93.184.216.34', '10.0.0.5']);
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(ManagePriceSources::class)
            ->callAction(TestAction::make('create')->table(), ['name' => 'بد', 'url' => 'https://rebind.example.com/x', 'method' => 'GET', 'fetch_interval_minutes' => 30])
            ->assertHasActionErrors(['url']);
    }

    public function test_reporter_cannot_open_price_sources(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin')
            ->get(PriceSourceResource::getUrl())
            ->assertForbidden();
    }

    public function test_source_error_text_is_escaped_in_the_list(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $source = PriceSource::create(['name' => 'منبع', 'url' => 'https://example.com/x', 'last_error' => '<script>alert(1)</script>']);

        Livewire::test(ManagePriceSources::class)
            ->assertCanSeeTableRecords([$source])
            ->assertDontSeeHtml('<script>alert(1)</script>');
    }
}
