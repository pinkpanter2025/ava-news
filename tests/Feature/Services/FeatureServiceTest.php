<?php

namespace Tests\Feature\Services;

use App\Models\Feature;
use App\Services\FeatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class FeatureServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): FeatureService
    {
        return app(FeatureService::class);
    }

    private function makeFeature(string $key, bool $enabled): Feature
    {
        return Feature::create(['key' => $key, 'title' => $key, 'is_enabled' => $enabled]);
    }

    public function test_it_reads_enabled_and_disabled_features(): void
    {
        $this->makeFeature('on_feature', true);
        $this->makeFeature('off_feature', false);

        $this->assertTrue($this->service()->isEnabled('on_feature'));
        $this->assertFalse($this->service()->isEnabled('off_feature'));
        // دو کلید اعضا را migration می‌سازد
        $this->assertSame(['member_registration' => true, 'member_login' => true, 'auto_prices' => true, 'auto_rss' => true, 'ai_pipeline' => true, 'daily_digest' => true, 'structured_data' => true, 'sitemap' => true, 'site_rss' => true, 'page_cache' => true, 'news_updated_at' => true, 'on_feature' => true, 'off_feature' => false], $this->service()->all());
    }

    public function test_missing_key_is_disabled_and_logs_a_warning_only_once(): void
    {
        Log::spy();

        $this->assertFalse($this->service()->isEnabled('ghost'));
        $this->assertFalse($this->service()->isEnabled('ghost'));

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_second_read_does_not_hit_the_database(): void
    {
        $this->makeFeature('on_feature', true);
        $this->service()->all();

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->service()->isEnabled('on_feature');
        $this->service()->all();

        $this->assertSame(0, $queries);
    }

    public function test_cache_is_flushed_on_create_update_and_delete(): void
    {
        $feature = $this->makeFeature('toggle', false);
        $this->assertFalse($this->service()->isEnabled('toggle'));

        $feature->update(['is_enabled' => true]);
        $this->assertTrue($this->service()->isEnabled('toggle'));

        $this->makeFeature('another', true);
        $this->assertTrue($this->service()->isEnabled('another'));

        $feature->delete();
        $this->assertArrayNotHasKey('toggle', $this->service()->all());
    }

    public function test_global_helper_works(): void
    {
        $this->makeFeature('show_author', true);

        $this->assertTrue(feature('show_author'));
        $this->assertFalse(feature('unknown_feature'));
    }
}
