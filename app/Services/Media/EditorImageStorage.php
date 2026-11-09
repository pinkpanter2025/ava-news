<?php

namespace App\Services\Media;

use App\Models\Media;

/**
 * ذخیره تصویر داخل متن ویرایشگر از مسیر امن ImageProcessor.
 *
 * چرا ImageProcessor: ذخیره مستقیم فایل آپلودی (روش پیش‌فرض ویرایشگر) فقط نوع و حجم را می‌سنجید و
 * EXIF، سقف پیکسل، تبدیل به WebP و نام تصادفی را نداشت. اینجا تصویر داخل متن دقیقاً مثل تصویر اصلی بازسازی می‌شود.
 * چرا اندازه medium: ستون متن خبر ۸۰۰ پیکسل یا کمتر است و طراحی اول موبایل است؛ نسخه large (۱۶۰۰) فقط حجم صفحه را بالا می‌برد.
 * برای هر تصویر یک رکورد Media (با uploaded_by) هم ساخته می‌شود تا مالکیت و ردیابی داشته باشد؛ هیچ فایلی پاک نمی‌شود.
 */
class EditorImageStorage
{
    /** اندازه‌ای که داخل متن خبر استفاده می‌شود */
    public const BODY_SIZE = 'medium';

    public function __construct(private readonly ImageProcessor $processor) {}

    /**
     * @param  string  $sourcePath  مسیر فایل موقت آپلودشده
     * @return string مسیر فایل روی دیسک عمومی (همان شناسه‌ای که ویرایشگر نگه می‌دارد)
     *
     * @throws InvalidImageException
     */
    public function store(string $sourcePath, ?int $uploadedBy): string
    {
        return $this->processor->process($sourcePath, $uploadedBy)->pathForSize(self::BODY_SIZE);
    }

    /** آیا این مسیر یکی از فایل‌های ساخته‌شده توسط خود ما برای متن (اندازه body) است؟ برای جلوگیری از دستکاری مسیر */
    public function isKnownPath(string $path): bool
    {
        return Media::query()
            ->where('disk', ImageProcessor::DISK)
            ->where(fn ($query) => $query
                ->where('sizes->'.self::BODY_SIZE.'->path', $path)
                // خبرهای قدیمی به فایل medium قبل از تبدیل گروهی اشاره می‌کنند
                ->orWhere('sizes->'.ImageProcessor::LEGACY.'->'.self::BODY_SIZE.'->path', $path))
            ->exists();
    }
}
