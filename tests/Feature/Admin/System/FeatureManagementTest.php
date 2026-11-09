<?php

namespace Tests\Feature\Admin\System;

use App\Filament\Pages\FeatureManagement;
use App\Models\Feature;
use App\Services\FeatureService;
use App\Support\FeatureCatalog;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** مدیریت ویژگی‌ها: دسترسی سردبیر به بالا، گروه‌بندی، ذخیره‌ی فوری و پاک شدن کش */
class FeatureManagementTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        $this->seed(FeatureSeeder::class);
    }

    public function test_only_chief_editor_and_super_admin_open_the_page(): void
    {
        foreach (['super_admin' => true, 'chief_editor' => true, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $response = $this->actingAs($this->makePanelUser($role), 'admin')->get(FeatureManagement::getUrl());
            $allowed ? $response->assertOk() : $response->assertForbidden();
        }
    }

    public function test_a_lower_role_cannot_toggle_through_livewire(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(FeatureManagement::class)->assertForbidden();
        $this->assertTrue(Feature::query()->where('key', 'comments')->value('is_enabled'));
    }

    public function test_every_seeded_feature_is_in_a_group_with_a_description(): void
    {
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');

        $groups = Livewire::test(FeatureManagement::class)->instance()->groups();

        $this->assertSame(['header', 'home', 'article', 'members', 'automation', 'seo', 'general'], array_keys($groups));
        $this->assertSame(Feature::query()->count(), collect($groups)->flatten(1)->count());
        foreach (collect($groups)->flatten(1) as $row) {
            $this->assertNotSame('', $row['description'], $row['key']);
        }
        $this->assertSame(FeatureCatalog::HEADER, FeatureCatalog::groupOf('breaking_ticker'));
        $this->assertSame(FeatureCatalog::GENERAL, FeatureCatalog::groupOf('unknown_future_key'));
    }

    public function test_toggle_saves_at_once_flushes_the_cache_and_logs(): void
    {
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');
        $this->assertTrue(app(FeatureService::class)->isEnabled('comments')); // کش را پر می‌کند

        Livewire::test(FeatureManagement::class)->call('toggle', 'comments')->assertNotified('نظرات خاموش شد');

        $this->assertFalse(Feature::query()->where('key', 'comments')->value('is_enabled'));
        $this->assertFalse(app(FeatureService::class)->isEnabled('comments'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'features', 'event' => 'disabled']);

        Livewire::test(FeatureManagement::class)->call('toggle', 'comments');
        $this->assertTrue(app(FeatureService::class)->isEnabled('comments'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'features', 'event' => 'enabled']);
    }

    public function test_toggle_touches_only_the_chosen_feature_and_ignores_unknown_keys(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $before = Feature::query()->pluck('is_enabled', 'key')->all();

        Livewire::test(FeatureManagement::class)->call('toggle', 'no_such_feature')->call('toggle', "x' OR 1=1 --");
        $this->assertSame($before, Feature::query()->pluck('is_enabled', 'key')->all());

        Livewire::test(FeatureManagement::class)->call('toggle', 'ads');
        $after = Feature::query()->pluck('is_enabled', 'key')->all();
        $this->assertFalse($after['ads']);
        unset($before['ads'], $after['ads']);
        $this->assertSame($before, $after);
    }
}
