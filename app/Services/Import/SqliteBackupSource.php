<?php

namespace App\Services\Import;

use Generator;
use PDO;
use RuntimeException;

/**
 * خواندن فایل بکاپ sqlite3، فقط‌خواندنی و روی یک کپی.
 *
 * چرا کپی: خود فایل بکاپ هرگز باز نمی‌شود (SQLite هنگام باز کردن ممکن است فایل journal بسازد)؛ کپی موقت بعد از کار
 * پاک می‌شود. روی کپی هم PRAGMA query_only روشن است، پس حتی خطای برنامه چیزی را عوض نمی‌کند.
 */
final class SqliteBackupSource
{
    private const MAGIC = "SQLite format 3\0";

    private function __construct(private readonly PDO $pdo, private readonly string $copy, public readonly string $hash, public readonly string $name) {}

    /** @throws RuntimeException */
    public static function open(string $path): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('فایل بکاپ پیدا نشد یا خواندنی نیست.');
        }

        $head = (string) file_get_contents($path, false, null, 0, 16);
        if ($head !== self::MAGIC) {
            throw new RuntimeException('این فایل SQLite نسخه ۳ نیست.');
        }

        $copy = tempnam(sys_get_temp_dir(), 'avaimp');
        if ($copy === false || ! copy($path, $copy)) {
            throw new RuntimeException('ساخت کپی موقت فایل ممکن نشد.');
        }

        $pdo = new PDO('sqlite:'.$copy, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA query_only = ON');

        $source = new self($pdo, $copy, (string) hash_file('sha256', $path), basename($path));

        if (! $source->hasTable('articles')) {
            $source->close();
            throw new RuntimeException('جدول articles در فایل نیست؛ این بکاپ شناخته‌شده نیست.');
        }

        return $source;
    }

    public function hasTable(string $table): bool
    {
        $statement = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $statement->execute([$table]);

        return $statement->fetchColumn() !== false;
    }

    /** @return list<string> */
    public function columns(string $table): array
    {
        if (! $this->hasTable($table)) {
            return [];
        }

        $statement = $this->pdo->query('PRAGMA table_info("'.str_replace('"', '', $table).'")');

        return $statement === false ? [] : array_values(array_map(fn (array $row): string => (string) $row['name'], $statement->fetchAll()));
    }

    public function count(string $table): int
    {
        if (! $this->hasTable($table)) {
            return 0;
        }

        $statement = $this->pdo->query('SELECT COUNT(*) FROM "'.str_replace('"', '', $table).'"');

        return $statement === false ? 0 : (int) $statement->fetchColumn();
    }

    /**
     * @param  array<int, scalar|null>  $params
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(string $sql, array $params = []): Generator
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        while (($row = $statement->fetch()) !== false) {
            yield $row;
        }
    }

    /**
     * @param  array<int, scalar|null>  $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return array_values($statement->fetchAll());
    }

    public function close(): void
    {
        if (is_file($this->copy)) {
            @unlink($this->copy);
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
