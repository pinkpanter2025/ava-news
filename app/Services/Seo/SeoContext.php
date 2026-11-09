<?php

namespace App\Services\Seo;

/**
 * داده‌ی سئوی همین درخواست (JSON-LD و متای صفحه).
 *
 * چرا شیء درون‌درخواستی: کنترلرها هرکدام فقط آنچه می‌دانند را ثبت می‌کنند و قالب ریشه (Blade) و prop مشترک Inertia
 * در پایان همان را می‌خوانند؛ پس هیچ کنترلری مجبور نیست ساختار head را بداند.
 * در AppServiceProvider به‌صورت scoped ثبت شده تا بین درخواست‌ها (مثلاً در تست و Octane) نشت نکند.
 */
class SeoContext
{
    /** @var list<array<string, mixed>> */
    private array $jsonLd = [];

    /** @var array<string, mixed> */
    private array $meta = [];

    /** پاک کردن داده‌ی درخواست قبلی */
    public function reset(): void
    {
        $this->jsonLd = [];
        $this->meta = [];
    }

    /** @param  array<string, mixed>  ...$nodes */
    public function addJsonLd(array ...$nodes): void
    {
        foreach ($nodes as $node) {
            $this->jsonLd[] = $node;
        }
    }

    /** @return list<array<string, mixed>> */
    public function jsonLd(): array
    {
        return $this->jsonLd;
    }

    /**
     * متای صفحه (ادغام روی مقدارهای قبلی).
     *
     * @param  array<string, mixed>  $meta
     */
    public function setMeta(array $meta): void
    {
        $this->meta = $meta + $this->meta;
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        return $this->meta;
    }

    /**
     * JSON-LD آماده‌ی چاپ داخل <script>: نشانه‌ی بستن تگ و علامت‌های خطرناک escape می‌شوند
     * تا متن خبر نتواند صفحه را بشکند یا کد تزریق کند.
     */
    public function jsonLdScripts(): string
    {
        $scripts = '';
        foreach ($this->jsonLd as $node) {
            $json = json_encode(['@context' => 'https://schema.org'] + $node, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
            $scripts .= '<script type="application/ld+json">'.$json."</script>\n";
        }

        return $scripts;
    }
}
