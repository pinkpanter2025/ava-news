<?php

namespace App\Jobs;

use App\Services\Backup\BackupVerifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** بررسی دوباره‌ی سلامت یک پشتیبان در صف (خواندن هش همه‌ی فایل‌ها طول می‌کشد) */
class VerifyBackupJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly string $name) {}

    public function handle(BackupVerifier $verifier): void
    {
        $verifier->verify($this->name);
    }
}
