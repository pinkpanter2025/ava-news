<?php

namespace Tests\Feature\Prices;

use App\Enums\PriceRecordSource;
use App\Filament\Resources\PriceItems\Pages\ManagePriceItems;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\PriceSource;
use App\Services\Prices\EffectivePrice;
use App\Services\SettingService;
use App\Services\Site\SiteShell;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** قیمت نمایشی: اولویت خودکار، برگشت به دستی با کهنگی یا خطا، و قلم بدون منبع خودکار */
class EffectivePriceTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private PriceItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        $this->seed(DatabaseSeeder::class);
        $this->item = PriceItem::query()->firstOrFail();
        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();
    }

    private function record(PriceRecordSource $source, string $price, int $minutesAgo): PriceHistory
    {
        return PriceHistory::create(['price_item_id' => $this->item->id, 'price' => $price, 'source' => $source, 'recorded_at' => now()->subMinutes($minutesAgo)]);
    }

    private function source(array $overrides = []): PriceSource
    {
        return PriceSource::create($overrides + ['name' => 'منبع', 'url' => 'https://example.com/p', 'price_item_id' => $this->item->id, 'format' => 'json', 'data_path' => 'p', 'multiplier' => 1, 'max_change_percent' => 15, 'fetch_interval_minutes' => 10, 'is_active' => true]);
    }

    /** @return array{history: PriceHistory, mode: string, fallback: bool}|null */
    private function effective(): ?array
    {
        return app(EffectivePrice::class)->resolve([$this->item->id])[$this->item->id] ?? null;
    }

    public function test_fresh_auto_price_beats_a_newer_manual_one(): void
    {
        $this->source();
        $this->record(PriceRecordSource::Source, '100', 10);
        $this->record(PriceRecordSource::Manual, '90', 1);

        $result = $this->effective();

        $this->assertSame('auto', $result['mode']);
        $this->assertSame('100.00', $result['history']->price);
        $this->assertFalse($result['fallback']);
    }

    public function test_stale_auto_price_falls_back_to_manual_and_the_threshold_is_configurable(): void
    {
        $this->source();
        $this->record(PriceRecordSource::Source, '100', 45);
        $this->record(PriceRecordSource::Manual, '90', 200);

        $result = $this->effective();
        $this->assertSame('manual', $result['mode']);
        $this->assertTrue($result['fallback']);

        app(SettingService::class)->set(EffectivePrice::STALE_KEY, 60);
        $this->assertSame('auto', $this->effective()['mode']);
    }

    public function test_source_error_or_warning_switches_to_manual_and_recovers(): void
    {
        $source = $this->source();
        $this->record(PriceRecordSource::Source, '100', 5);
        $this->record(PriceRecordSource::Manual, '90', 500);

        $source->last_error = 'درخواست انجام نشد.';
        $source->save();
        $this->assertSame('manual', $this->effective()['mode']);

        $source->last_error = null;
        $source->save();
        $this->assertSame('auto', $this->effective()['mode']);
    }

    public function test_item_without_active_source_keeps_the_newest_record_and_stale_auto_is_better_than_nothing(): void
    {
        $this->record(PriceRecordSource::Manual, '90', 5);
        $this->assertSame('manual', $this->effective()['mode']);

        // فقط قیمت خودکار کهنه (منبع فعال، بدون دستی) نمایش داده می‌شود نه «بدون قیمت»
        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();
        $this->source();
        $this->record(PriceRecordSource::Source, '100', 300);
        $this->assertSame('auto', $this->effective()['mode']);
    }

    public function test_site_ticker_follows_the_same_rule_and_cache_clears_when_a_source_breaks(): void
    {
        $this->item->show_in_ticker = true;
        $this->item->save();
        $source = $this->source();
        $this->record(PriceRecordSource::Source, '100', 5);
        $this->record(PriceRecordSource::Manual, '90', 1);
        Cache::flush();

        $first = collect(app(SiteShell::class)->prices('fa'))->firstWhere('key', $this->item->key);
        $this->assertStringContainsString('۱۰۰', $first['price']);

        $source->last_error = 'خطا';
        $source->save();

        $second = collect(app(SiteShell::class)->prices('fa'))->firstWhere('key', $this->item->key);
        $this->assertStringContainsString('۹۰', $second['price']);
    }

    public function test_panel_shows_auto_or_manual_badge_with_update_time(): void
    {
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');
        $this->source();
        $this->record(PriceRecordSource::Source, '100', 5);

        Livewire::test(ManagePriceItems::class)
            ->assertSee('خودکار')
            ->assertSee('منبع قیمت');

        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();
        $this->record(PriceRecordSource::Manual, '90', 5);
        $this->app->forgetScopedInstances();
        Livewire::test(ManagePriceItems::class)->assertSee('دستی');
    }
}
