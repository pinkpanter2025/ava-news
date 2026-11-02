<?php

namespace Tests\Feature\Http;

use App\Models\Feature;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SharedPropsTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_settings_and_features_are_shared_but_secrets_are_not(): void
    {
        Feature::create(['key' => 'show_author', 'title' => 'نمایش نویسنده', 'is_enabled' => true]);
        Setting::create(['key' => 'site_name', 'value' => ['fa' => 'آوا نیوز', 'en' => 'Ava News']]);
        Setting::create(['key' => 'ai_daily_budget_usd', 'value' => 1]);
        // کلید جدید که در فهرست سفید نیست باید پیش‌فرض خصوصی بماند
        Setting::create(['key' => 'some_future_key', 'value' => 'private']);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('features.show_author', true)
                ->where('settings.site_name.fa', 'آوا نیوز')
                ->where('settings.site_name.en', 'Ava News')
                ->missing('settings.ai_daily_budget_usd')
                ->missing('settings.some_future_key')
            );
    }
}
