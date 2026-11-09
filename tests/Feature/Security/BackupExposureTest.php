<?php

namespace Tests\Feature\Security;

use App\Services\Backup\BackupCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** پشتیبان‌ها هرگز از وب قابل دانلود نیستند؛ فقط مدیر کل از داخل پنل (با تأیید) دانلود می‌کند */
class BackupExposureTest extends TestCase
{
    use RefreshDatabase;

    public function test_backup_disk_lives_outside_the_public_web_root(): void
    {
        $root = str_replace('\\', '/', (string) config('filesystems.disks.'.BackupCatalog::DISK.'.root'));
        $public = str_replace('\\', '/', public_path());
        $publicStorage = str_replace('\\', '/', storage_path('app/public'));

        $this->assertStringStartsNotWith($public, $root);
        $this->assertStringStartsNotWith($publicStorage, $root);
        $this->assertNull(config('filesystems.disks.'.BackupCatalog::DISK.'.url'));
        $this->assertNotSame('public', config('filesystems.disks.'.BackupCatalog::DISK.'.visibility'));
    }

    public function test_guessing_backup_urls_never_downloads_anything(): void
    {
        Storage::fake(BackupCatalog::DISK);
        Storage::disk(BackupCatalog::DISK)->put(BackupCatalog::DIRECTORY.'/2026-11-09-03-00-05.zip', 'zip');

        foreach (['/backups/ava-news/2026-11-09-03-00-05.zip', '/storage/backups/ava-news/2026-11-09-03-00-05.zip', '/storage/../backups/ava-news/2026-11-09-03-00-05.zip', '/ava-news/2026-11-09-03-00-05.zip'] as $url) {
            // ۴۰۴، یا ۴۰۳ مسیر امضاشده‌ی دیسک خصوصی لاراول؛ در هر حال فایل تحویل داده نمی‌شود
            $response = $this->get($url);
            $this->assertContains($response->getStatusCode(), [403, 404], $url);
            $this->assertStringNotContainsString('zip', (string) $response->headers->get('Content-Type'), $url);
        }
    }
}
