<?php

namespace Tests\Feature\Backup;

use App\Filament\Pages\BackupManagement;
use App\Jobs\RunBackupJob;
use App\Jobs\VerifyBackupJob;
use App\Services\AdminActionException;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupVerifier;
use App\Services\Backup\DatabaseDumper;
use App\Services\Backup\DatabaseRestorer;
use App\Services\Backup\PostRestoreTasks;
use App\Services\Backup\RestoreService;
use App\Services\Backup\SiteBackupBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;
use ZipArchive;

/** بازگردانی کامل از راه RestoreService (پشتیبان ایمنی، برگشت در خطا) و صفحه‌ی پنل (نوع، سلامت، تکه‌ها) */
class BackupPanelAndRestoreServiceTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private string $sandbox;

    /** @var list<string> */
    private array $restored = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Storage::fake(BackupCatalog::DISK);
        $this->sandbox = sys_get_temp_dir().DIRECTORY_SEPARATOR.'avabp-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->sandbox.'/src/public/media');
        file_put_contents($this->sandbox.'/src/public/media/a.webp', 'image-bytes');
        config([
            'ava-backup.sources' => ['public' => $this->sandbox.'/src/public'],
            'ava-backup.restore_root' => $this->sandbox.'/restore',
            'ava-backup.chunk_mb' => 500,
        ]);
        $this->mock(DatabaseDumper::class, fn (MockInterface $mock) => $mock->shouldReceive('dump')->andReturnUsing(fn (string $path) => file_put_contents($path, '-- dump')));
        $this->mock(PostRestoreTasks::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->andReturn(['cache' => 'ok']);
            $mock->shouldReceive('queueMissingImageVersions')->andReturn(0);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sandbox);

        parent::tearDown();
    }

    private function failingRestorerOnce(): void
    {
        $calls = 0;
        $this->mock(DatabaseRestorer::class, function (MockInterface $mock) use (&$calls): void {
            $mock->shouldReceive('restore')->andReturnUsing(function (string $path) use (&$calls): void {
                $this->restored[] = basename($path);
                if (++$calls === 1) {
                    throw new RuntimeException('import failed');
                }
            });
        });
    }

    public function test_full_restore_takes_a_safety_backup_first_and_logs_counts(): void
    {
        $this->mock(DatabaseRestorer::class, fn (MockInterface $mock) => $mock->shouldReceive('restore')->andReturnUsing(function (string $path): void {
            $this->restored[] = basename($path);
        }));
        $target = app(SiteBackupBuilder::class)->build('full');
        sleep(1);

        $report = app(RestoreService::class)->restore($target, null);

        $names = app(BackupCatalog::class)->names();
        $safety = collect(app(BackupCatalog::class)->all())->firstWhere('type', 'safety');
        $this->assertNotNull($safety);
        $this->assertCount(2, $names);
        $this->assertSame(1, $report['files']['restored']);
        $this->assertFileExists($this->sandbox.'/restore/public/media/a.webp');
        $this->assertDatabaseHas('activity_log', ['event' => 'restore_succeeded']);
    }

    public function test_failed_full_restore_rolls_back_from_the_safety_backup(): void
    {
        $target = app(SiteBackupBuilder::class)->build('full');
        sleep(1);
        $this->failingRestorerOnce();

        try {
            app(RestoreService::class)->restore($target, null);
            $this->fail('باید خطا می‌داد');
        } catch (AdminActionException $exception) {
            $this->assertStringContainsString('به حالت قبل از شروع برگشت', $exception->getMessage());
        }

        // بار اول backup هدف (خطا)، بار دوم برگشت از backup ایمنی
        $this->assertCount(2, $this->restored);
        $this->assertNotSame($this->restored[0], $this->restored[1]);
        $this->assertDatabaseHas('activity_log', ['event' => 'restore_failed']);
    }

    public function test_damaged_backup_is_rejected_by_the_service_without_any_safety_backup_or_restore(): void
    {
        $this->mock(DatabaseRestorer::class, fn (MockInterface $mock) => $mock->shouldNotReceive('restore'));
        $name = app(SiteBackupBuilder::class)->build('full');
        $zip = new ZipArchive;
        $zip->open(app(BackupCatalog::class)->absolutePath($name));
        $zip->addFromString('files/public/media/a.webp', 'tampered-bytes');
        $zip->close();
        app(BackupVerifier::class)->verify($name);

        $this->expectException(AdminActionException::class);
        $this->expectExceptionMessage('این پشتیبان خراب است');

        try {
            app(RestoreService::class)->restore($name, null);
        } finally {
            $this->assertCount(1, app(BackupCatalog::class)->names());
        }
    }

    public function test_panel_lists_type_health_counts_and_offers_each_part(): void
    {
        config(['ava-backup.chunk_mb' => 0.001]);
        file_put_contents($this->sandbox.'/src/public/media/b.webp', str_repeat('b', 2000));
        $name = app(SiteBackupBuilder::class)->build('full');
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $component = Livewire::test(BackupManagement::class);
        $row = collect($component->instance()->backups())->firstWhere('name', $name);

        $this->assertSame('کامل', $row['type_label']);
        $this->assertSame('سالم', $row['health_label']);
        $this->assertGreaterThan(1, count($row['parts']));
        $this->assertSame(2, $row['files']);
        $component->assertSee('سالم')->assertSee('بازگردانی کامل')->assertSee('دانلود تکه 1')->assertSee('بررسی سلامت');
    }

    public function test_panel_actions_dispatch_typed_backup_verification_and_validate_downloads(): void
    {
        Queue::fake();
        $name = app(SiteBackupBuilder::class)->build('db');
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(BackupManagement::class)
            ->call('backupNow', 'db')
            ->call('backupNow', 'weird')
            ->call('verify', $name)
            ->call('verify', '../../etc/passwd')
            ->assertNotified('این پشتیبان پیدا نشد');

        Queue::assertPushed(RunBackupJob::class, fn (RunBackupJob $job): bool => $job->type === 'db');
        Queue::assertPushed(RunBackupJob::class, fn (RunBackupJob $job): bool => $job->type === 'full');
        Queue::assertPushed(VerifyBackupJob::class, 1);

        $page = new BackupManagement;
        $this->assertNull($page->download($name, '../../.env'));
        $this->assertNotNull($page->download($name));
    }

    public function test_confirmation_text_warns_that_restore_replaces_current_data(): void
    {
        $name = app(SiteBackupBuilder::class)->build('full');
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(BackupManagement::class)
            ->call('startRestore', $name)
            ->assertSee('بازگردانی، داده‌ی فعلی را جایگزین می‌کند')
            ->assertSee('دیتابیس و همه‌ی فایل‌ها');
    }

    public function test_ingest_from_server_path_registers_backup_in_panel_list(): void
    {
        $name = app(SiteBackupBuilder::class)->build('db');
        $catalog = app(BackupCatalog::class);
        $disk = Storage::disk(BackupCatalog::DISK);
        $part = $catalog->find($name)['parts'][0];
        $external = $this->sandbox.'/external';
        File::ensureDirectoryExists($external);
        File::copy($disk->path(BackupCatalog::DIRECTORY.'/'.$part), $external.'/'.$part);

        foreach ($catalog->filesOf($name) as $path) {
            $disk->delete($path);
        }

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(BackupManagement::class)
            ->assertActionExists('ingestPath')
            ->assertActionVisible('ingestPath')
            ->callAction('ingestPath', data: ['path' => $external.'/'.$part])
            ->assertHasNoActionErrors()
            ->assertNotified('پشتیبان ثبت شد');

        $this->assertTrue($catalog->exists($name));
    }

    public function test_ingest_rejects_paths_under_public_directory(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $before = app(BackupCatalog::class)->names();

        Livewire::test(BackupManagement::class)
            ->callAction('ingestPath', data: ['path' => public_path('nope.zip')])
            ->assertNotified();

        $this->assertSame($before, app(BackupCatalog::class)->names());
    }

    public function test_restore_running_flag_is_reflected_in_the_panel(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Cache::put('ava:backup:restore-running', true, now()->addMinutes(5));

        Livewire::test(BackupManagement::class)->assertSee('بازگردانی هم‌اکنون در حال اجراست');

        Cache::forget('ava:backup:restore-running');
        Livewire::test(BackupManagement::class)->assertDontSee('بازگردانی هم‌اکنون در حال اجراست');
    }
}
