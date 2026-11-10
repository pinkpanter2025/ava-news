<?php

namespace App\Services\Import;

/** گزینه‌های یک اجرای ورود (دستور ava:import-sqlite) */
final class ImportOptions
{
    public function __construct(
        public readonly bool $dryRun = false,
        public readonly ?int $limit = null,
        public readonly int $batchSize = 100,
        /** پوشه‌ی uploads بکاپ (مسیرهای /uploads/... داخل آن جست‌وجو می‌شود)؛ null = فایلی در دسترس نیست */
        public readonly ?string $uploadsDir = null,
        /** الگوی آدرس قدیمی خبر برای ریدایرکت ۳۰۱؛ {slug} با نامک منبع جایگزین می‌شود */
        public readonly string $oldPath = '/article/{slug}',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['dry_run' => $this->dryRun, 'limit' => $this->limit, 'batch_size' => $this->batchSize, 'uploads' => $this->uploadsDir !== null, 'old_path' => $this->oldPath];
    }
}
