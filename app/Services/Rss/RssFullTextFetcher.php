<?php

namespace App\Services\Rss;

use App\Support\Net\SafeHttpClient;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * متن کامل یک خبر را از صفحه‌ی خود منبع می‌خواند (فقط متن) وقتی RSS فقط خلاصه دارد.
 *
 * قواعد ایمنی (مصوبه‌ی مدیر پروژه): فقط با SafeHttpClient (UrlGuard: بدون IP خصوصی/داخلی، در هر ریدایرکت)،
 * حداکثر ۱ درخواست در ثانیه برای هر دامنه، سقف حجم صفحه، و عکس هرگز دانلود نمی‌شود (مصوبه‌ی ۱۷): تگ‌های تصویر و
 * رسانه حذف می‌شوند و هیچ آدرسی در خروجی نیست. خروجی متن ساده است؛ تبدیل به HTML امن را سازنده‌ی خبر انجام می‌دهد.
 */
class RssFullTextFetcher
{
    /** حداقل فاصله‌ی دو درخواست به یک دامنه (ثانیه) */
    private const MIN_INTERVAL = 1.0;

    private const MAX_BYTES = 2 * 1024 * 1024;

    /** کمتر از این تعداد نویسه، متن خبر حساب نمی‌شود */
    private const MIN_CHARS = 200;

    private const MAX_CHARS = 20000;

    /** @return string|null بندها با خط خالی جدا شده‌اند؛ null اگر نشد یا متن قابل‌اعتمادی پیدا نشد */
    public function fetch(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return null;
        }

        $this->wait($host);

        try {
            $response = SafeHttpClient::get($url, [
                'max_bytes' => self::MAX_BYTES,
                'user_agent' => 'AvaNewsBot/1.0 (+RSS full text; text only)',
                'accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.1',
                'timeout' => 20,
            ]);
        } catch (Throwable $exception) {
            Log::info('RSS full text fetch failed', ['host' => $host, 'error' => mb_substr($exception->getMessage(), 0, 120)]);

            return null;
        }

        return $response['status'] === 200 ? $this->extract($response['body']) : null;
    }

    /** بند‌های متن اصلی صفحه: عنصری که بیشترین متنِ بندهای مستقیم (<p>) را دارد */
    public function extract(string $html): ?string
    {
        if (trim($html) === '') {
            return null;
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // پیشوند XML نویسه‌های UTF-8 را درست می‌خواند
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($dom);
        // محتوای غیرمتنی و ناوبری حذف می‌شود؛ تصویر و رسانه هرگز وارد نمی‌شود
        foreach ($xpath->query('//script|//style|//noscript|//nav|//header|//footer|//aside|//form|//figure|//img|//picture|//video|//audio|//iframe|//svg|//button') ?: [] as $node) {
            $node instanceof DOMElement && $node->parentNode?->removeChild($node);
        }

        $best = null;
        $bestLength = 0;
        foreach ($xpath->query('//article|//main|//div|//section') ?: [] as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }

            $paragraphs = $this->paragraphs($element);
            $length = array_sum(array_map('mb_strlen', $paragraphs));

            if ($length > $bestLength) {
                $best = $paragraphs;
                $bestLength = $length;
            }
        }

        if ($best === null || $bestLength < self::MIN_CHARS) {
            return null;
        }

        return mb_substr(implode("\n\n", $best), 0, self::MAX_CHARS);
    }

    /** @return list<string> بندهای مستقیمِ این عنصر (فرزند بلافصل) با حداقل طول */
    private function paragraphs(DOMElement $element): array
    {
        $paragraphs = [];

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) === 'p') {
                $text = trim((string) preg_replace('/\s+/u', ' ', $child->textContent));
                if (mb_strlen($text) >= 40) {
                    $paragraphs[] = $text;
                }
            }
        }

        return $paragraphs;
    }

    /** فاصله‌ی حداقل ۱ ثانیه بین دو درخواست به یک دامنه (در همه‌ی پردازش‌ها با کش مشترک) */
    private function wait(string $host): void
    {
        $key = 'ava:fulltext:last:'.sha1($host);
        $last = Cache::get($key);

        if (is_float($last) || is_int($last)) {
            $remaining = self::MIN_INTERVAL - (microtime(true) - (float) $last);
            $remaining > 0 && usleep((int) ($remaining * 1_000_000));
        }

        Cache::put($key, microtime(true), 60);
    }
}
