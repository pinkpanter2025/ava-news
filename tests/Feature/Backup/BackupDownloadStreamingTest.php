<?php

namespace Tests\Feature\Backup;

use App\Services\Backup\BackupCatalog;
use App\Services\Backup\DatabaseDumper;
use App\Services\Backup\SiteBackupBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** دانلود پشتیبان مستقیم، هدرهای ضدبافر و ادامه‌ی دانلود با Range */
class BackupDownloadStreamingTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Storage::fake(BackupCatalog::DISK);
        config(['ava-backup.offsite.enabled' => false]);
        $this->mock(DatabaseDumper::class, fn (MockInterface $mock) => $mock->shouldReceive('dump')->andReturnUsing(
            function (string $path): void {
                file_put_contents($path, "-- fake dump\n");
            },
        ));
    }

    private function backup(): string
    {
        return app(SiteBackupBuilder::class)->build('db');
    }

    public function test_download_streams_with_anti_buffer_headers(): void
    {
        $name = $this->backup();
        $part = app(BackupCatalog::class)->find($name)['parts'][0];
        $admin = $this->makePanelUser('super_admin');

        $response = $this->actingAs($admin, 'admin')
            ->get(route('filament.admin.backups.download', ['name' => $name, 'part' => $part]));

        $response->assertOk()
            ->assertHeader('X-Accel-Buffering', 'no')
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('Content-Type', 'application/zip');
        $this->assertInstanceOf(StreamedResponse::class, $response->baseResponse);
    }

    public function test_download_supports_range_requests(): void
    {
        $name = $this->backup();
        $part = app(BackupCatalog::class)->find($name)['parts'][0];
        $size = Storage::disk(BackupCatalog::DISK)->size(BackupCatalog::DIRECTORY.'/'.$part);
        $admin = $this->makePanelUser('super_admin');

        $response = $this->actingAs($admin, 'admin')
            ->withHeaders(['Range' => 'bytes=0-99'])
            ->get(route('filament.admin.backups.download', ['name' => $name, 'part' => $part]));

        $response->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-99/'.$size)
            ->assertHeader('Content-Length', '100');
    }

    public function test_download_rejects_unknown_part_and_guest(): void
    {
        $name = $this->backup();
        $url = route('filament.admin.backups.download', ['name' => $name, 'part' => 'nope.zip']);

        $this->get($url)->assertForbidden();

        $admin = $this->makePanelUser('super_admin');
        $this->actingAs($admin, 'admin')->get($url)->assertNotFound();
    }
}
