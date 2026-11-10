<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * ساخت یک پشتیبان («کامل»، «فقط دیتابیس» یا «ایمنی») و بررسی سلامتش.
 * کلاس جدا است تا تست‌ها جایگزینش کنند و mysqldump واقعی اجرا نشود.
 */
class BackupExecutor
{
    public function __construct(private readonly SiteBackupBuilder $builder, private readonly BackupCatalog $catalog) {}

    /** @throws RuntimeException اگر پشتیبان ساخته نشود یا بررسی سلامتش ناموفق باشد */
    public function run(string $type = SiteBackupBuilder::TYPE_FULL): void
    {
        $name = $this->builder->build($type);

        $set = $this->catalog->find($name);
        if ($set === null || $set['health'] !== BackupCatalog::HEALTHY) {
            throw new RuntimeException('Backup was created but failed its health check: '.$name);
        }
    }
}
