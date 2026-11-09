<?php

namespace App\Services\Media;

use App\Models\Media;
use Dom\HTMLDocument;

/**
 * افزودن width/height، srcset و بارگذاری تنبل به تصویرهای داخل متن خبر (هنگام نمایش، نه ذخیره).
 *
 * چرا هنگام نمایش: متن خبرهای قدیمی بدون ابعاد ذخیره شده و تصویرها هنگام بارگذاری صفحه را جابه‌جا می‌کردند (CLS)؛
 * با این روش همه‌ی خبرها، قدیمی و جدید، بدون دست زدن به متن ذخیره‌شده درست می‌شوند. خروجی با نسخه‌ی خبر کش می‌شود.
 */
class BodyImageEnhancer
{
    private const PUBLIC_PREFIX = '/storage/';

    /** عرض ستون متن خبر؛ مرورگر با آن نسخه‌ی مناسب srcset را برمی‌دارد */
    private const SIZES = '(max-width: 800px) 100vw, 800px';

    public function enhance(string $html): string
    {
        if ($html === '' || stripos($html, '<img') === false) {
            return $html;
        }

        $document = HTMLDocument::createFromString('<body>'.$html.'</body>', LIBXML_NOERROR);
        $body = $document->body;
        if ($body === null) {
            return $html;
        }

        $images = iterator_to_array($body->querySelectorAll('img'));
        $paths = [];
        foreach ($images as $image) {
            $path = $this->pathOf((string) $image->getAttribute('src'));
            if ($path !== null) {
                $paths[$path] = true;
            }
        }
        $known = $this->lookup(array_keys($paths));

        foreach ($images as $image) {
            $path = $this->pathOf((string) $image->getAttribute('src'));
            // تصویری که رسانه‌اش پیدا نشد فقط تنبل می‌شود؛ ابعادش را نمی‌دانیم
            $image->setAttribute('loading', 'lazy');
            $image->setAttribute('decoding', 'async');
            if ($path === null || ! isset($known[$path])) {
                continue;
            }

            ['media' => $media, 'version' => $version] = $known[$path];
            $image->setAttribute('width', (string) (int) $version['width']);
            $image->setAttribute('height', (string) (int) $version['height']);
            $srcset = $media->srcset();
            if ($srcset !== '') {
                $image->setAttribute('srcset', $srcset);
                $image->setAttribute('sizes', self::SIZES);
            }
        }

        return $body->innerHTML;
    }

    private function pathOf(string $src): ?string
    {
        return str_starts_with($src, self::PUBLIC_PREFIX) ? rawurldecode(substr($src, strlen(self::PUBLIC_PREFIX))) : null;
    }

    /**
     * مسیر فایل ← [رسانه، نسخه‌ای که آن مسیر را دارد]. با یک کوئری برای همه‌ی تصویرهای متن.
     *
     * @param  list<string>  $paths
     * @return array<string, array{media: Media, version: array{path: string, width: int, height: int}}>
     */
    private function lookup(array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        $medias = Media::query()
            ->where('disk', ImageProcessor::DISK)
            ->where(function ($query) use ($paths): void {
                $query->whereIn('path', $paths);
                foreach (['thumb', 'small', 'medium', 'large'] as $size) {
                    $query->orWhereIn("sizes->{$size}->path", $paths)
                        ->orWhereIn('sizes->'.ImageProcessor::LEGACY."->{$size}->path", $paths);
                }
            })
            ->get(['id', 'disk', 'path', 'width', 'height', 'sizes']);

        $known = [];
        foreach ($medias as $media) {
            $sizes = (array) $media->sizes;
            $versions = [...array_values(array_filter($sizes, 'is_array')), ...array_values((array) ($sizes[ImageProcessor::LEGACY] ?? []))];
            foreach ($versions as $version) {
                if (isset($version['path'], $version['width'], $version['height']) && in_array($version['path'], $paths, true)) {
                    $known[$version['path']] ??= ['media' => $media, 'version' => $version];
                }
            }
            if (in_array($media->path, $paths, true)) {
                $known[$media->path] ??= ['media' => $media, 'version' => ['path' => $media->path, 'width' => (int) $media->width, 'height' => (int) $media->height]];
            }
        }

        return $known;
    }
}
