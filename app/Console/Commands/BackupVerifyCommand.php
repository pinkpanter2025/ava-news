<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupCatalog;
use App\Services\Backup\BackupVerifier;
use Illuminate\Console\Command;

/** بررسی سلامت یک پشتیبان (یا همه): باز شدن zip، فهرست، حجم و هش SHA-256 همه‌ی فایل‌ها */
class BackupVerifyCommand extends Command
{
    protected $signature = 'ava:backup-verify {name? : نام پشتیبان؛ خالی = همه} {--quick : فقط وجود و حجم، بدون هش}';

    protected $description = 'Verify the integrity of one or all backups (manifest, sizes and SHA-256 hashes)';

    public function handle(BackupCatalog $catalog, BackupVerifier $verifier): int
    {
        $names = $this->argument('name') !== null ? [(string) $this->argument('name')] : $catalog->names();
        $failed = 0;

        foreach ($names as $name) {
            if (! $catalog->exists($name)) {
                $this->error($name.': پیدا نشد');
                $failed++;

                continue;
            }

            $result = $verifier->verify($name, ! $this->option('quick'));
            $this->line($name.': '.$result['status'].' ('.$result['files'].' فایل)');
            foreach ($result['problems'] as $problem) {
                $this->warn('  - '.$problem);
            }
            $result['status'] === BackupCatalog::DAMAGED && $failed++;
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
