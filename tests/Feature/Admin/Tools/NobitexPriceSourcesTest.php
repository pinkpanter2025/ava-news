<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\PriceRecordSource;
use App\Filament\Resources\PriceSources\Pages\ManagePriceSources;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\PriceSource;
use App\Services\Prices\NobitexPriceSources;
use App\Services\Prices\PriceSourceUpdater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** منبع نوبیتکس: ساخت منبع و قلم برای ارزهای انتخابی، تبدیل ریال به تومان و قواعد محافظ */
class NobitexPriceSourcesTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    private function statsBody(string $latest): string
    {
        return (string) json_encode(['status' => 'ok', 'stats' => ['usdt-rls' => ['latest' => $latest], 'btc-rls' => ['latest' => '202349986750']]]);
    }

    public function test_sync_creates_items_and_sources_with_toman_conversion_and_five_minute_interval(): void
    {
        $count = app(NobitexPriceSources::class)->sync(['usdt', 'btc', 'not-a-coin']);

        $this->assertSame(2, $count);
        $source = PriceSource::query()->where('url', NobitexPriceSources::url('usdt'))->firstOrFail();
        $this->assertSame(5, $source->fetch_interval_minutes);
        $this->assertSame('stats.usdt-rls.latest', $source->data_path);
        $this->assertEqualsWithDelta(0.1, (float) $source->multiplier, 0.0001);
        $this->assertSame('15.00', (string) $source->max_change_percent);
        $this->assertSame('crypto_usdt', $source->item->key);
        $this->assertSame('تتر', $source->item->getTranslation('name', 'fa'));
        $this->assertSame(['usdt', 'btc'], app(NobitexPriceSources::class)->active());
    }

    public function test_deselecting_a_coin_turns_it_off_without_deleting_anything_and_manual_items_are_untouched(): void
    {
        $usd = PriceItem::create(['key' => 'usd', 'name' => ['fa' => 'دلار'], 'unit' => 'تومان', 'sort_order' => 1]);
        app(NobitexPriceSources::class)->sync(['usdt', 'btc']);
        app(NobitexPriceSources::class)->sync(['btc']);

        $this->assertSame(['btc'], app(NobitexPriceSources::class)->active());
        $this->assertSame(2, PriceSource::query()->count());
        $this->assertSame(1, PriceItem::query()->where('key', 'crypto_usdt')->count());
        $this->assertTrue($usd->fresh()?->exists);
        $this->assertSame(0, PriceSource::query()->where('price_item_id', $usd->id)->count());
    }

    public function test_real_response_shape_is_read_converted_and_big_changes_are_rejected(): void
    {
        app(NobitexPriceSources::class)->sync(['usdt']);
        $source = PriceSource::query()->with('item')->firstOrFail();
        Http::fake(['apiv2.nobitex.ir/*' => Http::sequence()->push($this->statsBody('2662940'))->push($this->statsBody('3994410'))]);

        $this->assertSame(PriceSourceUpdater::RECORDED, app(PriceSourceUpdater::class)->update($source));
        $history = PriceHistory::query()->where('price_item_id', $source->price_item_id)->latest('id')->firstOrFail();
        $this->assertSame(PriceRecordSource::Source, $history->source);
        $this->assertEqualsWithDelta(266294.0, (float) $history->price, 0.01);

        // جهش ۵۰٪ نسبت به قیمت قبلی: ذخیره نمی‌شود و هشدار می‌ماند
        $this->assertSame(PriceSourceUpdater::REJECTED, app(PriceSourceUpdater::class)->update($source->fresh()));
        $this->assertSame(1, PriceHistory::query()->where('price_item_id', $source->price_item_id)->count());
    }

    public function test_panel_action_saves_selected_coins(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(ManagePriceSources::class)
            ->callAction('nobitex', ['coins' => ['usdt', 'eth']])
            ->assertHasNoActionErrors();

        $this->assertSame(['usdt', 'eth'], app(NobitexPriceSources::class)->active());
    }
}
