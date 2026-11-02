<?php

namespace App\Services\Captcha;

use GdImage;
use RuntimeException;

/**
 * کشیدن تصویر PNG کپچا با اکستنشن GD (بدون فونت یا فایل بیرونی).
 *
 * چون فایل فونت TTF در پروژه نداریم، رقم‌ها با فونت داخلی GD روی بوم کوچک کشیده، بزرگ و چرخانده می‌شوند.
 * جابه‌جایی تصادفی، رنگ متفاوت هر رقم، نقطه‌ها و خط‌های نویز، خواندن خودکار (OCR) را سخت‌تر می‌کنند
 * ولی رقم‌ها برای انسان خوانا می‌مانند.
 */
class CaptchaImageRenderer
{
    /** بزرگ‌ترین فونت داخلی GD */
    private const BUILTIN_FONT = 5;

    /** بزرگ‌نمایی هر رقم نسبت به فونت داخلی */
    private const GLYPH_SCALE = 3;

    /** حداکثر چرخش هر رقم (درجه) */
    private const MAX_ROTATION = 18;

    /** رنگ‌های تیره برند برای رقم‌ها (سرمه‌ای و نارنجی تیره) تا روی زمینه روشن خوانا باشند */
    private const DIGIT_COLORS = [[19, 33, 63], [150, 60, 10], [40, 55, 95], [120, 45, 20]];

    public function render(string $code): string
    {
        $width = (int) config('captcha.width', 170);
        $height = (int) config('captcha.height', 56);

        $image = $this->createCanvas($width, $height);
        $background = $this->color($image, 248, 246, 242);
        imagefilledrectangle($image, 0, 0, $width, $height, $background);

        $this->drawNoiseDots($image, $width, $height);
        $this->drawDigits($image, $code, $width, $height, $background);
        $this->drawNoiseLines($image, $width, $height);

        return $this->toPng($image);
    }

    private function drawDigits(GdImage $image, string $code, int $width, int $height, int $background): void
    {
        $glyphWidth = imagefontwidth(self::BUILTIN_FONT) * self::GLYPH_SCALE;
        $glyphHeight = imagefontheight(self::BUILTIN_FONT) * self::GLYPH_SCALE;
        $slot = intdiv($width, max(strlen($code), 1));

        foreach (str_split($code) as $index => $digit) {
            $glyph = $this->renderGlyph($digit, $glyphWidth, $glyphHeight);
            $rotated = imagerotate($glyph, random_int(-self::MAX_ROTATION, self::MAX_ROTATION), $background);

            if ($rotated === false) {
                continue;
            }

            $x = $index * $slot + random_int(0, max($slot - imagesx($rotated), 0));
            $y = random_int(0, max($height - imagesy($rotated), 0));

            imagecopy($image, $rotated, $x, $y, 0, 0, imagesx($rotated), imagesy($rotated));
        }
    }

    /** یک رقم روی بوم کوچک کشیده و بزرگ می‌شود؛ زمینه همان رنگ تصویر اصلی است تا لبه مربعی دیده نشود */
    private function renderGlyph(string $digit, int $glyphWidth, int $glyphHeight): GdImage
    {
        $small = $this->createCanvas(imagefontwidth(self::BUILTIN_FONT), imagefontheight(self::BUILTIN_FONT));
        imagefill($small, 0, 0, $this->color($small, 248, 246, 242));

        [$red, $green, $blue] = self::DIGIT_COLORS[array_rand(self::DIGIT_COLORS)];
        imagestring($small, self::BUILTIN_FONT, 0, 0, $digit, $this->color($small, $red, $green, $blue));

        $large = $this->createCanvas($glyphWidth, $glyphHeight);
        imagecopyresampled($large, $small, 0, 0, 0, 0, $glyphWidth, $glyphHeight, imagesx($small), imagesy($small));

        return $large;
    }

    private function drawNoiseDots(GdImage $image, int $width, int $height): void
    {
        for ($i = 0; $i < 220; $i++) {
            $shade = random_int(150, 210);
            imagesetpixel($image, random_int(0, $width - 1), random_int(0, $height - 1), $this->color($image, $shade, $shade, $shade));
        }
    }

    /** خط‌ها بعد از رقم‌ها کشیده می‌شوند تا از روی رقم‌ها هم رد شوند (جداسازی رقم برای OCR سخت‌تر شود) */
    private function drawNoiseLines(GdImage $image, int $width, int $height): void
    {
        imagesetthickness($image, 2);

        for ($i = 0; $i < 5; $i++) {
            $color = $this->color($image, random_int(120, 200), random_int(100, 170), random_int(90, 150));
            imageline($image, random_int(0, $width), random_int(0, $height), random_int(0, $width), random_int(0, $height), $color);
        }
    }

    private function createCanvas(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor(max($width, 1), max($height, 1));

        if ($image === false) {
            throw new RuntimeException('Unable to create the captcha image.');
        }

        return $image;
    }

    /**
     * @param  int<0, 255>  $red
     * @param  int<0, 255>  $green
     * @param  int<0, 255>  $blue
     */
    private function color(GdImage $image, int $red, int $green, int $blue): int
    {
        $color = imagecolorallocate($image, $red, $green, $blue);

        if ($color === false) {
            throw new RuntimeException('Unable to allocate a captcha color.');
        }

        return $color;
    }

    private function toPng(GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
