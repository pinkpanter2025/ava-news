<?php

namespace App\Services\Content;

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Container\Attributes\Singleton;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * پاک‌سازی متن کاربر هنگام ذخیره (دفاع در برابر XSS ذخیره‌شده).
 *
 * چرا هنگام ذخیره و نه فقط هنگام نمایش: متن خبر از چند مسیر وارد می‌شود (پنل، خط تولید خودکار، seeder)
 * و در چند جا خوانده می‌شود (سایت، RSS، نقشه خبری)؛ پاک‌سازی یک‌بار و مرکزی مطمئن‌تر از تکیه بر هر خروجی است.
 * چرا لیست سفید و نه لیست سیاه: هر تگ یا ویژگی ناشناخته (script, style, on*, iframe, svg, form, ...) خودبه‌خود حذف می‌شود.
 * پاک‌سازی ایدمپوتنت است: اجرای دوباره روی خروجی، همان خروجی را برمی‌گرداند.
 */
#[Singleton]
class ContentSanitizer
{
    /** سقف طول ورودی (نویسه)؛ پیش‌فرض کتابخانه ۲۰ هزار است و متن بلندتر را کاملاً خالی می‌کند */
    private const MAX_INPUT_LENGTH = 2_000_000;

    /** مسیر عمومی فایل‌های آپلودی؛ تنها منبع مجاز تصویر داخل متن */
    private const MEDIA_PATH_PREFIX = '/storage/';

    /** مقدار rel لینک خارجی: noopener جلوی دسترسی صفحه مقصد به صفحه ما، nofollow جلوی انتقال اعتبار سئو */
    private const EXTERNAL_REL = 'noopener nofollow';

    /** عناصر مجاز متن خبر (همان چیزی که ویرایشگر می‌سازد) */
    private const ALLOWED_TAGS = ['h2', 'h3', 'p', 'br', 'strong', 'b', 'em', 'i', 'u', 'blockquote', 'ul', 'ol', 'li'];

    /**
     * عناصر بی‌خطری که فقط تگشان برداشته می‌شود و متنشان می‌ماند (مثل div یا h1 چسبانده‌شده از Word).
     * چرا فهرست صریح: کتابخانه هر عنصر ناشناخته را با محتوایش حذف می‌کند، که برای script, style, iframe, svg,
     * form, object و مانند آن دقیقاً همان چیزی است که می‌خواهیم؛ پس «حذف» پیش‌فرض می‌ماند و فقط اینها استثنا هستند.
     */
    private const UNWRAPPED_TAGS = [
        'div', 'span', 'section', 'article', 'header', 'footer', 'main', 'aside', 'nav', 'figure', 'figcaption',
        'h1', 'h4', 'h5', 'h6', 'code', 'pre', 'small', 'sub', 'sup', 's', 'strike', 'del', 'ins', 'mark',
        'abbr', 'cite', 'q', 'font', 'center', 'address', 'dl', 'dt', 'dd', 'table', 'thead', 'tbody', 'tfoot',
        'tr', 'td', 'th', 'caption',
    ];

    private HtmlSanitizer $htmlSanitizer;

    private HtmlSanitizer $plainSanitizer;

    public function __construct()
    {
        $this->htmlSanitizer = new HtmlSanitizer($this->htmlConfig());
        $this->plainSanitizer = new HtmlSanitizer($this->plainConfig());
    }

    /** پاک‌سازی HTML ویرایشگر (متن خبر): فقط تگ‌ها و ویژگی‌های لیست سفید می‌مانند */
    public function html(string $html): string
    {
        $html = trim($html);

        if ($html === '') {
            return '';
        }

        return trim($this->hardenLinksAndImages($this->htmlSanitizer->sanitize($html)));
    }

    /**
     * پاک‌سازی متن ساده (لید، توضیح سئو): هر تگ حذف می‌شود و کاراکترهای < و > نمی‌مانند.
     * چرا حذف < و >: خروجی متن ساده باید هرگز شبیه تگ نباشد، حتی اگر جایی بدون escape چاپ شود.
     */
    public function plainText(string $text): string
    {
        $stripped = $this->plainSanitizer->sanitize($text);
        // کتابخانه خروجی HTML می‌دهد (& → &amp;)؛ برای متن ساده به حالت اول برمی‌گردد
        $decoded = html_entity_decode($stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(str_replace(['<', '>'], '', $decoded));
    }

    /**
     * متن ساده چندخطی (نظر کاربر): تگ‌ها حذف، entity نرمال، کاراکترهای کنترلی حذف، فاصله‌ها یکدست و
     * بیش از یک خط خالی پشت‌سرهم یکی می‌شود. اعتبار «متن ساده بودن» همان plainText است؛ اینجا فقط مرتب می‌شود.
     */
    public function multilineText(string $text): string
    {
        $plain = $this->removeControlCharacters($this->plainText($text));
        $plain = str_replace(["\r\n", "\r"], "\n", $plain);
        // هر فاصله‌ی غیر از خط جدید (فاصله، تب، nbsp) یکی می‌شود
        $plain = preg_replace('/[^\S\n]+/u', ' ', $plain) ?? $plain;
        $plain = preg_replace('/ ?\n ?/', "\n", $plain) ?? $plain;
        $plain = preg_replace('/\n{3,}/', "\n\n", $plain) ?? $plain;

        return trim($plain);
    }

    /** متن ساده تک‌خطی (نام مهمان، موضوع): مثل multilineText ولی خط جدید هم به فاصله تبدیل می‌شود */
    public function singleLineText(string $text): string
    {
        $plain = $this->removeControlCharacters($this->plainText($text));

        return trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
    }

    /** کاراکترهای کنترلی (به‌جز خط جدید و تب) هیچ کاربرد قانونی در متن ندارند */
    private function removeControlCharacters(string $text): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;
    }

