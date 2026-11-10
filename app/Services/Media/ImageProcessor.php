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
 * «اصل تصویر» نگه داشته می‌شود، ولی نه فایل خام آپلودی (که ممکن است GPS در EXIF یا محتوای پنهان داشته باشد):
 * همان پیکسل‌های اصلی با کیفیت بالا و در اندازه‌ی کامل دوباره‌رمزنگاری و با پسوند -original.webp ذخیره می‌شود.
 * نسخه‌ها (۳۲۰، ۶۴۰، ۹۶۰، ۱۲۸۰) از روی همان ساخته می‌شوند و واترمارک فقط روی آن‌هاست؛ اصل همیشه بدون واترمارک است.
 * هیچ فایلی هرگز پاک نمی‌شود.
 */
class ImageProcessor
{
    /** حداکثر حجم فایل آپلودی (بایت) */
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** نوع‌های مجاز بر اساس محتوای واقعی فایل، نه پسوند */
    public const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * عرض هر اندازه (پیکسل)؛ تصویر کوچک‌تر بزرگ نمی‌شود.
     * کلیدهای thumb/medium/large چون در همه‌ی کد قدیمی استفاده شده‌اند ماندند؛ small برای srcset اضافه شد.
     */
    public const SIZES = ['thumb' => 320, 'small' => 640, 'medium' => 960, 'large' => 1280];

    /** کلید اصل تصویر در ستون sizes (در srcset نمی‌آید) */
    public const ORIGINAL = 'original';

    /** کلید نسخه‌های قدیمی (پیش از تبدیل گروهی) که فایلشان هنوز در متن خبرهای قدیمی استفاده می‌شود */
    public const LEGACY = 'legacy';

    /** سقف ضلع تصویر در فرمت WebP */
    private const WEBP_MAX_SIDE = 16383;

    /** دیسک عمومی ذخیره تصاویر */
    public const DISK = 'public';

    /** کیفیت WebP نسخه‌ها و اصل */
    private const QUALITY = 82;

    private const ORIGINAL_QUALITY = 92;

    /** سقف تعداد پیکسل؛ GD تصویر را کامل در حافظه باز می‌کند و تصویر خیلی بزرگ حافظه سرور را پر می‌کند */
    private const MAX_PIXELS = 16_000_000;

    public function __construct(private readonly ImageWatermarker $watermarker) {}

