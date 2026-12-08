<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\BackupManagement;
use App\Services\Backup\BackupCatalog;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupDownloadController
{
    public function __invoke(string $name, ?string $part = null): StreamedResponse
    {
        abort_unless(BackupManagement::canAccess(), 403);

        $catalog = app(BackupCatalog::class);
        $backup = $catalog->find($name);
        abort_if($backup === null, 404);

        $file = $part ?? basename($catalog->diskPath($name));
        abort_unless(
            basename($file) === $file
                && str_ends_with(strtolower($file), '.zip')
                && in_array($file, $backup['parts'], true),
            404,
        );

        $path = BackupCatalog::DIRECTORY.'/'.$file;
        $disk = Storage::disk(BackupCatalog::DISK);
        abort_unless($disk->exists($path), 404);

        activity('backups')
            ->causedBy(Filament::auth()->user())
            ->event('backup_downloaded')
            ->withProperties(['backup' => $name, 'part' => $file])
            ->log('دانلود پشتیبان');

        return $disk->download($path, $file, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
