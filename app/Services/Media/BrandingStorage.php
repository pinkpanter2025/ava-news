<?php

namespace App\Services\Media;

use App\Models\Media;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * ذخیره‌ی لوگو و favicon سایت.
 *
 * - تصویر JPG/PNG/WebP از ImageProcessor می‌گذرد (EXIF، سقف پیکسل، WebP، نام تصادفی).
 * - SVG فقط بعد از SvgSanitizer ذخیره می‌شود، با نام تصادفی در branding/.
 * نوع فایل از «محتوا» تشخیص داده می‌شود، نه پسوند یا نوع اعلام‌شده‌ی مرورگر.
 * فایل‌های قبلی هرگز پاک نمی‌شوند (قانون حفظ فایل‌های storage)؛ فقط مسیر در تنظیمات عوض می‌شود.
 */
class BrandingStorage
{
    public const DISK = 'public';

    public const SVG_DIRECTORY = 'branding';

    /** نوع‌های ساده‌ای که finfo برای فایل SVG یا XML برمی‌گرداند */
    private const SVG_MIMES = ['image/svg+xml', 'image/svg', 'text/xml', 'application/xml', 'text/plain'];

    public function __construct(private readonly ImageProcessor $images, private readonly SvgSanitizer $svg) {}

    /**
     * فایل آپلودشده را امن ذخیره می‌کند و مسیر (روی دیسک public) را برمی‌گرداند.
     *
     * @throws InvalidImageException
     */
    public function store(string $sourcePath, ?int $uploadedBy): string
    {
        if (! is_file($sourcePath) || filesize($sourcePath) === 0) {
            throw InvalidImageException::unreadable();
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($sourcePath);

        if (in_array($mime, ImageProcessor::ALLOWED_MIMES, true)) {
            return $this->images->process($sourcePath, $uploadedBy)->path;
        }

        if (! in_array($mime, self::SVG_MIMES, true)) {
            throw new InvalidImageException('فقط JPG، PNG، WebP یا SVG مجاز است.');
        }

        // فقط تا یک بایت بیشتر از سقف خوانده می‌شود؛ فایل حجیم کل حافظه را پر نکند
        $content = (string) file_get_contents($sourcePath, false, null, 0, SvgSanitizer::MAX_BYTES + 1);
        $clean = $this->svg->sanitize($content);

        $path = self::SVG_DIRECTORY.'/'.Str::random(40).'.svg';
        Storage::disk(self::DISK)->put($path, $clean, 'public');

        return $path;
    }

    /**
     * آیا این مسیر را خودمان ساخته‌ایم؟ (مسیر از مرورگر می‌آید و نباید فایل دیگری را به‌عنوان لوگو بنشاند)
     */
    public function isKnownPath(string $path): bool
    {
        if (preg_match('#^'.self::SVG_DIRECTORY.'/[A-Za-z0-9]{40}\.svg$#', $path) === 1) {
            return Storage::disk(self::DISK)->exists($path);
        }

        return Media::query()->where('disk', self::DISK)->where('path', $path)->exists();
    }

    /** آیا این مسیر یکی از SVG های پاک‌سازی‌شده‌ی خودمان است؟ (آیکون سفارشی شبکه‌های اجتماعی فقط SVG است) */
    public function isSvgPath(string $path): bool
    {
        return preg_match('#^'.self::SVG_DIRECTORY.'/[A-Za-z0-9]{40}\.svg$#', $path) === 1
            && Storage::disk(self::DISK)->exists($path);
    }

    /** آدرس عمومی یک مسیر ذخیره‌شده (برای سایت عمومی و پیش‌نمایش) */
    public function url(string $path): string
    {
        return Storage::disk(self::DISK)->url($path);
    }
}