    /**
     * @param  string  $sourcePath  مسیر فایل موقت روی دیسک
     * @param  int|null  $uploadedBy  شناسه کاربر آپلودکننده
     *
     * @throws InvalidImageException
     */
    public function process(string $sourcePath, ?int $uploadedBy = null, int $maxBytes = self::MAX_BYTES): Media
    {
        $this->assertSafeSource($sourcePath, $maxBytes);

        $image = $this->decode($sourcePath);
        $image = $this->applyExifOrientation($image, $sourcePath);

        $directory = 'media/'.now()->format('Y/m');
        $baseName = Str::random(40);

        $sizes = $this->buildVersions($image, $directory, $baseName);
        $sizes[self::ORIGINAL] = $this->storeOriginal($image, $directory, $baseName);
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
     * ساخت دوباره‌ی نسخه‌های یک رسانه‌ی موجود (دستور ava:regenerate-images).
     *
     * منبع: اصل تصویر؛ برای رسانه‌ی قدیمی که اصل ندارد بزرگ‌ترین نسخه‌ی موجود (large قدیمی، ۱۶۰۰ پیکسل) «اصل» می‌شود.
     * چرا فایل قدیمی بازنویسی نمی‌شود: نام نسخه‌های جدید بر اساس عرض است (-640.webp)؛ فایل‌های قدیمی (-medium، -thumb و بدون پسوند)
     * سر جایشان می‌مانند چون متن خبرهای قدیمی به آن‌ها اشاره می‌کند، و در sizes.legacy ثبت می‌شوند.
     */
    public function regenerate(Media $media): bool
    {
        $sizes = $media->sizes ?? [];
        $sourcePath = $sizes[self::ORIGINAL]['path'] ?? $sizes['large']['path'] ?? $media->path;
        $contents = Storage::disk($media->disk)->exists($sourcePath) ? Storage::disk($media->disk)->get($sourcePath) : false;
        $image = is_string($contents) ? @imagecreatefromstring($contents) : false;
        if (! $image instanceof GdImage) {
            return false;
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        $baseName = (string) preg_replace('/(-\d+|-original|-thumb|-medium)?\.webp$/', '', $media->path);
        $versions = $this->buildVersions($image, dirname($baseName), basename($baseName));

        if (! isset($sizes[self::ORIGINAL])) {
            // فایل قدیمی large بدون هیچ تغییری «اصل» می‌شود و نسخه‌های قدیمی برای متن خبرهای قدیمی ثبت می‌مانند
            $versions[self::ORIGINAL] = $sizes['large'] ?? ['path' => $media->path, 'width' => (int) $media->width, 'height' => (int) $media->height];
            $versions[self::LEGACY] = array_intersect_key($sizes, array_flip(['thumb', 'medium', 'large']));
        } else {
            $versions[self::ORIGINAL] = $sizes[self::ORIGINAL];
            if (isset($sizes[self::LEGACY])) {
                $versions[self::LEGACY] = $sizes[self::LEGACY];
            }
        }

        // path/width/height عمداً دست‌نخورده می‌مانند: لوگو، آواتار و تصویر تبلیغ با همین path به رسانه اشاره می‌کنند
        $media->forceFill(['sizes' => $versions])->save();

        return true;
    }

    /**
     * نسخه‌های WebP با واترمارک (در صورت روشن بودن).
     * اگر تصویر از چند اندازه‌ی هدف کوچک‌تر باشد، همان عرض واقعی یک بار نوشته می‌شود و بین کلیدها مشترک است.
     *
     * @return array<string, array{path: string, width: int, height: int}>
     */
    private function buildVersions(GdImage $image, string $directory, string $baseName): array
    {
        $sizes = [];
        $byWidth = [];

        foreach (self::SIZES as $sizeName => $targetWidth) {
            $resized = $this->resizeToWidth($image, $targetWidth);
            $width = imagesx($resized);

            if (! isset($byWidth[$width])) {
                $path = $directory.'/'.$baseName.'-'.$width.'.webp';
                Storage::disk(self::DISK)->put($path, $this->encodeWebp($this->watermarker->apply($resized), self::QUALITY), 'public');
                $byWidth[$width] = ['path' => $path, 'width' => $width, 'height' => imagesy($resized)];
            }

            $sizes[$sizeName] = $byWidth[$width];
        }

        return $sizes;
    }

    /**
     * @return array{path: string, width: int, height: int}
     */
    private function storeOriginal(GdImage $image, string $directory, string $baseName): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        // WebP ضلع بیش از ۱۶۳۸۳ را نمی‌پذیرد (تصویر بسیار باریک و بلند)؛ فقط همان‌وقت کوچک می‌شود
        if (max($width, $height) > self::WEBP_MAX_SIDE) {
            $image = imagescale($image, $width >= $height ? self::WEBP_MAX_SIDE : (int) floor($width * self::WEBP_MAX_SIDE / $height), $width >= $height ? (int) floor($height * self::WEBP_MAX_SIDE / $width) : self::WEBP_MAX_SIDE) ?: $image;
        }

        $path = $directory.'/'.$baseName.'-original.webp';
        Storage::disk(self::DISK)->put($path, $this->encodeWebp($image, self::ORIGINAL_QUALITY), 'public');

        return ['path' => $path, 'width' => imagesx($image), 'height' => imagesy($image)];
    }

    /**
     * بررسی حجم، نوع واقعی (با خواندن محتوا) و ابعاد، قبل از رمزگشایی.
     *
     * @throws InvalidImageException
     */
    private function assertSafeSource(string $sourcePath, int $maxBytes = self::MAX_BYTES): void
    {
        $bytes = is_file($sourcePath) ? filesize($sourcePath) : false;
        if ($bytes === false || $bytes === 0) {
            throw InvalidImageException::unreadable();
        }
        if ($bytes > $maxBytes) {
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

    private function encodeWebp(GdImage $image, int $quality): string
    {
        // imagewebp بدون مسیر مستقیم خروجی می‌دهد؛ برای گرفتن بایت‌ها از بافر خروجی استفاده می‌شود
        ob_start();
        imagewebp($image, null, $quality);

        return (string) ob_get_clean();
    }
}
