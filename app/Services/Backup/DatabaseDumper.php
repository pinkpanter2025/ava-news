<?php

namespace App\Services\Backup;

use RuntimeException;
use Spatie\DbDumper\Databases\MySql;

/**
 * dump کامل دیتابیس (mysqldump) در یک فایل .sql.
 * کلاس جدا تا تست‌ها جایگزینش کنند و به برنامه‌ی mysqldump واقعی نیاز نباشد.
 */
class DatabaseDumper
{
    /** @throws RuntimeException */
    public function dump(string $targetPath): void
    {
        $connection = (array) config('database.connections.'.config('database.default'));
        $dumper = MySql::create()
            ->setDbName((string) $connection['database'])
            ->setUserName((string) $connection['username'])
            ->setPassword((string) ($connection['password'] ?? ''))
            ->setHost((string) $connection['host'])
            ->setPort((int) $connection['port'])
            ->setTimeout(1800)
            ->useSingleTransaction()
            // dump بدون ابرداده‌ی tablespace (به دسترسی PROCESS نیاز ندارد) و با کاراکترست درست فارسی
            ->addExtraOption('--no-tablespaces')
            ->addExtraOption('--default-character-set=utf8mb4');

        $binary = (string) data_get($connection, 'dump.dump_binary_path', '');
        if ($binary !== '') {
            $dumper->setDumpBinaryPath($binary);
        }

        $dumper->dumpToFile($targetPath);

        if (! is_file($targetPath) || filesize($targetPath) === 0) {
            throw new RuntimeException('Database dump is empty.');
        }
    }
}
