<?php

namespace App\Services\Media;

use App\Models\Media;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * پردازش امن تصویر آپلودی و ساخت رکورد Media.
 *
 * چرا بازسازی کامل با GD (و نه ذخیره فایل اصلی):
 * - رمزگشایی و رمزنگاری دوباره، هر محتوای غیرتصویری یا کد پنهان در فایل را دور می‌ریزد؛
 * - EXIF و هر metadata دیگر (مثل موقعیت جغرافیایی) خودبه‌خود حذف می‌شود؛
 * - خروجی همیشه WebP است و نام فایل تصادفی است (نام اصلی کاربر هرگز استفاده نمی‌شود).
 * فایل اصلی آپلودی نگه داشته نمی‌شود؛ فقط نسخه‌های WebP در storage/public می‌مانند و هرگز پاک نمی‌شوند.
 */
class ImageProcessor
{
    /** حداکثر حجم فایل آپلودی (بایت) */
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** نوع‌های مجاز بر اساس محتوای واقعی فایل، نه پسوند */
    public const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /** عرض هر اندازه (پیکسل)؛ تصویر کوچک‌تر بزرگ نمی‌شود */
    public const SIZES = ['thumb' => 320, 'medium' => 800, 'large' => 1600];

    /** دیسک عمومی ذخیره تصاویر */
    public const DISK = 'public';

    /** کیفیت WebP */
    private const QUALITY = 82;

    /** سقف تعداد پیکسل؛ GD تصویر را کامل در حافظه باز می‌کند و تصویر خیلی بزرگ حافظه سرور را پر می‌کند */
    private const MAX_PIXELS = 16_000_000;

    /**
     * @param  string  $sourcePath  مسیر فایل موقت روی دیسک
     * @param  int|null  $uploadedBy  شناسه کاربر آپلودکننده
     *
     * @throws InvalidImageException
     */
    public function process(string $sourcePath, ?int $uploadedBy = null): Media
    {
        $this->assertSafeSource($sourcePath);

        $image = $this->decode($sourcePath);
        $image = $this->applyExifOrientation($image, $sourcePath);

        $directory = 'media/'.now()->format('Y/m');
        $baseName = Str::random(40);
        $sizes = [];

        foreach (self::SIZES as $sizeName => $targetWidth) {
            $resized = $this->resizeToWidth($image, $targetWidth);
            $path = $directory.'/'.$baseName.($sizeName === 'large' ? '' : '-'.$sizeName).'.webp';

            Storage::disk(self::DISK)->put($path, $this->encodeWebp($resized), 'public');

            $sizes[$sizeName] = [
                'path' => $path,
                'width' => imagesx($resized),
                'height' => imagesy($resized),
            ];
        }

        $main = $sizes['large'];

        return Media::create([
            'path' => $main['path'],
            'disk' => self::DISK,
            'mime' => 'image/webp',
            'size' => Storage::disk(self::DISK)->size($main['path']),
            'width' => $main['width'],
            'height' => $main['height'],
            'sizes' => $sizes,
            'uploaded_by' => $uploadedBy,
        ]);
    }

    /**
     * بررسی حجم، نوع واقعی (با خواندن محتوا) و ابعاد، قبل از رمزگشایی.
     *
     * @throws InvalidImageException
     */
    private function assertSafeSource(string $sourcePath): void
    {
        $bytes = is_file($sourcePath) ? filesize($sourcePath) : false;
        if ($bytes === false || $bytes === 0) {
            throw InvalidImageException::unreadable();
        }
        if ($bytes > self::MAX_BYTES) {
            throw InvalidImageException::tooLarge();
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($sourcePath);
        if (! in_array($mime, self::ALLOWED_MIMES, true)) {
            throw InvalidImageException::unsupportedType();
        }

        $info = @getimagesize($sourcePath);
        if ($info === false) {
            throw InvalidImageException::unreadable();
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw InvalidImageException::tooManyPixels();
        }
    }

    /** @throws InvalidImageException */
    private function decode(string $sourcePath): GdImage
    {
        $contents = file_get_contents($sourcePath);
        // @: فایل خراب فقط هشدار PHP می‌دهد؛ ما خودمان خطای فارسی تمیز برمی‌گردانیم
        $image = $contents === false ? false : @imagecreatefromstring($contents);

        if (! $image instanceof GdImage) {
            throw InvalidImageException::unreadable();
        }

        // تصویر پالتی (PNG با رنگ محدود) برای تغییر اندازه باید رنگ کامل شود
        imagepalettetotruecolor($image);
        // شفافیت PNG/WebP حفظ شود
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    /**
     * عکس دوربین ممکن است با چرخش ذخیره‌شده در EXIF باشد؛ چون EXIF حذف می‌شود،
     * چرخش قبل از حذف روی خود پیکسل‌ها اعمال می‌شود تا تصویر خروجی وارونه نشود.
     */
    private function applyExifOrientation(GdImage $image, string $sourcePath): GdImage
    {
        if (! function_exists('exif_read_data') || (new \finfo(FILEINFO_MIME_TYPE))->file($sourcePath) !== 'image/jpeg') {
            return $image;
        }

        $exif = @exif_read_data($sourcePath);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        if (! $rotated instanceof GdImage) {
            return $image;
        }

        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);

        return $rotated;
    }

    /** تغییر اندازه با حفظ نسبت؛ تصویر کوچک‌تر از هدف بزرگ نمی‌شود */
    private function resizeToWidth(GdImage $image, int $targetWidth): GdImage
    {
        $width = imagesx($image);

        if ($width <= $targetWidth) {
            return $image;
        }

        $resized = imagescale($image, $targetWidth, -1, IMG_BICUBIC);

        if (! $resized instanceof GdImage) {
            return $image;
        }

        imagealphablending($resized, false);
        imagesavealpha($resized, true);

        return $resized;
    }

    private function encodeWebp(GdImage $image): string
    {
        // imagewebp بدون مسیر مستقیم خروجی می‌دهد؛ برای گرفتن بایت‌ها از بافر خروجی استفاده می‌شود
        ob_start();
        imagewebp($image, null, self::QUALITY);

        return (string) ob_get_clean();
    }
}
