<?php

namespace Tests\Feature\Services;

use App\Models\Setting;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): SettingService
    {
        return app(SettingService::class);
    }

    public function test_it_reads_stored_structure_and_falls_back_to_default(): void
    {
        $name = ['fa' => 'آوا نیوز', 'en' => 'Ava News'];
        Setting::create(['key' => 'site_name', 'value' => $name]);

        $this->assertEquals($name, $this->service()->get('site_name'));
        $this->assertSame('fallback', $this->service()->get('missing', 'fallback'));
        $this->assertNull($this->service()->get('missing'));
    }

    public function test_set_creates_then_updates_without_duplicates(): void
    {
        $this->service()->set('slider_count', 5);
        $this->assertSame(5, $this->service()->get('slider_count'));

        $this->service()->set('slider_count', 8);
        $this->assertSame(8, $this->service()->get('slider_count'));
        $this->assertSame(1, Setting::where('key', 'slider_count')->count());
    }

    public function test_second_read_does_not_hit_the_database(): void
    {
        Setting::create(['key' => 'site_name', 'value' => ['fa' => 'الف', 'en' => 'A']]);
        $this->service()->all();

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->service()->get('site_name');
        $this->service()->all();

        $this->assertSame(0, $queries);
    }

    public function test_cache_is_flushed_on_create_update_and_delete(): void
    {
        $setting = Setting::create(['key' => 'footer_text', 'value' => 'old']);
        $this->assertSame('old', $this->service()->get('footer_text'));

        $setting->update(['value' => 'new']);
        $this->assertSame('new', $this->service()->get('footer_text'));

        Setting::create(['key' => 'other', 'value' => 'x']);
        $this->assertSame('x', $this->service()->get('other'));

        $setting->delete();
        $this->assertSame('gone', $this->service()->get('footer_text', 'gone'));
    }

    public function test_global_helper_works(): void
    {
        Setting::create(['key' => 'site_name', 'value' => ['fa' => 'الف', 'en' => 'A']]);

        $this->assertEquals(['fa' => 'الف', 'en' => 'A'], setting('site_name'));
        $this->assertSame('d', setting('nope', 'd'));
    }
}
