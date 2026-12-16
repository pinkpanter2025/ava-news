<?php

namespace Tests\Feature\Admin\System;

use App\Filament\Pages\BackupManagement;
use App\Jobs\RestoreDatabaseJob;
use App\Jobs\RunBackupJob;
use App\Services\AdminActionException;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupExecutor;
use App\Services\Backup\DatabaseRestorer;
use App\Services\Backup\RestoreService;
use App\Services\System\CacheMaintenance;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;
use ZipArchive;

/** پشتیبان‌گیری و بازگردانی: دسترسی، فهرست، دانلود، صف، و همه‌ی حفاظت‌های بازگردانی (بدون هیچ بازگردانی واقعی) */
class BackupManagementTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const OLD = '2026-11-01-03-00-00.zip';

    private const SAFETY = '2026-11-03-10-00-00.zip';

    /** @var list<string> ترتیب فراخوانی سرویس‌های جایگزین */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Storage::fake(BackupCatalog::DISK);
        $this->storeBackup(self::OLD, '1990');
    }

    private function storeBackup(string $name, string $content = 'zip'): void
    {
        Storage::disk(BackupCatalog::DISK)->put(BackupCatalog::DIRECTORY.'/'.$name, $content);
    }

    /** اجراکننده‌ی جایگزین: یک پشتیبان ایمنی تازه می‌سازد (یا خطا می‌دهد) */
    private function fakeExecutor(bool $succeeds = true, bool $createsFile = true): void
    {
        $this->mock(BackupExecutor::class, function (MockInterface $mock) use ($succeeds, $createsFile): void {
            $mock->shouldReceive('run')->andReturnUsing(function () use ($succeeds, $createsFile): void {
                $this->calls[] = 'backup';

                if (! $succeeds) {
                    throw new RuntimeException('mysqldump missing');
                }

                $createsFile && $this->storeBackup(self::SAFETY);
            });
        });
    }

    /**
     * @param  list<bool>  $outcomes  نتیجه‌ی هر فراخوانی restore به ترتیب: true موفق، false خطا
     */
    private function fakeRestorer(array $outcomes): void
    {
        $this->mock(DatabaseRestorer::class, function (MockInterface $mock) use ($outcomes): void {
            $mock->shouldReceive('restore')->andReturnUsing(function (string $path) use (&$outcomes): void {
                $this->calls[] = 'restore:'.basename($path);

                if (! array_shift($outcomes)) {
                    throw new RuntimeException('import failed');
                }
            });
        });
        $this->mock(CacheMaintenance::class, fn (MockInterface $mock) => $mock->shouldReceive('clearApplicationCache')->andReturnUsing(function (): void {
            $this->calls[] = 'cache';
        }));
    }

    /** @return array<string, mixed> */
    private function failedRestoreProperties(): array
    {
        return (array) json_decode((string) DB::table('activity_log')->where('event', 'restore_failed')->value('properties'), true);
    }

    // ---- دسترسی و فهرست ----

    public function test_only_super_admin_opens_the_page(): void
    {
        foreach (['super_admin' => true, 'chief_editor' => false, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $response = $this->actingAs($this->makePanelUser($role), 'admin')->get(BackupManagement::getUrl());
            $allowed ? $response->assertOk() : $response->assertForbidden();
        }
    }

    public function test_list_shows_newest_first_with_size_and_jalali_date_and_ignores_other_files(): void
    {
        $this->storeBackup(self::SAFETY, str_repeat('x', 2048));
        $this->storeBackup('notes.txt');
        touch(Storage::disk(BackupCatalog::DISK)->path('ava-news/'.self::OLD), strtotime('2026-11-01 03:00:00'));
        touch(Storage::disk(BackupCatalog::DISK)->path('ava-news/'.self::SAFETY), strtotime('2026-11-03 10:00:00'));
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $rows = Livewire::test(BackupManagement::class)->instance()->backups();

        $this->assertSame([self::SAFETY, self::OLD], array_column($rows, 'name'));
        $this->assertStringContainsString('کیلوبایت', $rows[0]['size']);
        $this->assertMatchesRegularExpression('/^۱۴۰۵\/۰۸\/۱۲ ۱۰:۰۰$/u', $rows[0]['date']);
    }

    public function test_empty_state_message(): void
    {
        Storage::fake(BackupCatalog::DISK);
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(BackupManagement::class)->assertSee('هنوز پشتیبانی ساخته نشده است');
    }

    // ---- پشتیبان همین حالا و زمان‌بندی ----

    public function test_backup_now_is_queued_not_run_inline_and_logged(): void
    {
        Queue::fake();
        $this->mock(BackupExecutor::class, fn (MockInterface $mock) => $mock->shouldReceive('run')->never());
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(BackupManagement::class)->call('backupNow')->assertNotified('پشتیبان‌گیری در صف قرار گرفت');

        Queue::assertPushed(RunBackupJob::class);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'backups', 'event' => 'backup_requested']);
    }

    public function test_backup_job_logs_success_and_failure(): void
    {
        $user = $this->makePanelUser('super_admin');
        $this->fakeExecutor();
        (new RunBackupJob($user->id))->handle(app(BackupExecutor::class));
        $this->assertDatabaseHas('activity_log', ['event' => 'backup_created', 'causer_id' => $user->id]);

        $this->fakeExecutor(succeeds: false);
        (new RunBackupJob($user->id))->handle(app(BackupExecutor::class));
        $this->assertDatabaseHas('activity_log', ['event' => 'backup_failed']);
    }

    public function test_full_weekly_db_daily_and_retention_are_scheduled_at_different_times(): void
    {
        $events = collect(app(Schedule::class)->events());
        $find = fn (string $command) => $events->first(fn ($event) => str_contains((string) $event->command, $command));

        // کامل و دیتابیس هر دقیقه پرسیده می‌شوند و ساعت واقعی از تنظیم پنل می‌آید (BackupScheduleTest)؛ پاک‌سازی ثابت است
        $expected = ['ava:backup --type=full' => '* * * * *', 'ava:backup --type=db' => '* * * * *', 'ava:backup-clean' => '0 4 * * *'];
        foreach ($expected as $command => $expression) {
            $event = $find($command);
            $this->assertNotNull($event, $command);
            $this->assertSame($expression, $event->expression, $command);
            $this->assertTrue($event->withoutOverlapping, $command);
        }
        // spatie backup:run قدیمی دیگر زمان‌بندی نیست
        $this->assertNull($find('backup:run'));
    }

    public function test_backups_go_to_a_private_local_disk_and_media_is_included(): void
    {
        $this->assertSame('private', config('filesystems.disks.backups.visibility'));
        $this->assertNull(config('filesystems.disks.backups.url'));
        // پشتیبان کامل: همه‌ی رسانه‌ها (public) و فایل‌های ورودی؛ هرگز کد، ریشه‌ی پروژه یا خود پشتیبان‌ها
        $sources = array_values((array) config('ava-backup.sources'));
        $this->assertContains(storage_path('app/public'), $sources);
        $this->assertNotContains(base_path(), $sources);
        foreach ($sources as $source) {
            $this->assertStringNotContainsString('backups', (string) $source);
        }
    }

    public function test_temporary_upload_limit_accepts_backup_parts_and_allows_slow_uploads(): void
    {
        $this->assertSame(['required', 'file', 'max:524288'], FileUploadConfiguration::rules());
        $this->assertSame(60, FileUploadConfiguration::maxUploadTime());
        $this->assertSame(512, (int) config('ava-backup.upload_max_mb'));
    }

    // ---- دانلود ----

    public function test_download_streams_a_listed_backup_and_logs(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $response = $this->get(route('filament.admin.backups.download', ['name' => self::OLD]));

        $response->assertOk()->assertDownload(self::OLD)->assertStreamedContent('1990');

        $this->assertDatabaseHas('activity_log', ['log_name' => 'backups', 'event' => 'backup_downloaded']);
    }

    public function test_each_backup_part_downloads_directly_outside_the_livewire_response(): void
    {
        $name = 'ava-news-full-2026-12-08-10-00-00';
        $parts = [$name.'.part01.zip', $name.'.part02.zip'];
        $disk = Storage::disk(BackupCatalog::DISK);
        $disk->put(BackupCatalog::DIRECTORY.'/'.$parts[0], 'first part');
        $disk->put(BackupCatalog::DIRECTORY.'/'.$parts[1], 'second part');
        $disk->put(BackupCatalog::DIRECTORY.'/'.$name.'.meta.json', json_encode([
            'type' => 'full',
            'created_at' => now()->toIso8601String(),
            'parts' => $parts,
        ]));
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $page = Livewire::test(BackupManagement::class);
        foreach ($parts as $index => $part) {
            $url = route('filament.admin.backups.download', ['name' => $name, 'part' => $part]);
            $page->assertSee($url, false);

            $this->get($url)
                ->assertOk()
                ->assertDownload($part)
                ->assertStreamedContent($index === 0 ? 'first part' : 'second part');
        }

        $page->assertDontSee('wire:click="download(', false);
    }

    public function test_direct_backup_download_is_restricted_to_super_admins(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        $this->get(route('filament.admin.backups.download', ['name' => self::OLD]))->assertForbidden();
    }

    public function test_download_refuses_names_that_are_not_listed_backups(): void
    {
        Storage::disk(BackupCatalog::DISK)->put('secret.zip', 'x');
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $this->get(route('filament.admin.backups.download', ['name' => 'secret.zip']))->assertNotFound();

        foreach (['../secret.zip', '../../.env', 'secret.zip', 'nope.zip', '', self::OLD.'/../../secret.zip'] as $name) {
            Livewire::test(BackupManagement::class)->call('download', $name)->assertNotified('این پشتیبان پیدا نشد')->assertNoFileDownloaded();
        }
        $this->assertDatabaseMissing('activity_log', ['event' => 'backup_downloaded']);
    }

    // ---- صفحه‌ی بازگردانی: کلمه‌ی تأیید و صف ----

    public function test_restore_needs_the_exact_confirm_word(): void
    {
        Queue::fake();
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        foreach (['', 'بازگردانی نمی‌کنم', 'restore', 'بازگرداني'] as $typed) {
            Livewire::test(BackupManagement::class)
                ->call('startRestore', self::OLD)
                ->set('confirmWord', $typed)
                ->call('confirmRestore')
                ->assertNotified('کلمه‌ی تأیید درست نیست');
        }
        Queue::assertNothingPushed();

        Livewire::test(BackupManagement::class)
            ->call('startRestore', self::OLD)
            ->set('confirmWord', 'بازگردانی')
            ->call('confirmRestore')
            ->assertNotified('بازگردانی در صف قرار گرفت')
            ->assertSet('restoreTarget', '');

        Queue::assertPushed(RestoreDatabaseJob::class, fn (RestoreDatabaseJob $job) => $job->backupName === self::OLD);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'backups', 'event' => 'restore_requested']);
    }

    public function test_restore_of_an_unlisted_name_is_never_queued_even_if_the_browser_forges_it(): void
    {
        Queue::fake();
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(BackupManagement::class)->call('startRestore', '../../evil.zip')->assertSet('restoreTarget', '');

        Livewire::test(BackupManagement::class)
            ->set('restoreTarget', '../../evil.zip')
            ->set('confirmWord', 'بازگردانی')
            ->call('confirmRestore')
            ->assertNotified('این پشتیبان پیدا نشد');

        Queue::assertNothingPushed();
    }

    // ---- RestoreService ----

    public function test_restore_makes_a_safety_backup_first_then_restores_then_logs(): void
    {
        $user = $this->makePanelUser('super_admin');
        $this->fakeExecutor();
        $this->fakeRestorer([true]);

        app(RestoreService::class)->restore(self::OLD, $user->id);

        $this->assertSame(['backup', 'restore:'.self::OLD, 'cache'], $this->calls);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'backups', 'event' => 'restore_succeeded', 'causer_id' => $user->id]);
        $this->assertStringContainsString(self::SAFETY, (string) json_encode(DB::table('activity_log')->where('event', 'restore_succeeded')->first()));
    }

    public function test_failed_restore_rolls_back_from_the_safety_backup(): void
    {
        $this->fakeExecutor();
        $this->fakeRestorer([false, true]);

        try {
            app(RestoreService::class)->restore(self::OLD, null);
            $this->fail('باید خطا می‌داد');
        } catch (AdminActionException $exception) {
            $this->assertStringContainsString('به حالت قبل', $exception->getMessage());
        }

        $this->assertSame(['backup', 'restore:'.self::OLD, 'restore:'.self::SAFETY], $this->calls);
        $this->assertDatabaseHas('activity_log', ['event' => 'restore_failed']);
        $this->assertTrue($this->failedRestoreProperties()['rolled_back']);
        $this->assertNotContains('cache', $this->calls);
    }

    public function test_failed_rollback_is_reported_honestly_and_points_to_the_safety_backup(): void
    {
        $this->fakeExecutor();
        $this->fakeRestorer([false, false]);

        try {
            app(RestoreService::class)->restore(self::OLD, null);
            $this->fail('باید خطا می‌داد');
        } catch (AdminActionException $exception) {
            $this->assertStringContainsString('موفق نبود', $exception->getMessage());
            $this->assertStringContainsString(self::SAFETY, $exception->getMessage());
        }

        $this->assertFalse($this->failedRestoreProperties()['rolled_back']);
    }

    public function test_if_the_safety_backup_fails_nothing_is_restored(): void
    {
        foreach ([[false, true], [true, false]] as [$succeeds, $createsFile]) {
            $this->calls = [];
            $this->fakeExecutor($succeeds, $createsFile);
            $this->fakeRestorer([true]);

            try {
                app(RestoreService::class)->restore(self::OLD, null);
                $this->fail('باید خطا می‌داد');
            } catch (AdminActionException $exception) {
                $this->assertStringContainsString('چیزی تغییر نکرد', $exception->getMessage());
            }

            $this->assertSame(['backup'], $this->calls);
        }
        $this->assertDatabaseHas('activity_log', ['event' => 'restore_aborted']);
    }

    public function test_unknown_backup_is_rejected_before_anything_runs(): void
    {
        $this->fakeExecutor();
        $this->fakeRestorer([true]);

        foreach (['missing.zip', '../x.zip', '', self::OLD.'.bak'] as $name) {
            try {
                app(RestoreService::class)->restore($name, null);
                $this->fail('باید خطا می‌داد');
            } catch (AdminActionException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([], $this->calls);
        $this->assertDatabaseHas('activity_log', ['event' => 'restore_rejected']);
    }

    public function test_restore_job_swallows_service_errors_so_it_is_not_retried(): void
    {
        $this->fakeExecutor(succeeds: false);
        $this->fakeRestorer([true]);

        (new RestoreDatabaseJob(self::OLD, null))->handle(app(RestoreService::class));

        $this->assertSame(['backup'], $this->calls);
        $this->assertSame(1, (new RestoreDatabaseJob(self::OLD))->tries);
    }

    public function test_confirm_word_check_is_exact(): void
    {
        $this->assertTrue(RestoreService::isConfirmed('بازگردانی'));
        $this->assertTrue(RestoreService::isConfirmed(' بازگردانی '));
        $this->assertFalse(RestoreService::isConfirmed('بازگردانی!'));
        $this->assertFalse(RestoreService::isConfirmed(''));
    }

    // ---- هرگز بازگردانی واقعی روی دیتابیس تست ----

    /** @return array<string, array{0: string}> */
    public static function dumpEntryNames(): array
    {
        return ['linux separator' => ['db-dumps/mysql-ava.sql'], 'windows separator' => ['db-dumps\\mysql-ava.sql']];
    }

    #[DataProvider('dumpEntryNames')]
    public function test_the_dump_is_found_inside_the_zip_with_either_separator(string $entry): void
    {
        $zipPath = storage_path('framework/testing/dump-'.uniqid().'.zip');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('../../evil.sql', 'BAD');
        $zip->addFromString('storage/app/public/other.sql', 'BAD');
        $zip->addFromString($entry, 'SELECT 1;');
        $zip->close();

        $sql = app(DatabaseRestorer::class)->extractDump($zipPath);

        try {
            $this->assertSame('SELECT 1;', file_get_contents($sql));
            $this->assertSame(storage_path('app/backup-temp'), dirname($sql));
        } finally {
            @unlink($sql);
            @unlink($zipPath);
        }
    }

    public function test_a_zip_without_a_dump_is_refused(): void
    {
        $zipPath = storage_path('framework/testing/nodump-'.uniqid().'.zip');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('../../db-dumps/evil.sql', 'BAD');
        $zip->addFromString('readme.txt', 'x');
        $zip->close();

        try {
            $this->expectException(RuntimeException::class);
            app(DatabaseRestorer::class)->extractDump($zipPath);
        } finally {
            @unlink($zipPath);
        }
    }

    public function test_the_real_restorer_refuses_to_touch_the_testing_database(): void
    {
        $zip = Storage::disk(BackupCatalog::DISK)->path('ava-news/'.self::OLD);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('testing');

        app(DatabaseRestorer::class)->restore($zip);
    }

    public function test_the_real_restorer_refuses_any_database_ending_in_testing_even_outside_the_testing_env(): void
    {
        config(['database.connections.'.config('database.default').'.database' => 'ava_news_testing']);
        $this->app['env'] = 'production';

        $this->expectException(RuntimeException::class);

        app(DatabaseRestorer::class)->assertNotTestTarget();
    }

    public function test_other_roles_cannot_use_the_actions(): void
    {
        Queue::fake();
        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');

        Livewire::test(BackupManagement::class)->assertForbidden();
        Queue::assertNothingPushed();
    }
}
