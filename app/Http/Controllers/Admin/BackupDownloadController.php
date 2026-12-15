<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\BackupManagement;
use App\Services\Backup\BackupDownloader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * مسیر GET مستقل برای دانلود؛ دانلود بزرگ از پاسخ Livewire خارج می‌شود تا در AJAX جمع نشود.
 */
class BackupDownloadController
{
    public function __construct(private readonly BackupDownloader $downloader) {}

    public function __invoke(Request $request, string $name, ?string $part = null): Response
    {
        abort_unless(BackupManagement::canAccess(), 403);

        return $this->downloader->response($request, $name, (string) $part);
    }
}
