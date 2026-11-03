<?php

namespace Tests\Feature\Admin\System;

use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Models\Feature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** لاگ فعالیت: دسترسی سردبیر به بالا، فقط‌خواندنی، فیلترها، آی‌پی و بدون N+1 */
class ActivityLogTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    private function log(string $name, string $description, ?User $causer = null, ?string $at = null, ?string $ip = null): Activity
    {
        $activity = activity($name)->causedBy($causer)->log($description);

        if ($at !== null || $ip !== null) {
            $activity->forceFill(array_filter(['created_at' => $at, 'ip_address' => $ip]))->save();
        }

        return $activity;
    }

    public function test_only_chief_editor_and_super_admin_open_the_log(): void
    {
        foreach (['super_admin' => true, 'chief_editor' => true, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $response = $this->actingAs($this->makePanelUser($role), 'admin')->get(ActivityLogResource::getUrl());
            $allowed ? $response->assertOk() : $response->assertForbidden();
        }
    }

    public function test_it_is_strictly_read_only(): void
    {
        $user = $this->makePanelUser('chief_editor');
        $activity = $this->log('news', 'تست', $user);
        $this->actingAs($user, 'admin');

        $this->assertFalse(ActivityLogResource::canCreate());
        $this->assertFalse(ActivityLogResource::canEdit($activity));
        $this->assertFalse(ActivityLogResource::canDelete($activity));
        $this->assertFalse(ActivityLogResource::canDeleteAny());
        $this->assertSame(['index'], array_keys(ActivityLogResource::getPages()));
        // policy هم برای نوشتن false است (کاربر غیرمدیر کل)
        foreach (['create', 'update', 'delete'] as $ability) {
            $this->assertFalse($user->can($ability, $activity), $ability);
        }
    }

    public function test_rows_show_user_type_action_subject_and_jalali_time(): void
    {
        $user = $this->makePanelUser('chief_editor');
        $feature = Feature::query()->create(['key' => 'comments', 'title' => 'نظرات', 'is_enabled' => true]);
        activity('features')->causedBy($user)->performedOn($feature)->log('خاموش شد: نظرات');
        Activity::query()->latest('id')->first()?->forceFill(['created_at' => '2026-11-03 10:00:00'])->save();
        $this->actingAs($user, 'admin');

        Livewire::test(ListActivityLogs::class)
            ->assertSee($user->name)
            ->assertSee('ویژگی‌ها')
            ->assertSee('خاموش شد: نظرات')
            ->assertSee('ویژگی #'.$feature->id)
            ->assertSee('۱۴۰۵/۰۸/۱۲ ۱۰:۰۰');
    }

    public function test_activity_gets_the_request_ip_and_old_auth_rows_fall_back_to_properties(): void
    {
        $user = $this->makePanelUser('super_admin');
        $this->actingAs($user, 'admin');

        $this->assertNotNull($this->log('system', 'جدید')->getAttribute('ip_address'));

        activity('auth')->withProperties(['ip' => '203.0.113.9'])->log('ورود');
        Activity::query()->where('description', 'ورود')->update(['ip_address' => null]);

        Livewire::test(ListActivityLogs::class)->assertSee('203.0.113.9')->assertSee('127.0.0.1');
    }

    public function test_filters_by_user_type_and_date_range(): void
    {
        $viewer = $this->makePanelUser('super_admin');
        $other = $this->makePanelUser('editor');
        $this->log('news', 'الف-خبر', $viewer, '2026-11-01 09:00:00');
        $this->log('tags', 'ب-برچسب', $other, '2026-11-02 09:00:00');
        $this->log('news', 'ج-دیرتر', $other, '2026-11-05 09:00:00');
        $this->actingAs($viewer, 'admin');

        Livewire::test(ListActivityLogs::class)
            ->filterTable('causer', ['causer_id' => $other->id])
            ->assertSee('ب-برچسب')->assertSee('ج-دیرتر')->assertDontSee('الف-خبر')
            ->resetTableFilters()
            ->filterTable('log_name', 'tags')
            ->assertSee('ب-برچسب')->assertDontSee('الف-خبر')->assertDontSee('ج-دیرتر')
            ->resetTableFilters()
            ->filterTable('date_range', ['from' => '2026-11-02', 'until' => '2026-11-03'])
            ->assertSee('ب-برچسب')->assertDontSee('الف-خبر')->assertDontSee('ج-دیرتر');
    }

    public function test_log_text_is_escaped(): void
    {
        $user = $this->makePanelUser('super_admin');
        $this->log('news', '<script>alert(1)</script>', $user);
        $this->actingAs($user, 'admin');

        Livewire::test(ListActivityLogs::class)->assertDontSeeHtml('<script>alert(1)</script>');
    }

    public function test_listing_does_not_run_a_query_per_row(): void
    {
        $users = collect(range(1, 3))->map(fn () => $this->makePanelUser('editor'));
        $viewer = $this->makePanelUser('super_admin');
        foreach (range(1, 12) as $i) {
            $this->log('news', "رویداد {$i}", $users[$i % 3]);
        }
        $this->actingAs($viewer, 'admin');

        \DB::enableQueryLog();
        Livewire::test(ListActivityLogs::class)->assertSee('رویداد 1');
        $causerQueries = collect(\DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'from `users`') && str_contains($q['query'], '`id` = ?'))->count();

        $this->assertLessThanOrEqual(3, $causerQueries);
    }
}
