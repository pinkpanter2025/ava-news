<?php

namespace App\Services\Media;

use App\Services\SettingService;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * واترمارک لوگوی سایت روی «نسخه‌های» تصویر (نه روی اصل).
 *
 * تنظیمات (قابل تغییر از «تنظیمات سایت ← تصاویر»): روشن/خاموش، جایگاه، شفافیت و اندازه نسبت به عرض تصویر.
 * منبع لوگو: «لوگوی واترمارک» اگر گذاشته شده، وگرنه لوگوی روشن سایت؛ SVG با GD قابل ترسیم نیست و واترمارک بی‌صدا رد می‌شود.
 */
class ImageWatermarker
{
    public const ENABLED_KEY = 'watermark_enabled';

    public const POSITION_KEY = 'watermark_position';

    public const OPACITY_KEY = 'watermark_opacity';

    public const SCALE_KEY = 'watermark_scale';

    public const IMAGE_KEY = 'watermark_image';

    /** @var array<string, string> */
    public const POSITIONS = [
        'bottom_left' => 'پایین چپ',
        'bottom_right' => 'پایین راست',
        'top_left' => 'بالا چپ',
        'top_right' => 'بالا راست',
        'center' => 'وسط',
    ];

    public const DEFAULT_POSITION = 'bottom_left';

    public const DEFAULT_OPACITY = 60;

    public const DEFAULT_SCALE = 18;

    /** تصویر کوچک‌تر از این عرض واترمارک نمی‌گیرد (لوگو روی تصویر ریز ناخوانا و مزاحم است) */
    public const MIN_IMAGE_WIDTH = 480;

    /** فاصله از لبه، درصدی از عرض تصویر */
    private const MARGIN_PERCENT = 3;

    /** لوگوی بارگذاری‌شده در همین پردازش (برای ساخت چند نسخه از یک تصویر یک بار خوانده می‌شود) */
    private GdImage|false|null $logo = null;

    public function __construct(private readonly SettingService $settings) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get(self::ENABLED_KEY, false);
    }

    /** مسیر لوگوی قابل استفاده روی دیسک public یا null */
    public function logoPath(): ?string
    {
        foreach ([self::IMAGE_KEY, 'logo_light'] as $key) {
            $path = $this->settings->get($key);
            if (is_string($path) && $path !== '' && ! str_ends_with(strtolower($path), '.svg') && Storage::disk(ImageProcessor::DISK)->exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * نسخه‌ی واترمارک‌دار تصویر؛ تصویر ورودی هرگز تغییر نمی‌کند.
     * اگر واترمارک خاموش، لوگو ناموجود یا تصویر کوچک باشد همان تصویر ورودی برمی‌گردد.
     */
    public function apply(GdImage $image): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if (! $this->enabled() || $width < self::MIN_IMAGE_WIDTH) {
            return $image;
        }

        $logo = $this->logo();
        if (! $logo instanceof GdImage) {
            return $image;
        }

        $targetWidth = max(48, (int) round($width * $this->scale() / 100));
        $mark = imagescale($logo, $targetWidth, -1, IMG_BICUBIC);
        if (! $mark instanceof GdImage) {
            return $image;
        }
        $this->applyOpacity($mark, $this->opacity());

        $copy = imagecreatetruecolor($width, $height);
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagecopy($copy, $image, 0, 0, 0, 0, $width, $height);

        // ترکیب با کانال آلفا فقط وقتی درست است که blending روشن باشد؛ بعدش دوباره خاموش می‌شود تا شفافیت اصل بماند
        imagealphablending($copy, true);
        [$x, $y] = $this->coordinates($width, $height, imagesx($mark), imagesy($mark));
        imagecopy($copy, $mark, $x, $y, 0, 0, imagesx($mark), imagesy($mark));
        imagealphablending($copy, false);
        imagesavealpha($copy, true);

        return $copy;
    }

    private function logo(): ?GdImage
    {
        if ($this->logo === null) {
            $path = $this->logoPath();
            $contents = $path === null ? false : Storage::disk(ImageProcessor::DISK)->get($path);
            $decoded = is_string($contents) ? @imagecreatefromstring($contents) : false;
            if ($decoded instanceof GdImage) {
                imagepalettetotruecolor($decoded);
                imagealphablending($decoded, false);
                imagesavealpha($decoded, true);
            }
            $this->logo = $decoded;
        }

        return $this->logo instanceof GdImage ? $this->logo : null;
    }

    /** شفافیت لوگو را ضرب در درصد انتخابی می‌کند (GD آلفا را وارونه می‌شمارد: ۰ کدر، ۱۲۷ شفاف) */
    private function applyOpacity(GdImage $mark, int $opacity): void
    {
        $width = imagesx($mark);
        $height = imagesy($mark);
        imagealphablending($mark, false);
        imagesavealpha($mark, true);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgba = imagecolorat($mark, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                $newAlpha = max(0, min(127, 127 - (int) round((127 - $alpha) * $opacity / 100)));
                // تصویر truecolor است، پس رنگ مستقیم از بیت‌ها ساخته می‌شود (آلفا در ۷ بیت بالا)
                imagesetpixel($mark, $x, $y, ($newAlpha << 24) | ($rgba & 0xFFFFFF));
            }
        }
    }

    /** @return array{0: int, 1: int} */
    private function coordinates(int $width, int $height, int $markWidth, int $markHeight): array
    {
        $margin = (int) round($width * self::MARGIN_PERCENT / 100);
        $position = (string) $this->settings->get(self::POSITION_KEY, self::DEFAULT_POSITION);

        return match ($position) {
            'bottom_right' => [$width - $markWidth - $margin, $height - $markHeight - $margin],
            'top_left' => [$margin, $margin],
            'top_right' => [$width - $markWidth - $margin, $margin],
            'center' => [intdiv($width - $markWidth, 2), intdiv($height - $markHeight, 2)],
            default => [$margin, $height - $markHeight - $margin],
        };
    }

    private function opacity(): int
    {
        return max(5, min(100, (int) $this->settings->get(self::OPACITY_KEY, self::DEFAULT_OPACITY)));
    }

    private function scale(): int
    {
        return max(5, min(60, (int) $this->settings->get(self::SCALE_KEY, self::DEFAULT_SCALE)));
    }
}
