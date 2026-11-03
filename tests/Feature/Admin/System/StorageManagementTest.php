<?php

namespace Tests\Feature\Admin\System;

use App\Filament\Pages\StorageManagement;
use App\Services\System\CacheMaintenance;
use App\Services\System\StorageReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** مدیریت فضا: فقط مدیر کل، حجم‌ها، دکمه‌های کش (با جایگزین Artisan) و نبودن هیچ دکمه‌ی حذف */
class StorageManagementTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    public function test_only_super_admin_opens_the_page(): void
    {
        foreach (['super_admin' => true, 'chief_editor' => false, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $response = $this->actingAs($this->makePanelUser($role), 'admin')->get(StorageManagement::getUrl());
            $allowed ? $response->assertOk() : $response->assertForbidden();
        }
    }

    public function test_page_shows_four_sizes_and_has_no_delete_button(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $page = Livewire::test(StorageManagement::class);
        $page->assertSee('رسانه‌ها')->assertSee('پشتیبان‌ها')->assertSee('فایل‌های لاگ')->assertSee('دیتابیس');
        $this->assertCount(4, $page->instance()->rows());

        foreach (['حذف', 'پاک کردن رسانه', 'delete', 'wipe', 'truncate'] as $word) {
            $page->assertDontSee($word);
        }
        // متدهای خود صفحه (نه ارثی) فقط کش و محاسبه‌اند
        foreach ((new \ReflectionClass(StorageManagement::class))->getMethods() as $reflected) {
            if ($reflected->getDeclaringClass()->getName() !== StorageManagement::class) {
                continue;
            }
            $method = $reflected->getName();
            $this->assertDoesNotMatchRegularExpression('/delete|remove|wipe|purge|truncate|destroy/i', $method);
        }
    }

    public function test_directory_size_counts_files_and_tolerates_missing_folders(): void
    {
        $dir = storage_path('framework/testing/size-'.uniqid());
        mkdir($dir.'/sub', 0777, true);
        file_put_contents($dir.'/a.txt', str_repeat('a', 100));
        file_put_contents($dir.'/sub/b.txt', str_repeat('b', 50));

        try {
            $report = app(StorageReport::class);
            $this->assertSame(150, $report->directorySize($dir));
            $this->assertSame(0, $report->directorySize($dir.'/missing'));
        } finally {
            @unlink($dir.'/a.txt');
            @unlink($dir.'/sub/b.txt');
            @rmdir($dir.'/sub');
            @rmdir($dir);
        }
    }

    public function test_human_size_formatting(): void
    {
        $this->assertSame('0 بایت', StorageReport::humanSize(0));
        $this->assertSame('1.0 کیلوبایت', StorageReport::humanSize(1024));
        $this->assertSame('1.5 مگابایت', StorageReport::humanSize((int) (1.5 * 1024 * 1024)));
        $this->assertSame('نامشخص', StorageReport::humanSize(null));
    }

    public function test_database_size_is_a_positive_number(): void
    {
        $this->assertGreaterThan(0, app(StorageReport::class)->databaseSize());
    }

    public function test_cache_buttons_call_the_maintenance_service_and_log(): void
    {
        $this->mock(CacheMaintenance::class, function (MockInterface $mock): void {
            $mock->shouldReceive('clearApplicationCache')->once();
            $mock->shouldReceive('clearViewCache')->once();
            $mock->shouldReceive('rebuild')->once();
        });
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(StorageManagement::class)
            ->call('clearApplicationCache')->assertNotified('کش برنامه پاک شد')
            ->call('clearViewCache')->assertNotified('کش قالب‌ها پاک شد')
            ->call('rebuildCaches')->assertNotified('کش‌ها دوباره ساخته شد');

        $this->assertDatabaseHas('activity_log', ['log_name' => 'system', 'event' => 'clear_cache']);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'system', 'event' => 'rebuild_caches']);
    }

    public function test_a_failing_cache_command_shows_an_error_without_leaking_details(): void
    {
        $this->mock(CacheMaintenance::class, function (MockInterface $mock): void {
            $mock->shouldReceive('clearApplicationCache')->andThrow(new \RuntimeException('secret-path C:\\x'));
        });
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(StorageManagement::class)->call('clearApplicationCache')->assertNotified('انجام نشد')->assertDontSee('secret-path');
        $this->assertDatabaseMissing('activity_log', ['event' => 'clear_cache']);
    }

    public function test_other_roles_cannot_run_the_actions(): void
    {
        $this->mock(CacheMaintenance::class, fn (MockInterface $mock) => $mock->shouldReceive('rebuild')->never());
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');

        Livewire::test(StorageManagement::class)->assertForbidden();
    }
}
