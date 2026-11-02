<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Content\ContentSanitizer;
use App\Services\News\NewsFormData;
use Illuminate\Support\Facades\Gate;

/**
 * عملیات کتابخانه رسانه: آپلود چندتایی و حذف.
 *
 * چرا جدا از Filament: قواعد (هر فایل جدا پردازش شود، حذف تصویر در حال استفاده ممنوع، فایل هرگز پاک نشود)
 * باید بدون وابستگی به فرم قابل تست و قابل استفاده از هر مسیر دیگر باشد.
 */
class MediaLibrary
{
    /** سقف تعداد فایل در هر بار آپلود */
    public const MAX_FILES_PER_UPLOAD = 10;

    public function __construct(
        private readonly ImageProcessor $processor,
        private readonly ContentSanitizer $sanitizer,
    ) {}

    /**
     * هر فایل جداگانه با همان ImageProcessor امن (نوع واقعی، حجم، پیکسل، حذف EXIF، WebP سه‌اندازه) پردازش می‌شود.
     * فایل ناسالم فقط خودش رد می‌شود و بقیه ذخیره می‌شوند.
     *
     * @param  list<array{name: string, path: string}>  $files  نام نمایشی فایل (برای گزارش خطا) و مسیر فایل موقت؛ لیست است نه آرایه نام‌دار چون دو فایل می‌توانند نام یکسان داشته باشند
     * @return array{uploaded: list<Media>, failed: list<array{name: string, reason: string}>}
     *
     * @throws AdminActionException اگر تعداد فایل از سقف بیشتر باشد
     */
    public function uploadMany(array $files, ?int $uploadedBy): array
    {
        if (count($files) > self::MAX_FILES_PER_UPLOAD) {
            throw new AdminActionException('در هر بار حداکثر '.self::MAX_FILES_PER_UPLOAD.' تصویر می‌توانید آپلود کنید.');
        }

        $result = ['uploaded' => [], 'failed' => []];

        foreach ($files as $file) {
            try {
                $result['uploaded'][] = $this->processor->process($file['path'], $uploadedBy);
            } catch (InvalidImageException $exception) {
                $result['failed'][] = ['name' => $file['name'], 'reason' => $exception->getMessage()];
            }
        }

        return $result;
    }

    /**
     * ویرایش متن جایگزین دوزبانه؛ فقط آپلودکننده یا دبیر به بالا (همان قانون فرم خبر).
     * چرا سمت سرور: تصویر بین خبرها مشترک است و فیلد غیرفعال فرم به‌تنهایی جلوی درخواست دستکاری‌شده را نمی‌گیرد.
     *
     * @param  array<string, mixed>  $alt  کلیدهای fa و en
     *
     * @throws AdminActionException
     */
    public function updateAlt(Media $media, array $alt, User $actor): Media
    {
        if (! NewsFormData::canEditAlt($media, $actor) || ! Gate::forUser($actor)->allows('update', $media)) {
            throw new AdminActionException('فقط آپلودکننده یا دبیر می‌تواند متن جایگزین این تصویر را ویرایش کند.');
        }

        $clean = [];
        foreach (['fa', 'en'] as $locale) {
            $text = is_string($alt[$locale] ?? null) ? trim($this->sanitizer->plainText($alt[$locale])) : '';

            if ($text !== '') {
                $clean[$locale] = mb_substr($text, 0, 255);
            }
        }

        // زبان پاک‌شده باید از مدل هم برداشته شود (setTranslations فقط ادغام می‌کند)
        foreach (array_keys($media->getTranslations('alt')) as $locale) {
            if (! isset($clean[$locale])) {
                $media->forgetTranslation('alt', $locale);
            }
        }
        $media->setTranslations('alt', $clean);
        $media->save();

        return $media;
    }

    /**
     * حذف رکورد رسانه (نه فایل).
     * چرا فایل پاک نمی‌شود: قانون حفظ داده (فایل‌های آپلودی هرگز پاک نمی‌شوند)؛ ممکن است تصویر داخل متن خبری باشد
     * یا در نسخه‌های قدیمی تاریخچه استفاده شده باشد. تصویر در حال استفاده اصلاً حذف نمی‌شود.
     *
     * @throws AdminActionException
     */
    public function delete(Media $media, User $actor): void
    {
        if (! Gate::forUser($actor)->allows('delete', $media)) {
            throw new AdminActionException('شما اجازه حذف این تصویر را ندارید.');
        }

        $reason = $media->deletionBlockReason();
        if ($reason !== null) {
            throw new AdminActionException($reason);
        }

        if (! $media->delete()) {
            throw new AdminActionException('حذف تصویر انجام نشد.');
        }
    }

    /**
     * حذف گروهی؛ هر تصویر جدا بررسی می‌شود و تصویر در حال استفاده بقیه را متوقف نمی‌کند.
     *
     * @param  iterable<Media>  $items
     * @return array{deleted: int, failed: list<array{name: string, reason: string}>}
     */
    public function deleteMany(iterable $items, User $actor): array
    {
        $result = ['deleted' => 0, 'failed' => []];

        foreach ($items as $media) {
            try {
                $this->delete($media, $actor);
                $result['deleted']++;
            } catch (AdminActionException $exception) {
                $result['failed'][] = ['name' => basename($media->path), 'reason' => $exception->getMessage()];
            }
        }

        return $result;
    }
}
