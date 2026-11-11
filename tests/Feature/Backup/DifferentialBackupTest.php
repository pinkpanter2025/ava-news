<?php

namespace Tests\Feature\Backup;

use App\Filament\Pages\BackupManagement;
use App\Services\AdminActionException;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupRetention;
use App\Services\Backup\BackupSchedule;
use App\Services\Backup\BackupVerifier;
use App\Services\Backup\DatabaseDumper;
use App\Services\Backup\DatabaseRestorer;
use App\Services\Backup\PostRestoreTasks;
use App\Services\Backup\RestoreService;
use App\Services\Backup\SiteBackupBuilder;
use App\Services\Backup\SiteRestorer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;
use ZipArchive;

/** حالت «فول هفتگی + تغییرات روزانه»: ساخت زنجیره، checksum، تشخیص خرابی، نگهداری زنجیره، بازگردانی «کامل + تغییرات» و زمان‌بندی */
class DifferentialBackupTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private string $sandbox;

    /** @var list<string> */
    private array $restoredDumps = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Storage::fake(BackupCatalog::DISK);
        $this->sandbox = sys_get_temp_dir().DIRECTORY_SEPARATOR.'avadiff-'.bin2hex(random_bytes(4));

        $this->writeFile('src/public/media/a.webp', 'A-original');
        $this->writeFile('src/public/media/b.webp', 'B-original');
        $this->writeFile('src/public/media/c.webp', 'C-original');
        $this->writeFile('src/private/imports/news.xlsx', 'import-original');

        config([
            'ava-backup.sources' => ['public' => $this->sandbox.'/src/public', 'private/imports' => $this->sandbox.'/src/private/imports'],
            'ava-backup.restore_root' => $this->sandbox.'/restore',
            'ava-backup.chunk_mb' => 500,
        ]);

        $this->mock(DatabaseDumper::class, fn (MockInterface $mock) => $mock->shouldReceive('dump')->andReturnUsing(function (string $path): void {
            file_put_contents($path, "-- fake dump\nCREATE TABLE `news` (id int);\n-- Dump completed\n");
        }));
        $this->travelTo(CarbonImmutable::parse('2026-11-14 02:30:00', 'Asia/Tehran')); // شنبه
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sandbox);

        parent::tearDown();
    }

    private function writeFile(string $relative, string $content): void
    {
        $path = $this->sandbox.'/'.$relative;
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $content);
    }

    /** هر ساخت روز بعد (نام پشتیبان تا ثانیه است و روزهای متفاوت تداخل ندارد) */
    private function build(string $type, bool $nextDay = true): string
    {
        $nextDay && $this->travelTo(now()->addDay());

        return app(SiteBackupBuilder::class)->build($type);
    }

    private function catalog(): BackupCatalog
    {
        return app(BackupCatalog::class);
    }

    private function fakeRestoreEnvironment(): void
    {
        $this->mock(DatabaseRestorer::class, function (MockInterface $mock): void {
            $mock->shouldReceive('restore')->andReturnUsing(function (string $path): void {
                $this->restoredDumps[] = basename($path);
            });
        });
        $this->mock(PostRestoreTasks::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->andReturn(['storage_link' => 'ok', 'cache' => 'ok', 'search_index' => 'ok', 'sitemap' => 'ok']);
            $mock->shouldReceive('queueMissingImageVersions')->andReturn(0);
        });
    }

    /** @return array{0: string, 1: string, 2: string} کامل و دو روز تغییرات */
    private function chain(): array
    {
        $full = $this->build('full');

        $this->writeFile('src/public/media/a.webp', 'A-changed-day1');
        $this->writeFile('src/public/media/new1.webp', 'N1');
        $diff1 = $this->build('diff');

        $this->writeFile('src/public/media/b.webp', 'B-changed-day2');
        unlink($this->sandbox.'/src/public/media/c.webp');
        $diff2 = $this->build('diff');

        return [$full, $diff1, $diff2];
    }

    // ---- ساخت ----

    public function test_diff_has_only_new_or_changed_files_against_the_last_full_with_checksums_and_a_complete_compressed_database(): void
    {
        [$full, $diff1, $diff2] = $this->chain();

        $manifest1 = $this->catalog()->manifest($diff1);
        $this->assertSame('diff', $manifest1['type']);
        $this->assertSame($full, $manifest1['base']);
        $this->assertEqualsCanonicalizing(['public/media/a.webp', 'public/media/new1.webp'], array_column($manifest1['files'], 'path'));
        foreach ($manifest1['files'] as $file) {
            $this->assertSame(hash_file('sha256', $this->sandbox.'/src/'.$file['path']), $file['sha256']);
        }
        $this->assertSame(3, $manifest1['unchanged_files']);
        $this->assertSame(5, $manifest1['total_files']);
        $this->assertSame([], $manifest1['deleted']);

        // نسبت به «کامل» (نه تغییرات روز قبل): a و new1 هنوز تغییرکرده‌اند و b تازه تغییر کرده؛ c پاک شده
        $manifest2 = $this->catalog()->manifest($diff2);
        $this->assertSame($full, $manifest2['base']);
        $this->assertEqualsCanonicalizing(['public/media/a.webp', 'public/media/b.webp', 'public/media/new1.webp'], array_column($manifest2['files'], 'path'));
        $this->assertSame(['public/media/c.webp'], $manifest2['deleted']);

        // دیتابیس کامل و فشرده‌ی همان روز در تکه‌ی اول است
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->catalog()->partPath($diff2, $this->catalog()->find($diff2)['parts'][0])));
        $this->assertNotFalse($zip->locateName('db-dumps/database.sql'));
        $this->assertSame(hash('sha256', "-- fake dump\nCREATE TABLE `news` (id int);\n-- Dump completed\n"), $manifest2['database']['sha256']);
        $zip->close();

        $set = $this->catalog()->find($diff2);
        $this->assertSame('diff', $set['type']);
        $this->assertSame($full, $set['base']);
        $this->assertSame(BackupCatalog::HEALTHY, $set['health']);
        // حجم تغییرات بسیار کمتر از کامل است (فقط ۳ فایل از ۵)
        $this->assertLessThan(count($this->catalog()->manifest($full)['files']), count($manifest2['files']));
    }

    public function test_diff_without_any_full_creates_a_full_first_and_chain_starts_from_it(): void
    {
        $name = $this->build('diff');

        $this->assertStringContainsString('-full-', $name);
        $this->assertSame('full', $this->catalog()->find($name)['type']);
        $this->assertNull($this->catalog()->find($name)['base']);
    }

    public function test_diff_never_uses_a_damaged_full_as_its_base(): void
    {
        $full = $this->build('full');
        $this->catalog()->writeHealth($full, BackupCatalog::DAMAGED, ['x']);

        $name = $this->build('diff');

        $this->assertSame('full', $this->catalog()->find($name)['type'], 'کامل خراب پایه نمی‌شود؛ کامل تازه ساخته می‌شود');
    }

    // ---- خرابی با checksum ----

    public function test_tampered_file_inside_a_diff_is_detected_by_checksum(): void
    {
        [, $diff1] = $this->chain();
        $zipPath = $this->catalog()->partPath($diff1, $this->catalog()->find($diff1)['parts'][0]);
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $zip->addFromString('files/public/media/new1.webp', 'tampered');
        $zip->close();

        $health = app(BackupVerifier::class)->verify($diff1);

        $this->assertSame(BackupCatalog::DAMAGED, $health['status']);
        $this->assertNotEmpty($health['problems']);
    }

    public function test_diff_is_damaged_when_its_full_base_is_missing_or_tampered(): void
    {
        [$full, $diff1] = $this->chain();
        $verifier = app(BackupVerifier::class);
        $this->assertSame(BackupCatalog::HEALTHY, $verifier->verify($diff1)['status']);

        // فایل داخل کامل پایه خراب می‌شود
        $baseZip = $this->catalog()->partPath($full, $this->catalog()->find($full)['parts'][0]);
        $zip = new ZipArchive;
        $zip->open($baseZip);
        $zip->addFromString('files/public/media/b.webp', 'tampered-base');
        $zip->close();
        $result = $verifier->verify($diff1);
        $this->assertSame(BackupCatalog::DAMAGED, $result['status']);
        $this->assertStringContainsString('کامل پایه', implode(' ', $result['problems']));

        // کامل پایه کلاً نیست
        foreach ($this->catalog()->filesOf($full) as $path) {
            Storage::disk(BackupCatalog::DISK)->delete($path);
        }
        $missing = $verifier->verify($diff1);
        $this->assertSame(BackupCatalog::DAMAGED, $missing['status']);
        $this->assertStringContainsString('پیدا نشد', implode(' ', $missing['problems']));
    }

    // ---- بازگردانی زنجیره ----

    public function test_restoring_a_diff_restores_the_full_plus_that_diff_with_latest_file_versions_and_the_diff_database(): void
    {
        $this->fakeRestoreEnvironment();
        [, $diff1, $diff2] = $this->chain();
        $root = $this->sandbox.'/restore';

        $report = app(SiteRestorer::class)->restore($diff2);

        // فایل‌ها: نسخه‌ی تغییرات روی کامل (c که بعداً پاک شده در کامل بود پس برمی‌گردد؛ بازگردانی هرگز چیزی پاک نمی‌کند)
        $this->assertSame('A-changed-day1', file_get_contents($root.'/public/media/a.webp'));
        $this->assertSame('B-changed-day2', file_get_contents($root.'/public/media/b.webp'));
        $this->assertSame('N1', file_get_contents($root.'/public/media/new1.webp'));
        $this->assertSame('C-original', file_get_contents($root.'/public/media/c.webp'));
        $this->assertSame('import-original', file_get_contents($root.'/private/imports/news.xlsx'));
        $this->assertSame([], $report['files']['failed']);
        // دیتابیس از همان تغییرات (نه از کامل هفتگی)
        $this->assertSame([basename($this->catalog()->partPath($diff2, $this->catalog()->find($diff2)['parts'][0]))], $this->restoredDumps);

        // روز اول: نسخه‌ی روز اول هر فایل (نه روز دوم)
        File::deleteDirectory($root);
        $this->restoredDumps = [];
        app(SiteRestorer::class)->restore($diff1);
        $this->assertSame('A-changed-day1', file_get_contents($root.'/public/media/a.webp'));
        $this->assertSame('B-original', file_get_contents($root.'/public/media/b.webp'));
    }

    public function test_restoring_a_diff_with_a_damaged_base_changes_nothing(): void
    {
        $this->fakeRestoreEnvironment();
        [$full, , $diff2] = $this->chain();
        $zip = new ZipArchive;
        $zip->open($this->catalog()->partPath($full, $this->catalog()->find($full)['parts'][0]));
        $zip->addFromString('files/public/media/a.webp', 'tampered');
        $zip->close();

        try {
            app(SiteRestorer::class)->restore($diff2);
            $this->fail('باید رد می‌شد');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('خراب', $exception->getMessage());
        }

        $this->assertSame([], $this->restoredDumps);
        $this->assertFileDoesNotExist($this->sandbox.'/restore/public/media/a.webp');
    }

    public function test_panel_restore_of_a_diff_keeps_all_guards_safety_backup_checksum_and_automatic_rollback(): void
    {
        $this->fakeRestoreEnvironment();
        [, , $diff2] = $this->chain();
        $names = fn (): array => array_filter($this->catalog()->names(), fn (string $n): bool => str_contains($n, '-safety-'));

        // مسیر درست: پشتیبان ایمنی ساخته می‌شود و بازگردانی کامل + تغییرات انجام می‌شود
        $this->travelTo(now()->addDay());
        $report = app(RestoreService::class)->restore($diff2, null);
        $this->assertCount(1, $names());
        $this->assertSame([], $report['files']['failed']);
        $this->assertSame('A-changed-day1', file_get_contents($this->sandbox.'/restore/public/media/a.webp'));

        // پایه‌ی خراب: رد می‌شود (بدون هیچ تغییر) و هیچ پشتیبان ایمنی تازه‌ای هم ساخته نمی‌شود چون ابتدا سلامت سنجیده می‌شود
        $this->catalog()->writeHealth($diff2, BackupCatalog::DAMAGED, ['x']);
        $this->expectException(AdminActionException::class);
        app(RestoreService::class)->restore($diff2, null);
    }

    public function test_panel_requires_the_confirm_word_for_restoring_a_diff(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        [, , $diff2] = $this->chain();

        Livewire::test(BackupManagement::class)
            ->call('startRestore', $diff2)
            ->set('confirmWord', 'اشتباه')
            ->call('confirmRestore')
            ->assertNotified('کلمه‌ی تأیید درست نیست');
    }

    // ---- نگهداری زنجیره ----

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: string} کامل۱ و دو تغییراتش، کامل۲ و یک تغییراتش */
    private function twoChains(): array
    {
        [$full1, $d1, $d2] = $this->chain();
        $full2 = $this->build('full');
        $this->writeFile('src/public/media/new2.webp', 'N2');
        $d3 = $this->build('diff');

        return [$full1, $d1, $d2, $full2, $d3];
    }

    public function test_retention_deletes_whole_chains_together_and_never_a_full_that_kept_diffs_depend_on(): void
    {
        [$full1, $d1, $d2, $full2, $d3] = $this->twoChains();
        $schedule = app(BackupSchedule::class);
        $retention = app(BackupRetention::class);

        // نگهداری ۲ کامل: هیچ چیز پاک نمی‌شود
        $schedule->save(['full' => ['keep_mode' => 'count', 'keep_count' => 2]]);
        $this->assertSame([], $retention->clean(dryRun: true));

        // نگهداری ۱ کامل: کل زنجیره‌ی قدیمی (تغییرات اول، بعد کامل) با هم؛ زنجیره‌ی جدید دست‌نخورده
        $schedule->save(['full' => ['keep_mode' => 'count', 'keep_count' => 1]]);
        $planned = $retention->clean(dryRun: true);
        $this->assertEqualsCanonicalizing([$full1, $d1, $d2], $planned);
        $this->assertSame($full1, end($planned), 'کامل آخر از همه پاک می‌شود تا تغییرات بی‌پایه نماند');
        $this->assertTrue($this->catalog()->exists($d1), 'dry-run چیزی پاک نمی‌کند');

        $retention->clean();
        $this->assertEqualsCanonicalizing([$full2, $d3], array_values(array_filter($this->catalog()->names(), fn (string $n): bool => str_contains($n, '-full-') || str_contains($n, '-diff-'))));
        $this->assertSame(BackupCatalog::HEALTHY, app(BackupVerifier::class)->verify($d3)['status'], 'زنجیره‌ی نگه‌داشته‌شده هنوز بازگردانی‌پذیر است');
    }

    public function test_retention_by_days_keeps_the_newest_chain_and_removes_orphan_diffs(): void
    {
        [, $d1, , $full2, $d3] = $this->twoChains();
        app(BackupSchedule::class)->save(['full' => ['keep_mode' => 'days', 'keep_days' => 1]]);
        $this->travelTo(now()->addDays(30));

        $removed = app(BackupRetention::class)->clean(dryRun: true);

        $this->assertNotContains($full2, $removed, 'جدیدترین کامل همیشه می‌ماند');
        $this->assertNotContains($d3, $removed);
        $this->assertContains($d1, $removed);

        // تغییراتِ بی‌پایه (کامل دستی پاک شده) با پاک‌سازی بعدی می‌رود
        foreach ($this->catalog()->filesOf($full2) as $path) {
            Storage::disk(BackupCatalog::DISK)->delete($path);
        }
        app(BackupSchedule::class)->save(['full' => ['keep_mode' => 'count', 'keep_count' => 5]]);
        $this->assertContains($d3, app(BackupRetention::class)->clean(dryRun: true));
    }

    // ---- فرمان و زمان‌بندی ----

    public function test_artisan_backup_command_accepts_the_diff_type(): void
    {
        $this->artisan('ava:backup', ['--type' => 'full'])->assertSuccessful();
        $this->travelTo(now()->addDay());
        $this->artisan('ava:backup', ['--type' => 'diff'])->assertSuccessful();

        $this->assertContains('diff', array_column($this->catalog()->all(), 'type'));
        $this->artisan('ava:backup', ['--type' => 'bogus'])->assertFailed();
    }

    public function test_diff_runs_only_in_weekly_diff_mode_on_days_other_than_the_full_day(): void
    {
        $schedule = app(BackupSchedule::class);
        $schedule->save(['full' => ['enabled' => true, 'weekdays' => [5], 'time' => '02:30'], 'diff' => ['enabled' => true, 'time' => '03:30']]);
        $friday = CarbonImmutable::parse('2026-11-13 03:30', 'Asia/Tehran');
        $saturday = CarbonImmutable::parse('2026-11-14 03:30', 'Asia/Tehran');

        // حالت ساده: تغییرات هرگز نمی‌آید
        $this->assertFalse($schedule->isDue('diff', $saturday));
        $this->assertNull($schedule->job('diff') === [] ? null : $schedule->nextRun('diff', $friday->startOfDay()) ?? null);

        $schedule->save(['mode' => 'weekly_diff']);
        $this->assertTrue($schedule->isDue('diff', $saturday));
        $this->assertFalse($schedule->isDue('diff', $friday), 'روز فول، تغییرات نمی‌آید');
        $this->assertTrue($schedule->isDue('full', $friday->setTime(2, 30)));
        $this->assertFalse($schedule->isDue('full', $saturday->setTime(2, 30)));
        $this->assertEquals($saturday, $schedule->nextRun('diff', $friday));

        // کامل در این حالت دقیقاً یک روز دارد
        $schedule->save(['full' => ['weekdays' => [2, 4, 6]]]);
        $this->assertCount(1, $schedule->job('full')['weekdays']);
        $this->assertSame('weekly', $schedule->job('full')['frequency']);

        // خاموش‌کردن تغییرات
        $schedule->save(['diff' => ['enabled' => false]]);
        $this->assertFalse($schedule->isDue('diff', $saturday));
        $this->assertNull($schedule->nextRun('diff', $friday));
    }

    public function test_laravel_scheduler_registers_diff_and_reads_the_database(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $e): bool => str_contains((string) $e->command, 'ava:backup --type=diff'));
        $this->assertNotNull($event);

        app(BackupSchedule::class)->save(['mode' => 'weekly_diff', 'full' => ['weekdays' => [5]], 'diff' => ['enabled' => true, 'time' => '03:30']]);
        $this->travelTo(CarbonImmutable::parse('2026-11-15 03:30:10', 'Asia/Tehran'));
        $this->assertTrue($event->filtersPass($this->app));

        app(BackupSchedule::class)->save(['mode' => 'simple']);
        $this->assertFalse($event->filtersPass($this->app));
    }

    // ---- پنل ----

    public function test_panel_mode_switch_is_saved_and_diff_appears_in_status_and_destination_table(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        $page = Livewire::test(BackupManagement::class)->call('showTab', 'schedule');
        $this->assertCount(2, $page->instance()->scheduleStatus());

        // اول حالت عوض می‌شود تا فیلدهای مخصوص آن (روز فول) نمایان شوند
        $page->fillForm(['mode' => 'weekly_diff']);
        $page->fillForm(['full_day' => 6, 'full.time' => '01:15', 'diff.time' => '04:00', 'diff.offsite.s3' => true])
            ->call('saveSchedule')
            ->assertHasNoFormErrors();

        $saved = app(BackupSchedule::class)->all();
        $this->assertSame('weekly_diff', $saved['mode']);
        $this->assertSame([6], $saved['full']['weekdays']);
        $this->assertSame('01:15', $saved['full']['time']);
        $this->assertSame('04:00', $saved['diff']['time']);

        $page = Livewire::test(BackupManagement::class)->call('showTab', 'schedule');
        $labels = array_column($page->instance()->destinationTable(), 'label');
        $this->assertContains('تغییرات روزانه (دیتابیس کامل + رسانه و فایل‌های تغییرکرده)', $labels);
        $this->assertContains('فول هفتگی (دیتابیس + رسانه و فایل‌ها)', $labels);
        $this->assertCount(3, $page->instance()->scheduleStatus());
        $page->call('showTab', 'backups')->assertSee('تغییرات همین حالا');
    }
}
