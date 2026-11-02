<?php

namespace App\Filament\Support;

use App\Services\Media\EditorImageStorage;
use App\Services\Media\ImageProcessor;
use App\Services\Media\InvalidImageException;
use Filament\Facades\Filament;
use Filament\Forms\Components\RichEditor;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * ویرایشگر متن غنی مشترک (اخبار و صفحات ثابت) با آپلود امن تصویر داخل متن.
 *
 * چرا یک جا: تنظیمات امنیتی تصویر (EXIF، سقف پیکسل، WebP، نام تصادفی، جلوگیری از دستکاری مسیر) نباید برای هر فرم
 * جدا نوشته شود و ممکن است در یکی فراموش شود. پاک‌سازی HTML هنگام ذخیره هم در مدل انجام می‌شود (SanitizesTranslations).
 */
final class ArticleRichEditor
{
    public static function make(string $name): RichEditor
    {
        return RichEditor::make($name)
            ->toolbarButtons([
                ['h2', 'h3'],
                ['bold', 'italic', 'link'],
                ['blockquote', 'bulletList', 'orderedList'],
                ['attachFiles'],
                ['undo', 'redo'],
            ])
            // تصاویر داخل متن هم از ImageProcessor می‌گذرند (EXIF، سقف پیکسل، WebP، نام تصادفی) و در storage/public می‌مانند
            ->fileAttachmentsDisk(ImageProcessor::DISK)
            ->fileAttachmentsVisibility('public')
            ->fileAttachmentsAcceptedFileTypes(ImageProcessor::ALLOWED_MIMES)
            ->fileAttachmentsMaxSize((int) (ImageProcessor::MAX_BYTES / 1024))
            ->saveUploadedFileAttachmentUsing(function (TemporaryUploadedFile $file, RichEditor $component): string {
                try {
                    $userId = Filament::auth()->id();

                    return app(EditorImageStorage::class)->store((string) $file->getRealPath(), $userId === null ? null : (int) $userId);
                } catch (InvalidImageException $exception) {
                    throw ValidationException::withMessages([$component->getStatePath() => $exception->getMessage()]);
                }
            })
            // شناسه تصویر از مرورگر می‌آید؛ فقط فایل‌های ساخته‌شده توسط خودمان پذیرفته می‌شود
            ->preventFileAttachmentPathTampering(true, fn (string $file): bool => app(EditorImageStorage::class)->isKnownPath($file));
    }
}
