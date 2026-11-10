<?php

namespace App\Services\Import;

/**
 * گزارش شمارشی یک اجرا: برای هر نوع داده، منبع، واردشده، نگاشت‌شده (از قبل بود)، ردشده و دلیل رد.
 * عمداً فقط عدد و برچسب‌های کلی؛ هیچ متن، نام یا داده‌ی شخصی در گزارش نمی‌آید.
 */
final class ImportReport
{
    /** @var array<string, array{source: int, imported: int, matched: int, skipped: int, rejected: int}> */
    private array $counts = [];

    /** @var array<string, array<string, int>> */
    private array $reasons = [];

    /** @var array<string, int> */
    private array $notes = [];

    private function row(string $entity): void
    {
        $this->counts[$entity] ??= ['source' => 0, 'imported' => 0, 'matched' => 0, 'skipped' => 0, 'rejected' => 0];
    }

    public function source(string $entity, int $n = 1): void
    {
        $this->row($entity);
        $this->counts[$entity]['source'] += $n;
    }

    public function imported(string $entity): void
    {
        $this->row($entity);
        $this->counts[$entity]['imported']++;
    }

    public function matched(string $entity): void
    {
        $this->row($entity);
        $this->counts[$entity]['matched']++;
    }

    public function skipped(string $entity, string $reason): void
    {
        $this->row($entity);
        $this->counts[$entity]['skipped']++;
        $this->reasons[$entity][$reason] = ($this->reasons[$entity][$reason] ?? 0) + 1;
    }

    public function rejected(string $entity, string $reason): void
    {
        $this->row($entity);
        $this->counts[$entity]['rejected']++;
        $this->reasons[$entity][$reason] = ($this->reasons[$entity][$reason] ?? 0) + 1;
    }

    /** شمارنده‌ی آزاد (مثلاً «خبر بدون تصویر»، «تصویر بیرونی دانلود نشد») */
    public function note(string $label, int $n = 1): void
    {
        $this->notes[$label] = ($this->notes[$label] ?? 0) + $n;
    }

    /** @return array{counts: array<string, array<string, int>>, reasons: array<string, array<string, int>>, notes: array<string, int>} */
    public function toArray(): array
    {
        return ['counts' => $this->counts, 'reasons' => $this->reasons, 'notes' => $this->notes];
    }

    /** @return array<string, array{source: int, imported: int, matched: int, skipped: int, rejected: int}> */
    public function counts(): array
    {
        return $this->counts;
    }

    /** @return array<string, array<string, int>> */
    public function reasons(): array
    {
        return $this->reasons;
    }

    /** @return array<string, int> */
    public function notes(): array
    {
        return $this->notes;
    }
}
