<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupRetention;
use Illuminate\Console\Command;

/** نگهداری پشتیبان‌ها: از هر نوع فقط جدیدترین‌ها می‌مانند (مقدارها در config/ava-backup.php و env) */
class BackupCleanCommand extends Command
{
    protected $signature = 'ava:backup-clean {--dry-run : فقط نشان بده چه چیزی پاک می‌شد}';

    protected $description = 'Delete old backups beyond the retention limits (7 daily DB-only and 4 weekly full by default)';

    public function handle(BackupRetention $retention): int
    {
        $deleted = $retention->clean((bool) $this->option('dry-run'));

        foreach ($deleted as $name) {
            $this->line(($this->option('dry-run') ? 'پاک می‌شد: ' : 'پاک شد: ').$name);
        }
        $this->info(count($deleted).' پشتیبان '.($this->option('dry-run') ? 'قابل پاک‌سازی' : 'پاک شد').'.');

        return self::SUCCESS;
    }
}
