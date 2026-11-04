<?php

namespace Tests\Feature\Prices;

use App\Enums\PriceRecordSource;
use App\Filament\Resources\PriceSources\Pages\ManagePriceSources;
use App\Jobs\FetchPriceSourceJob;
use App\Models\Feature;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\PriceSource;
use App\Services\Prices\PriceSourceUpdater;
use App\Support\Net\UrlGuard;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** دریافت خودکار قیمت: استخراج JSON/HTML، ضریب، سقف تغییر، خطا، اولویت ورود دستی، صف و زمان‌بند (با fixture محلی) */
class PriceSourceFetchTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const URL = 'https://example.com/prices.json';

    private PriceItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        $this->seed(DatabaseSeeder::class);
        UrlGuard::resolveUsing(fn (string $host): array => ['93.184.216.34']);
        config(['automation.prices.retry_ms' => 0, 'automation.prices.attempts' => 3, 'automation.prices.manual_priority_minutes' => 360]);
        $this->item = PriceItem::query()->firstOrFail();
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/prices/'.$name));
    }

    /** @param array<string, mixed> $overrides */
    private function source(array $overrides = []): PriceSource
    {
        return PriceSource::create($overrides + [
            'name' => 'منبع آزمایشی', 'url' => self::URL, 'price_item_id' => $this->item->id,
            'format' => 'json', 'data_path' => 'data.usd.price', 'multiplier' => 1, 'max_change_percent' => 15,
            'fetch_interval_minutes' => 10, 'is_active' => true,
        ]);
    }

    private function updater(): PriceSourceUpdater
    {
        return app(PriceSourceUpdater::class);
    }

    private function history(): int
    {
        return PriceHistory::query()->where('price_item_id', $this->item->id)->count();
    }

    public function test_json_value_is_recorded_as_source_price_with_change_percent(): void
    {
        Http::fake([self::URL => Http::response($this->fixture('source.json'))]);
        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();
        PriceHistory::create(['price_item_id' => $this->item->id, 'price' => '65000', 'source' => PriceRecordSource::Source, 'recorded_at' => now()->subHour()]);
        $source = $this->source();

        $this->assertSame('recorded', $this->updater()->update($source));

        $latest = PriceHistory::query()->where('price_item_id', $this->item->id)->latest('id')->firstOrFail();
        $this->assertSame('68450.00', $latest->price);
        $this->assertSame(PriceRecordSource::Source, $latest->source);
        $this->assertSame($source->id, $latest->price_source_id);
        $this->assertSame('5.31', $latest->change_percent);
        $this->assertNull($source->fresh()->last_error);
        $this->assertNotNull($source->fresh()->last_fetched_at);
    }

    public function test_html_selector_and_multiplier(): void
    {
        Http::fake([self::URL => Http::response($this->fixture('page.html'))]);
        $this->source(['format' => 'html', 'data_path' => '#price .value', 'multiplier' => 0.1]);
        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();

        $this->assertSame('recorded', $this->updater()->update(PriceSource::query()->firstOrFail()));

        // ۶۸٬۴۵۰ × ۰٫۱
        $this->assertSame('6845.00', PriceHistory::query()->where('price_item_id', $this->item->id)->firstOrFail()->price);
    }

    public function test_unreasonable_change_is_rejected_with_a_warning_and_nothing_is_saved(): void
    {
        Http::fake([self::URL => Http::response($this->fixture('source.json'))]);
        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();
        PriceHistory::create(['price_item_id' => $this->item->id, 'price' => '50000', 'source' => PriceRecordSource::Source, 'recorded_at' => now()->subHour()]);
        $source = $this->source();
        Log::spy();

        $this->assertSame('rejected', $this->updater()->update($source));

        $this->assertSame(1, $this->history());
        $this->assertStringContainsString('هشدار', (string) $source->fresh()->last_error);
        $this->assertSame(1, $source->fresh()->consecutive_failures);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_failure_keeps_the_last_valid_price_and_records_the_error(): void
    {
        Http::fake([self::URL => Http::response('', 500)]);
        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();
        PriceHistory::create(['price_item_id' => $this->item->id, 'price' => '60000', 'source' => PriceRecordSource::Source, 'recorded_at' => now()->subHour()]);
        $source = $this->source();
        Log::spy();

        $this->assertSame('failed', $this->updater()->update($source));

        $this->assertSame(1, $this->history());
        $this->assertSame('60000.00', PriceHistory::query()->where('price_item_id', $this->item->id)->firstOrFail()->price);
        $this->assertStringContainsString('500', (string) $source->fresh()->last_error);
        $this->assertSame(1, $source->fresh()->consecutive_failures);
        Http::assertSentCount(3);
        Log::shouldHaveReceived('error')->once();

        // موفقیت بعدی خطا را پاک و شمارنده را صفر می‌کند (Http تازه، چون fake قبلی هنوز برقرار است)
        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake([self::URL => Http::response($this->fixture('source.json'))]);
        PriceHistory::query()->where('price_item_id', $this->item->id)->update(['price' => '66000']);
        $this->assertSame('recorded', $this->updater()->update($source->fresh()));
        $this->assertNull($source->fresh()->last_error);
        $this->assertSame(0, $source->fresh()->consecutive_failures);
    }

    public function test_it_retries_after_a_failure_and_unsafe_urls_are_never_retried(): void
    {
        Http::fake([self::URL => Http::sequence()->push('', 500)->push($this->fixture('source.json'))]);
        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();
        $this->source();

        $this->assertSame('recorded', $this->updater()->update(PriceSource::query()->firstOrFail()));
        Http::assertSentCount(2);

        UrlGuard::resolveUsing(fn (string $host): array => ['10.0.0.5']);
        Http::fake();
        $this->assertSame('failed', $this->updater()->update(PriceSource::query()->firstOrFail()));
        Http::assertNothingSent();
    }

    public function test_recent_manual_price_has_priority_but_old_one_does_not(): void
    {
        Http::fake([self::URL => Http::response($this->fixture('source.json'))]);
        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();
        $manual = PriceHistory::create(['price_item_id' => $this->item->id, 'price' => '68000', 'source' => PriceRecordSource::Manual, 'recorded_at' => now()->subMinutes(30)]);
        $source = $this->source();

        $this->assertSame('skipped', $this->updater()->update($source));
        $this->assertSame(1, $this->history());
        $this->assertNull($source->fresh()->last_error);
        Http::assertNothingSent();

        $manual->recorded_at = now()->subMinutes(361);
        $manual->save();
        $this->assertSame('recorded', $this->updater()->update($source->fresh()));
    }

    public function test_command_queues_only_due_active_sources_and_respects_the_feature(): void
    {
        Queue::fake();
        $due = $this->source(['last_fetched_at' => now()->subMinutes(11)]);
        $this->source(['name' => 'تازه', 'last_fetched_at' => now()->subMinutes(2)]);
        $this->source(['name' => 'غیرفعال', 'is_active' => false]);
        $this->source(['name' => 'بدون قلم', 'price_item_id' => null]);

        $this->artisan('ava:fetch-prices')->assertSuccessful();
        Queue::assertPushed(FetchPriceSourceJob::class, 1);
        Queue::assertPushed(FetchPriceSourceJob::class, fn (FetchPriceSourceJob $job): bool => $job->sourceId === $due->id && $job->uniqueId() === (string) $due->id);

        Queue::fake();
        $feature = Feature::query()->where('key', 'auto_prices')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();
        $this->artisan('ava:fetch-prices')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_job_updates_the_source_and_is_scheduled_without_overlapping(): void
    {
        Http::fake([self::URL => Http::response($this->fixture('source.json'))]);
        PriceHistory::query()->where('price_item_id', $this->item->id)->delete();
        $source = $this->source();

        (new FetchPriceSourceJob($source->id))->handle($this->updater());
        $this->assertSame(1, $this->history());

        $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains($event->command, 'ava:fetch-prices'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_panel_form_saves_fetch_settings_and_test_action_shows_the_value(): void
    {
        Http::fake([self::URL => Http::response($this->fixture('source.json'))]);
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(ManagePriceSources::class)
            ->callAction(TestAction::make('create')->table(), [
                'name' => 'منبع پنل', 'url' => self::URL, 'price_item_id' => $this->item->id, 'method' => 'GET', 'format' => 'json',
                'data_path' => 'data.usd.price', 'multiplier' => 1, 'max_change_percent' => 10, 'fetch_interval_minutes' => 10, 'is_active' => true,
            ])
            ->assertHasNoActionErrors();

        $source = PriceSource::query()->firstOrFail();
        $this->assertSame($this->item->id, $source->price_item_id);

        Livewire::test(ManagePriceSources::class)
            ->callAction(TestAction::make('testFetch')->table($source))
            ->assertNotified();
        // آزمایش چیزی ذخیره نمی‌کند
        $this->assertSame(0, PriceHistory::query()->where('price_source_id', $source->id)->count());
    }
}
