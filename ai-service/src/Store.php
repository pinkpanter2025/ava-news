<?php

declare(strict_types=1);

namespace AvaAi;

use PDO;

/**
 * ذخیره‌ی کارها در SQLite: صف، نتیجه، شناسه‌های یک‌بارمصرف امضا و شمارنده‌ی محدودیت درخواست.
 *
 * چرا SQLite: بدون سرور دیتابیس جدا و یک فایل؛ برای صف کوچک یک سرویس کمکی کافی است. نتیجه تا زمانی می‌ماند که
 * سایت آن را بگیرد و حذف کند (DELETE) یا مهلت نگهداری تمام شود؛ پس متن خبر مدت طولانی روی سرور خارجی نمی‌ماند.
 */
final class Store
{
    private PDO $pdo;

    public function __construct(string $path)
    {
        if ($path !== ':memory:' && ! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        $this->pdo = new PDO('sqlite:'.$path);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS jobs (
            id TEXT PRIMARY KEY, status TEXT NOT NULL, provider TEXT NOT NULL, model TEXT NOT NULL,
            payload TEXT NOT NULL, result TEXT NULL, error TEXT NULL,
            tokens_in INTEGER NOT NULL DEFAULT 0, tokens_out INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS jobs_status_index ON jobs (status, created_at)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS provider_keys (provider TEXT PRIMARY KEY, ciphertext TEXT NOT NULL, last4 TEXT NOT NULL, updated_at INTEGER NOT NULL)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS nonces (signature TEXT PRIMARY KEY, expires_at INTEGER NOT NULL)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS rate (key TEXT NOT NULL, minute INTEGER NOT NULL, hits INTEGER NOT NULL, PRIMARY KEY (key, minute))');
    }

    /** @param array<string, mixed> $payload */
    public function create(string $provider, string $model, array $payload): string
    {
        $id = bin2hex(random_bytes(16));
        $now = time();
        $statement = $this->pdo->prepare('INSERT INTO jobs (id, status, provider, model, payload, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $statement->execute([$id, 'queued', $provider, $model, json_encode($payload, JSON_UNESCAPED_UNICODE), $now, $now]);

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM jobs WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * قدیمی‌ترین کار منتظر را اتمی برمی‌دارد و «در حال انجام» می‌کند (چند worker هم‌زمان یک کار را برنمی‌دارند).
     *
     * @return array<string, mixed>|null
     */
    public function claim(): ?array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        $statement = $this->pdo->prepare("SELECT * FROM jobs WHERE status = 'queued' ORDER BY created_at, id LIMIT 1");
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (! is_array($row)) {
            $this->pdo->exec('COMMIT');

            return null;
        }

        $this->pdo->prepare("UPDATE jobs SET status = 'running', updated_at = ? WHERE id = ?")->execute([time(), $row['id']]);
        $this->pdo->exec('COMMIT');
        $row['status'] = 'running';

        return $row;
    }

    /** @param array<string, mixed> $result */
    public function complete(string $id, array $result, int $tokensIn, int $tokensOut): void
    {
        $this->pdo->prepare("UPDATE jobs SET status = 'done', result = ?, tokens_in = ?, tokens_out = ?, updated_at = ? WHERE id = ?")
            ->execute([json_encode($result, JSON_UNESCAPED_UNICODE), $tokensIn, $tokensOut, time(), $id]);
    }

    public function fail(string $id, string $error, int $tokensIn = 0, int $tokensOut = 0): void
    {
        $this->pdo->prepare("UPDATE jobs SET status = 'failed', error = ?, tokens_in = ?, tokens_out = ?, updated_at = ? WHERE id = ?")
            ->execute([mb_substr($error, 0, 500), $tokensIn, $tokensOut, time(), $id]);
    }

    public function delete(string $id): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM jobs WHERE id = ?');
        $statement->execute([$id]);

        return $statement->rowCount() > 0;
    }

    /** کارهای تمام‌شده‌ی قدیمی و گیرکرده‌ی «در حال انجام» (worker مرده) پاک یا دوباره‌صف می‌شوند */
    public function maintain(int $retentionSeconds, int $stuckSeconds): void
    {
        $now = time();
        $this->pdo->prepare("DELETE FROM jobs WHERE status IN ('done','failed') AND updated_at < ?")->execute([$now - $retentionSeconds]);
        $this->pdo->prepare("UPDATE jobs SET status = 'queued', updated_at = ? WHERE status = 'running' AND updated_at < ?")->execute([$now, $now - $stuckSeconds]);
        $this->pdo->prepare('DELETE FROM nonces WHERE expires_at < ?')->execute([$now]);
        $this->pdo->prepare('DELETE FROM rate WHERE minute < ?')->execute([intdiv($now, 60) - 5]);
    }

    /** کلید رمزنگاری‌شده‌ی ارائه‌دهنده (base64) و ۴ نویسه‌ی آخر کلید اصلی برای نمایش وضعیت */
    public function keyPut(string $provider, string $ciphertext, string $last4): void
    {
        $this->pdo->prepare('INSERT INTO provider_keys (provider, ciphertext, last4, updated_at) VALUES (?, ?, ?, ?) ON CONFLICT(provider) DO UPDATE SET ciphertext = excluded.ciphertext, last4 = excluded.last4, updated_at = excluded.updated_at')
            ->execute([$provider, $ciphertext, $last4, time()]);
    }

    /** @return array{ciphertext: string, last4: string}|null */
    public function keyGet(string $provider): ?array
    {
        $statement = $this->pdo->prepare('SELECT ciphertext, last4 FROM provider_keys WHERE provider = ?');
        $statement->execute([$provider]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ['ciphertext' => (string) $row['ciphertext'], 'last4' => (string) $row['last4']] : null;
    }

    /** @return list<string> نام ارائه‌دهنده‌هایی که کلیدی برایشان ذخیره شده */
    public function keyProviders(): array
    {
        $rows = $this->pdo->query('SELECT provider FROM provider_keys ORDER BY provider');

        return $rows === false ? [] : array_values(array_map('strval', $rows->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function keyDelete(string $provider): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM provider_keys WHERE provider = ?');
        $statement->execute([$provider]);

        return $statement->rowCount() > 0;
    }

    /** امضا فقط یک بار؛ false یعنی قبلاً دیده شده (تکرار) */
    public function consumeNonce(string $nonce, int $ttlSeconds): bool
    {
        $this->pdo->prepare('DELETE FROM nonces WHERE expires_at < ?')->execute([time()]);

        try {
            $this->pdo->prepare('INSERT INTO nonces (signature, expires_at) VALUES (?, ?)')->execute([$nonce, time() + $ttlSeconds]);
        } catch (\PDOException) {
            return false;
        }

        return true;
    }

    /** شمارش یک درخواست در دقیقه‌ی جاری؛ تعداد بعد از شمارش را برمی‌گرداند */
    public function hit(string $key): int
    {
        $minute = intdiv(time(), 60);
        $this->pdo->prepare('INSERT INTO rate (key, minute, hits) VALUES (?, ?, 1) ON CONFLICT(key, minute) DO UPDATE SET hits = hits + 1')->execute([$key, $minute]);
        $statement = $this->pdo->prepare('SELECT hits FROM rate WHERE key = ? AND minute = ?');
        $statement->execute([$key, $minute]);

        return (int) $statement->fetchColumn();
    }
}