    private function baseConfig(): HtmlSanitizerConfig
    {
        $config = (new HtmlSanitizerConfig)->withMaxInputLength(self::MAX_INPUT_LENGTH);

        foreach (self::UNWRAPPED_TAGS as $tag) {
            $config = $config->blockElement($tag);
        }

        return $config;
    }

    /** متن ساده: هیچ عنصری مجاز نیست؛ تگ‌های معمولی فقط برداشته می‌شوند و متنشان می‌ماند (script, style, ... همچنان با محتوا حذف می‌شوند) */
    private function plainConfig(): HtmlSanitizerConfig
    {
        $config = $this->baseConfig();

        foreach ([...self::ALLOWED_TAGS, 'a'] as $tag) {
            $config = $config->blockElement($tag);
        }

        return $config;
    }

    private function htmlConfig(): HtmlSanitizerConfig
    {
        $config = $this->baseConfig()
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks()
            // تصویر: طرح data: و غیر http(s) حذف می‌شود؛ محدودیت به مسیر خودمان در مرحله بعد اعمال می‌شود
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeMedias()
            ->allowElement('a', ['href', 'target'])
            ->allowElement('img', ['src', 'alt', 'width', 'height']);

        foreach (self::ALLOWED_TAGS as $tag) {
            $config = $config->allowElement($tag);
        }

        return $config;
    }

    /**
     * قواعدی که کتابخانه نمی‌تواند بیان کند و به نوع لینک/مسیر بستگی دارند:
     * rel لینک خارجی، target فقط _blank، و تصویر فقط از مسیر آپلودهای خودمان.
     */
    private function hardenLinksAndImages(string $html): string
    {
        if ($html === '' || (stripos($html, '<a') === false && stripos($html, '<img') === false)) {
            return $html;
        }

        $document = HTMLDocument::createFromString('<body>'.$html.'</body>', LIBXML_NOERROR);
        $body = $document->body;

        if ($body === null) {
            return $html;
        }

        $ownHost = $this->ownHost();

        foreach (iterator_to_array($body->querySelectorAll('a')) as $link) {
            $this->hardenLink($link, $ownHost);
        }

        foreach (iterator_to_array($body->querySelectorAll('img')) as $image) {
            $this->hardenImage($image, $ownHost);
        }

        return $body->innerHTML;
    }

    private function hardenLink(Element $link, ?string $ownHost): void
    {
        // فقط باز شدن در تب جدید مجاز است؛ هر مقدار دیگر target حذف می‌شود
        if ($link->getAttribute('target') !== '_blank') {
            $link->removeAttribute('target');
        }

        $href = $link->getAttribute('href');

        if ($href !== null && $this->isExternalUrl($href, $ownHost)) {
            $link->setAttribute('rel', self::EXTERNAL_REL);
        } else {
            // لینک داخلی (یا mailto) rel نمی‌گیرد
            $link->removeAttribute('rel');
        }
    }

    private function hardenImage(Element $image, ?string $ownHost): void
    {
        $src = $this->internalMediaPath((string) $image->getAttribute('src'), $ownHost);

        if ($src === null) {
            // تصویر بدون مسیر داخلی (خارجی، data:، بدون src) کلاً حذف می‌شود: تصویر خارجی IP بازدیدکننده را لو می‌دهد
            $image->remove();

            return;
        }

        $image->setAttribute('src', $src);

        foreach (['width', 'height'] as $dimension) {
            $value = $image->getAttribute($dimension);

            if ($value !== null && ! ctype_digit($value)) {
                $image->removeAttribute($dimension);
            }
        }
    }

    /** آدرس نسبی مجاز تصویر (فقط /storage/...) یا null اگر مجاز نیست؛ آدرس مطلق خودی به نسبی تبدیل می‌شود تا با تغییر دامنه خراب نشود */
    private function internalMediaPath(string $src, ?string $ownHost): ?string
    {
        $parts = parse_url(trim($src));

        if ($parts === false || ! isset($parts['path'])) {
            return null;
        }

        if (isset($parts['host']) && ! $this->isOwnHost($parts['host'], $ownHost)) {
            return null;
        }

        $path = $parts['path'];

        // جلوگیری از خروج از پوشه آپلودها با ../ و مسیر ویندوزی
        if (! str_starts_with($path, self::MEDIA_PATH_PREFIX) || str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, '//')) {
            return null;
        }

        return $path;
    }

    private function isExternalUrl(string $url, ?string $ownHost): bool
    {
        $parts = parse_url(trim($url));

        // آدرس نسبی (بدون میزبان) یا طرح غیر http مثل mailto خارجی حساب نمی‌شود
        if ($parts === false || ! isset($parts['host'])) {
            return false;
        }

        return ! $this->isOwnHost($parts['host'], $ownHost);
    }

    private function isOwnHost(string $host, ?string $ownHost): bool
    {
        return $ownHost !== null && $this->normalizeHost($host) === $ownHost;
    }

    /** میزبان سایت از APP_URL؛ پیشوند www یکسان فرض می‌شود */
    private function ownHost(): ?string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $this->normalizeHost($host) : null;
    }

    private function normalizeHost(string $host): string
    {
        return preg_replace('/^www\./', '', strtolower($host)) ?? strtolower($host);
    }
}
