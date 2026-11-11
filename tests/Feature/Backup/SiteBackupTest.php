<?php

namespace Tests\Feature\Backup;

use App\Jobs\RegenerateMediaImagesJob;
use App\Models\Media;
use App\Models\News;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupIngest;
use App\Services\Backup\BackupRetention;
use App\Services\Backup\BackupSchedule;
use App\Services\Backup\BackupVerifier;
use App\Services\Backup\DatabaseDumper;
use App\Services\Backup\DatabaseRestorer;
use App\Services\Backup\OffsiteCopier;
use App\Services\Backup\PostRestoreTasks;
use App\Services\Backup\SiteBackupBuilder;
use App\Services\Backup\SiteRestorer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;
use ZipArchive;

/**
 * پشتیبان کامل و فقط دیتابیس با فهرست، بررسی سلامت، تکه‌تکه شدن، بازگردانی فایل‌ها، نگهداری و کپی بیرونی.
 * mysqldump و mysql واقعی اجرا نمی‌شوند (جایگزین می‌شوند)؛ بقیه‌ی منطق، zip و هش فایل‌ها واقعی است.
 * آزمایش واقعی روی دیتابیس و پوشه‌ی جدا جداگانه انجام شده است (docs/backup-restore.md).
 */
class SiteBackupTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private string $sandbox;

    /** @var list<string> مسیر تکه‌هایی که fake restorer گرفت */
    private array $restoredDumps = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Storage::fake(BackupCatalog::DISK);
        $this->sandbox = sys_get_temp_dir().DIRECTORY_SEPARATOR.'avabk-'.bin2hex(random_bytes(4));

        $this->writeFile('src/public/media/2026/11/a.webp', str_repeat('A', 1500));
        $this->writeFile('src/public/media/2026/11/a-640.webp', str_repeat('B', 900));
        $this->writeFile('src/public/branding/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $this->writeFile('src/public/media/video/clip.mp4', random_bytes(3000));
        $this->writeFile('src/private/imports/news.xlsx', 'PK-fake-import');
        $this->writeFile('src/public/.gitignore', '*');

        config([
            'ava-backup.sources' => ['public' => $this->sandbox.'/src/public', 'private/imports' => $this->sandbox.'/src/private/imports'],
            'ava-backup.restore_root' => $this->sandbox.'/restore',
            'ava-backup.chunk_mb' => 500,
            'ava-backup.offsite.enabled' => false,
        ]);

        $this->mock(DatabaseDumper::class, fn (MockInterface $mock) => $mock->shouldReceive('dump')->andReturnUsing(function (string $path): void {
            file_put_contents($path, "-- fake dump\nCREATE TABLE `news` (id int);\n-- Dump completed\n");
        }));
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

    private function build(string $type = 'full'): string
    {
        return app(SiteBackupBuilder::class)->build($type);
    }

    /** restorer و کارهای بعد از بازگردانی جایگزین؛ فقط ثبت می‌کنند */
    private function fakeRestoreEnvironment(): void
    {
        $this->mock(DatabaseRestorer::class, function (MockInterface $mock): void {
            $mock->shouldReceive('restore')->andReturnUsing(function (string $path): void {
                $this->restoredDumps[] = basename($path);
            });
        });
        $this->mock(PostRestoreTasks::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->andReturn(['storage_link' => 'ok', 'cache' => 'ok', 'search_index' => 'ok', 'sitemap' => 'ok']);
            $mock->shouldReceive('queueMissingImageVersions')->andReturn(2);
        });
    }

    // ---- ساخت و فهرست ----

    public function test_full_backup_has_manifest_with_path_size_and_hash_of_every_file_and_is_healthy(): void
    {
        $name = $this->build('full');

        $set = app(BackupCatalog::class)->find($name);
        $this->assertSame('full', $set['type']);
        $this->assertSame(BackupCatalog::HEALTHY, $set['health']);
        $this->assertSame(1, count($set['parts']));

        $manifest = app(BackupCatalog::class)->manifest($name);
        $paths = array_column($manifest['files'], 'path');
        // همه‌ی رسانه‌ها (اصل، نسخه‌ها، ویدیو)، برند و فایل‌های ورودی؛ .gitignore نه
        $this->assertEqualsCanonicalizing([
            'public/branding/logo.svg', 'public/media/2026/11/a-640.webp', 'public/media/2026/11/a.webp', 'public/media/video/clip.mp4', 'private/imports/news.xlsx',
        ], $paths);
        foreach ($manifest['files'] as $file) {
            $abs = $this->sandbox.'/src/'.$file['path'];
            $this->assertSame(filesize($abs), $file['size']);
            $this->assertSame(hash_file('sha256', $abs), $file['sha256']);
        }
        $this->assertSame(5, $manifest['counts']['files']);
        $this->assertSame(hash('sha256', "-- fake dump\nCREATE TABLE `news` (id int);\n-- Dump completed\n"), $manifest['database']['sha256']);
        $this->assertArrayHasKey('news', $manifest['database']['tables']);

        // فهرست داخل zip هم هست (یک فایل به‌تنهایی قابل بازگردانی است) و dump در همان مسیر الگوی قدیمی
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->path($set['parts'][0])));
        $this->assertNotFalse($zip->locateName('manifest.json'));
        $this->assertNotFalse($zip->locateName('db-dumps/database.sql'));
        $this->assertNotFalse($zip->locateName('files/public/media/2026/11/a.webp'));
        $zip->close();
    }

    public function test_database_only_backup_is_light_and_has_no_files(): void
    {
        $name = $this->build('db');

        $set = app(BackupCatalog::class)->find($name);
        $manifest = app(BackupCatalog::class)->manifest($name);
        $this->assertSame('db', $set['type']);
        $this->assertSame([], $manifest['files']);
        $this->assertSame(0, $manifest['counts']['files']);
        $this->assertSame(BackupCatalog::HEALTHY, $set['health']);

        $zip = new ZipArchive;
        $zip->open($this->path($set['parts'][0]));
        $this->assertSame(2, $zip->numFiles); // manifest + dump
        $zip->close();
    }

    public function test_large_backup_is_split_into_chunks_and_all_chunks_are_verified(): void
    {
        config(['ava-backup.chunk_mb' => 0.002]); // ~۲ کیلوبایت

        $name = $this->build('full');
        $set = app(BackupCatalog::class)->find($name);

        $this->assertGreaterThan(1, count($set['parts']));
        $this->assertStringEndsWith('.part01.zip', $set['parts'][0]);
        $this->assertSame(BackupCatalog::HEALTHY, $set['health']);
        $manifest = app(BackupCatalog::class)->manifest($name);
        $this->assertEqualsCanonicalizing(range(1, count($set['parts'])), array_values(array_unique(array_column($manifest['files'], 'part'))) + [1]);
        // مجموع حجم تکه‌ها در فهرست پنل
        $this->assertSame(array_sum(array_map(fn (string $part): int => (int) filesize($this->path($part)), $set['parts'])), $set['size']);
    }

    // ---- سلامت ----

    public function test_corrupted_file_inside_the_zip_is_detected_by_hash(): void
    {
        $name = $this->build('full');
        $part = $this->path(app(BackupCatalog::class)->find($name)['parts'][0]);

        $zip = new ZipArchive;
        $zip->open($part);
        $zip->addFromString('files/public/media/2026/11/a.webp', str_repeat('Z', 1500)); // هم‌حجم ولی محتوای دیگر
        $zip->close();

        $result = app(BackupVerifier::class)->verify($name);

        $this->assertSame(BackupCatalog::DAMAGED, $result['status']);
        $this->assertStringContainsString('هش فایل «public/media/2026/11/a.webp»', $result['problems'][0]);
        $this->assertSame(BackupCatalog::DAMAGED, app(BackupCatalog::class)->find($name)['health']);
        // بررسی سریع (بدون هش) فقط حجم را می‌سنجد
        $this->assertSame(BackupCatalog::HEALTHY, app(BackupVerifier::class)->verify($name, deep: false)['status']);
    }

    public function test_missing_part_or_manifest_makes_the_backup_damaged(): void
    {
        config(['ava-backup.chunk_mb' => 0.002]);
        $name = $this->build('full');
        $catalog = app(BackupCatalog::class);
        $parts = $catalog->find($name)['parts'];

        Storage::disk(BackupCatalog::DISK)->delete(BackupCatalog::DIRECTORY.'/'.end($parts));

        $set = $catalog->find($name);
        $this->assertSame(BackupCatalog::DAMAGED, $set['health']);
        $this->assertStringContainsString('روی دیسک نیست', $set['problems'][0]);
        $this->assertSame(BackupCatalog::DAMAGED, app(BackupVerifier::class)->verify($name)['status']);

        Storage::disk(BackupCatalog::DISK)->delete(BackupCatalog::DIRECTORY.'/'.$name.'.manifest.json');
        $this->assertSame(BackupCatalog::DAMAGED, app(BackupVerifier::class)->verify($name)['status']);
    }

    public function test_failed_dump_leaves_no_half_backup_in_the_list(): void
    {
        $this->mock(DatabaseDumper::class, fn (MockInterface $mock) => $mock->shouldReceive('dump')->andThrow(new RuntimeException('mysqldump failed')));

        try {
            $this->build('full');
            $this->fail('باید خطا می‌داد');
        } catch (RuntimeException) {
            $this->assertSame([], app(BackupCatalog::class)->all());
            $this->assertSame([], Storage::disk(BackupCatalog::DISK)->files(BackupCatalog::DIRECTORY));
        }
    }

    // ---- بازگردانی ----

    public function test_restore_brings_back_database_and_all_files_with_same_paths_and_hashes(): void
    {
        $this->fakeRestoreEnvironment();
        $name = $this->build('full');
        $root = $this->sandbox.'/restore';

        $report = app(SiteRestorer::class)->restore($name);

        $this->assertSame([basename($this->path(app(BackupCatalog::class)->find($name)['parts'][0]))], $this->restoredDumps);
        $this->assertSame(5, $report['files']['restored']);
        $this->assertSame([], $report['files']['failed']);
        foreach (['public/media/2026/11/a.webp', 'public/media/2026/11/a-640.webp', 'public/branding/logo.svg', 'public/media/video/clip.mp4', 'private/imports/news.xlsx'] as $path) {
            $this->assertFileExists($root.'/'.$path);
            $this->assertSame(hash_file('sha256', $this->sandbox.'/src/'.$path), hash_file('sha256', $root.'/'.$path), $path);
        }
        $this->assertSame(2, $report['regeneration_queued']);
        $this->assertSame('ok', $report['post_tasks']['search_index']);
        $this->assertSame(1, $report['files']['restored'] > 0 ? 1 : 0);

        // اجرای دوباره: فایل‌های هم‌هش دوباره نوشته نمی‌شوند؛ فایل اضافه‌ی موجود هرگز پاک نمی‌شود
        file_put_contents($root.'/public/media/extra-user-upload.webp', 'keep me');
        $second = app(SiteRestorer::class)->restore($name);
        $this->assertSame(0, $second['files']['restored']);
        $this->assertSame(5, $second['files']['skipped_same']);
        $this->assertSame('keep me', file_get_contents($root.'/public/media/extra-user-upload.webp'));
    }

    public function test_restore_works_from_multi_part_backup(): void
    {
        $this->fakeRestoreEnvironment();
        config(['ava-backup.chunk_mb' => 0.002]);
        $name = $this->build('full');
        $this->assertGreaterThan(1, count(app(BackupCatalog::class)->find($name)['parts']));

        $report = app(SiteRestorer::class)->restore($name);

        $this->assertSame(5, $report['files']['restored']);
        $this->assertSame(hash_file('sha256', $this->sandbox.'/src/public/media/video/clip.mp4'), hash_file('sha256', $this->sandbox.'/restore/public/media/video/clip.mp4'));
    }

    public function test_damaged_backup_is_refused_before_anything_is_touched(): void
    {
        $this->fakeRestoreEnvironment();
        $name = $this->build('full');
        $zip = new ZipArchive;
        $zip->open($this->path(app(BackupCatalog::class)->find($name)['parts'][0]));
        $zip->addFromString('files/public/branding/logo.svg', 'tampered-content-here-........');
        $zip->close();

        try {
            app(SiteRestorer::class)->restore($name);
            $this->fail('باید رد می‌شد');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('پشتیبان خراب است', $exception->getMessage());
        }

        $this->assertSame([], $this->restoredDumps);
        $this->assertDirectoryDoesNotExist($this->sandbox.'/restore');
    }

    public function test_unsafe_manifest_paths_are_never_written_outside_the_root(): void
    {
        $this->fakeRestoreEnvironment();
        $name = $this->build('full');
        $catalog = app(BackupCatalog::class);
        $partPath = $this->path($catalog->find($name)['parts'][0]);

        // پشتیبان جعلی: مسیر خارج از ریشه هم در zip هست و هم در فهرست (هش و حجم درست) تا سلامت‌سنجی رد نکند
        $evil = 'evil';
        $manifest = $catalog->manifest($name);
        $manifest['files'][] = ['path' => 'public/../../'.$evil.'.txt', 'size' => 4, 'sha256' => hash('sha256', 'evil'), 'part' => 1];
        $json = (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $zip = new ZipArchive;
        $zip->open($partPath);
        $zip->addFromString('files/public/../../'.$evil.'.txt', 'evil');
        $zip->addFromString('manifest.json', $json);
        $zip->close();
        Storage::disk(BackupCatalog::DISK)->put(BackupCatalog::DIRECTORY.'/'.$name.'.manifest.json', $json);

        $report = app(SiteRestorer::class)->restore($name);

        $this->assertCount(1, $report['files']['failed']);
        $this->assertStringContainsString('مسیر مجاز نیست', $report['files']['failed'][0]);
        $this->assertFileDoesNotExist($this->sandbox.'/'.$evil.'.txt');
        $this->assertFileDoesNotExist(dirname($this->sandbox).'/'.$evil.'.txt');
        $this->assertSame(5, $report['files']['restored']);
    }

    public function test_report_counts_news_and_media_and_lists_news_whose_image_file_is_missing(): void
    {
        $this->fakeRestoreEnvironment();
        $author = $this->makePanelUser('editor');
        $okMedia = Media::query()->create(['path' => 'media/2026/11/a.webp', 'disk' => 'public', 'mime' => 'image/webp', 'size' => 1500, 'width' => 10, 'height' => 10, 'sizes' => ['large' => ['path' => 'media/2026/11/a.webp', 'width' => 10, 'height' => 10]], 'uploaded_by' => $author->id]);
        $lostMedia = Media::query()->create(['path' => 'media/2026/11/lost.webp', 'disk' => 'public', 'mime' => 'image/webp', 'size' => 10, 'width' => 10, 'height' => 10, 'sizes' => ['large' => ['path' => 'media/2026/11/lost.webp', 'width' => 10, 'height' => 10]], 'uploaded_by' => $author->id]);
        $withImage = $this->makeNews($author, overrides: ['featured_media_id' => $okMedia->id]);
        $lostImage = $this->makeNews($author, overrides: ['featured_media_id' => $lostMedia->id]);
        $noImage = $this->makeNews($author, withImage: false);
        $name = $this->build('full');

        $report = app(SiteRestorer::class)->restore($name);

        $this->assertSame(News::query()->withTrashed()->count(), $report['news']);
        $this->assertSame(Media::query()->count(), $report['media']);
        $this->assertSame(1, $report['missing_news_images']['count']);
        $this->assertSame([$lostImage->id], $report['missing_news_images']['ids']);
        $this->assertNotContains($withImage->id, $report['missing_news_images']['ids']);
        $this->assertNotContains($noImage->id, $report['missing_news_images']['ids']);
    }

    public function test_missing_webp_versions_are_queued_for_regeneration_from_the_original(): void
    {
        Queue::fake();
        $root = $this->sandbox.'/restore/public';
        File::ensureDirectoryExists($root.'/media/2026/11');
        file_put_contents($root.'/media/2026/11/orig.webp', 'original');
        file_put_contents($root.'/media/2026/11/full.webp', 'full');
        file_put_contents($root.'/media/2026/11/full-640.webp', 'full');
        $partial = Media::query()->create(['path' => 'media/2026/11/lost-1280.webp', 'disk' => 'public', 'mime' => 'image/webp', 'size' => 1, 'sizes' => ['original' => ['path' => 'media/2026/11/orig.webp', 'width' => 1, 'height' => 1], 'large' => ['path' => 'media/2026/11/lost-1280.webp', 'width' => 1, 'height' => 1]]]);
        Media::query()->create(['path' => 'media/2026/11/full.webp', 'disk' => 'public', 'mime' => 'image/webp', 'size' => 1, 'sizes' => ['large' => ['path' => 'media/2026/11/full.webp', 'width' => 1, 'height' => 1], 'm' => ['path' => 'media/2026/11/full-640.webp', 'width' => 1, 'height' => 1]]]);
        Media::query()->create(['path' => 'media/2026/11/gone.webp', 'disk' => 'public', 'mime' => 'image/webp', 'size' => 1, 'sizes' => ['large' => ['path' => 'media/2026/11/gone.webp', 'width' => 1, 'height' => 1]]]);

        $queued = app(PostRestoreTasks::class)->queueMissingImageVersions($root);

        // فقط رسانه‌ای که اصلش هست ولی نسخه‌اش نیست؛ کامل و بی‌منبع صف نمی‌شود
        $this->assertSame(1, $queued);
        Queue::assertPushed(RegenerateMediaImagesJob::class, fn (RegenerateMediaImagesJob $job): bool => $job->mediaId === $partial->id);
        Queue::assertPushed(RegenerateMediaImagesJob::class, 1);
    }

    // ---- ثبت فایل بیرونی (سرور جدید) ----

    public function test_external_backup_file_can_be_registered_and_restored_on_a_new_server(): void
    {
        $this->fakeRestoreEnvironment();
        config(['ava-backup.chunk_mb' => 0.002]);
        $name = $this->build('full');
        $catalog = app(BackupCatalog::class);

        // کپی خارج از فهرست (مثل انتقال به سرور جدید) و خالی کردن فهرست فعلی
        $external = $this->sandbox.'/external';
        File::ensureDirectoryExists($external);
        foreach ($catalog->find($name)['parts'] as $part) {
            copy($this->path($part), $external.'/'.$part);
        }
        $first = $external.'/'.$catalog->find($name)['parts'][0];
        foreach (Storage::disk(BackupCatalog::DISK)->files(BackupCatalog::DIRECTORY) as $file) {
            Storage::disk(BackupCatalog::DISK)->delete($file);
        }
        $this->assertFalse($catalog->exists($name));

        $this->artisan('ava:restore-site', ['path' => $first, '--force' => true, '--no-migrate' => true])
            ->expectsOutputToContain('گزارش بازگردانی')
            ->assertSuccessful();

        $this->assertTrue($catalog->exists($name));
        $this->assertFileExists($this->sandbox.'/restore/public/media/video/clip.mp4');
        $this->assertSame($name, app(BackupIngest::class)->register($first));
    }

    public function test_registering_a_zip_without_manifest_is_refused(): void
    {
        $zip = new ZipArchive;
        $file = $this->sandbox.'/plain.zip';
        File::ensureDirectoryExists($this->sandbox);
        $zip->open($file, ZipArchive::CREATE);
        $zip->addFromString('db-dumps/database.sql', 'x');
        $zip->close();

        $this->artisan('ava:restore-site', ['path' => $file, '--force' => true])->assertFailed();
        $this->artisan('ava:restore-site', ['path' => $this->sandbox.'/missing.zip', '--force' => true])->assertFailed();
    }

    // ---- نگهداری ----

    public function test_retention_keeps_newest_of_each_type_and_never_touches_legacy_or_the_last_one(): void
    {
        config(['ava-backup.keep_daily' => 2, 'ava-backup.keep_weekly' => 1, 'ava-backup.keep_safety' => 0]);
        $disk = Storage::disk(BackupCatalog::DISK);
        $make = function (string $type, string $stamp) use ($disk): string {
            $name = "ava-news-{$type}-{$stamp}";
            $disk->put(BackupCatalog::DIRECTORY."/{$name}.zip", 'zip');
            $disk->put(BackupCatalog::DIRECTORY."/{$name}.manifest.json", '{}');
            $disk->put(BackupCatalog::DIRECTORY."/{$name}.meta.json", json_encode(['name' => $name, 'type' => $type, 'created_at' => substr($stamp, 0, 10).'T'.str_replace('-', ':', substr($stamp, 11)).'+00:00', 'parts' => ["{$name}.zip"], 'counts' => []]));

            return $name;
        };
        $db = [$make('db', '2026-11-01-03-00-00'), $make('db', '2026-11-02-03-00-00'), $make('db', '2026-11-03-03-00-00'), $make('db', '2026-11-04-03-00-00')];
        $full = [$make('full', '2026-10-23-02-30-00'), $make('full', '2026-10-30-02-30-00')];
        $safety = $make('safety', '2026-11-04-10-00-00');
        $disk->put(BackupCatalog::DIRECTORY.'/2025-01-01-03-00-00.zip', 'legacy');

        $this->assertSame([$db[1], $db[0], $full[0]], array_values(array_diff(app(BackupRetention::class)->clean(dryRun: true), [])));
        $this->assertTrue($disk->exists(BackupCatalog::DIRECTORY."/{$db[0]}.zip"), 'dry-run چیزی پاک نمی‌کند');

        $this->artisan('ava:backup-clean')->assertSuccessful();

        $names = app(BackupCatalog::class)->names();
        $this->assertContains($db[3], $names);
        $this->assertContains($db[2], $names);
        $this->assertNotContains($db[1], $names);
        $this->assertNotContains($db[0], $names);
        $this->assertContains($full[1], $names);
        $this->assertNotContains($full[0], $names);
        // از هر نوع دست‌کم یکی می‌ماند (keep_safety=0 هم یکی نگه می‌دارد) و قدیمی دست‌نخورده
        $this->assertContains($safety, $names);
        $this->assertContains('2025-01-01-03-00-00.zip', $names);
        $this->assertFalse($disk->exists(BackupCatalog::DIRECTORY."/{$db[0]}.manifest.json"));
    }

    // ---- کپی بیرونی ----

    public function test_offsite_copy_is_off_by_default_and_copies_every_file_when_enabled_and_never_breaks_the_backup(): void
    {
        // مقصد بیرونی فقط s3 یا ftp است؛ برای تست s3 دیسک جعلی محلی است. تنظیم از جدول settings می‌آید (BackupSchedule)
        Storage::fake('s3');
        $name = $this->build('db');
        $this->assertSame([], Storage::disk('s3')->allFiles());

        app(BackupSchedule::class)->save(['destinations' => ['s3' => ['enabled' => true, 'path' => 'site-backups']]]);
        $this->assertTrue(app(OffsiteCopier::class)->copy($name));
        $copied = array_map('basename', Storage::disk('s3')->allFiles('site-backups'));
        $this->assertEqualsCanonicalizing(["{$name}.zip", "{$name}.manifest.json", "{$name}.meta.json", "{$name}.health.json"], $copied);

        // دیسک بیرونی خراب: false برمی‌گردد و پشتیبان محلی می‌ماند
        app(BackupSchedule::class)->save(['destinations' => ['s3' => ['enabled' => false], 'ftp' => ['enabled' => true, 'path' => 'site-backups']]]);
        $this->assertFalse(app(OffsiteCopier::class)->copy($name));
        $this->assertTrue(app(BackupCatalog::class)->exists($name));
    }

    // ---- فرمان‌ها ----

    public function test_backup_command_builds_full_and_db_and_reports_health(): void
    {
        $this->artisan('ava:backup', ['--type' => 'db'])->expectsOutputToContain('سلامت: healthy')->assertSuccessful();
        $this->artisan('ava:backup')->expectsOutputToContain('پشتیبان ساخته شد')->assertSuccessful();
        $this->artisan('ava:backup', ['--type' => 'nope'])->assertFailed();

        $types = array_column(app(BackupCatalog::class)->all(), 'type');
        sort($types);
        $this->assertSame(['db', 'full'], $types);

        $this->artisan('ava:backup-verify')->assertSuccessful();
        $this->artisan('ava:backup-verify', ['name' => 'missing'])->assertFailed();
    }

    private function path(string $part): string
    {
        return app(BackupCatalog::class)->partPath('x', $part);
    }
}
