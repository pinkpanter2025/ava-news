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
        /** الگوی مسیر قدیمی خبر برای ریدایرکت ۳۰۱ ({slug} = نامک منبع)؛ خالی (پیش‌فرض) = ریدایرکتی ساخته نمی‌شود.
         * آدرس واقعی سایت قبلی /?article={شناسه} است که مسیر نیست و با middleware RedirectLegacyArticleUrl ریدایرکت می‌شود. */
        public readonly string $oldPath = '',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['dry_run' => $this->dryRun, 'limit' => $this->limit, 'batch_size' => $this->batchSize, 'uploads' => $this->uploadsDir !== null, 'old_path' => $this->oldPath];
    }
}
