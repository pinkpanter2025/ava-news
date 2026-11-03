<?php

namespace App\Services\Backup;

use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * بازگردانی «فقط دیتابیس» از فایل dump داخل یک پشتیبان.
 * این کلاس تنها جاییست که دیتابیس را واقعاً بازنویسی می‌کند؛ در تست‌ها همیشه جایگزین می‌شود،
 * و خودش هم در محیط تست یا روی دیتابیس تست از اجرا سر باز می‌زند.
 */
class DatabaseRestorer
{
    /** فقط فایل dump داخل پوشه‌ی db-dumps از zip خوانده می‌شود (extractTo استفاده نمی‌شود؛ پس zip-slip ممکن نیست؛ نام داخل zip فقط الگو را رد می‌کند و هرگز مسیر خروجی نمی‌شود) */
    private const DUMP_ENTRY_PATTERN = '#^db-dumps[/\\\\][^/\\\\]+\.sql$#';

    /** @throws RuntimeException */
    public function restore(string $zipPath): void
    {
        $this->assertNotTestTarget();

        $sqlPath = $this->extractDump($zipPath);

        try {
            $this->importDump($sqlPath);
        } finally {
            @unlink($sqlPath);
        }
    }

    /** بازگردانی واقعی روی محیط تست یا دیتابیس تست ممنوع است */
    public function assertNotTestTarget(): void
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (app()->environment('testing') || str_ends_with($database, '_testing')) {
            throw new RuntimeException('Refusing to restore into a testing environment or testing database.');
        }
    }

    /** dump را در یک فایل موقت بیرون می‌کشد (نام داخل zip روی ویندوز با \ است و روی لینوکس با /) */
    public function extractDump(string $zipPath): string
    {
        $zip = new ZipArchive;

        if (! is_file($zipPath) || $zip->open($zipPath) !== true) {
            throw new RuntimeException('Backup archive cannot be opened.');
        }

        try {
            $entry = null;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (preg_match(self::DUMP_ENTRY_PATTERN, $name) === 1) {
                    $entry = $name;
                    break;
                }
            }

            $source = $entry === null ? false : $zip->getStream($entry);

            if (! is_resource($source)) {
                throw new RuntimeException('Backup archive has no database dump.');
            }

            $directory = storage_path('app/backup-temp');
            is_dir($directory) || mkdir($directory, 0775, true);

            $target = $directory.DIRECTORY_SEPARATOR.'restore-'.bin2hex(random_bytes(8)).'.sql';
            $handle = fopen($target, 'wb');

            if ($handle === false || stream_copy_to_stream($source, $handle) === false) {
                throw new RuntimeException('Database dump cannot be extracted.');
            }

            fclose($handle);
            fclose($source);

            return $target;
        } finally {
            $zip->close();
        }
    }

    private function importDump(string $sqlPath): void
    {
        $connection = (array) config('database.connections.'.config('database.default'));
        $binary = rtrim((string) data_get($connection, 'dump.dump_binary_path', ''), '/\\');
        $client = ($binary === '' ? '' : $binary.DIRECTORY_SEPARATOR).'mysql'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        $input = fopen($sqlPath, 'rb');

        if ($input === false) {
            throw new RuntimeException('Database dump cannot be read.');
        }

        // رمز دیتابیس با متغیر محیطی به پردازش می‌رسد، نه در خط فرمان (در فهرست پردازش‌ها دیده نشود)
        $process = new Process([
            $client,
            '--host='.$connection['host'],
            '--port='.$connection['port'],
            '--user='.$connection['username'],
            '--default-character-set=utf8mb4',
            (string) $connection['database'],
        ], null, ['MYSQL_PWD' => (string) ($connection['password'] ?? '')], $input, 1800);

        try {
            $process->run();
        } finally {
            fclose($input);
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Database import failed: '.trim($process->getErrorOutput()));
        }
    }
}
