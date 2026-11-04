<?php

namespace App\Services\Rss;

use RuntimeException;
use SimpleXMLElement;

/**
 * خواندن آیتم‌های RSS 2.0، RSS 1.0 (RDF) و Atom به شکل ساده‌ی یکسان.
 *
 * امنیت: DOCTYPE/ENTITY رد می‌شود (XXE)، و فقط «متن» نگه داشته می‌شود: همه‌ی تگ‌های HTML (از جمله تصویر)
 * حذف می‌شوند تا هرگز تصویر یا کد منبع وارد سایت ما نشود (مصوبه ۱۱ و ۱۷: بدون کپی تصویر منبع).
 */
class RssParser
{
    /**
     * @return list<array{guid: string, title: string, body: string, url: string}>
     *
     * @throws RuntimeException پیام فارسی
     */
    public function parse(string $body, int $limit): array
    {
        if (trim($body) === '') {
            throw new RuntimeException('پاسخ فید خالی است.');
        }

        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $body) === 1) {
            throw new RuntimeException('فید شامل DOCTYPE/ENTITY است و پذیرفته نمی‌شود.');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($xml === false) {
            throw new RuntimeException('پاسخ، فید XML معتبر نیست.');
        }

        $nodes = match (strtolower($xml->getName())) {
            'rss' => $xml->channel->item ?? [],
            'feed' => $xml->entry ?? [],
            'rdf' => $xml->item ?? [],
            default => throw new RuntimeException('قالب فید شناخته نشد.'),
        };

        $items = [];
        foreach ($nodes as $node) {
            $item = $this->item($node);
            if ($item !== null) {
                $items[] = $item;
            }
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    /** @return array{guid: string, title: string, body: string, url: string}|null */
    private function item(SimpleXMLElement $node): ?array
    {
        $title = $this->text((string) $node->title);
        $url = $this->url($node);

        // بدون تیتر یا لینک قابل‌استفاده نیست
        if ($title === '' || $url === '') {
            return null;
        }

        $content = $node->children('http://purl.org/rss/1.0/modules/content/');
        $raw = (string) ($content->encoded ?? '');
        if (trim($raw) === '') {
            $raw = (string) ($node->description ?? $node->summary ?? $node->content ?? '');
        }

        $guid = trim((string) ($node->guid ?? $node->id ?? ''));

        return [
            'guid' => mb_substr($guid !== '' ? $guid : $url, 0, 500),
            'title' => mb_substr($title, 0, 500),
            'body' => $this->text($raw, true),
            'url' => mb_substr($url, 0, 2048),
        ];
    }

    private function url(SimpleXMLElement $node): string
    {
        $link = (string) $node->link;
        if (trim($link) === '' && isset($node->link['href'])) {
            $link = (string) $node->link['href'];
        }
        $link = trim($link);

        // فقط http و https؛ بقیه (javascript، data و ...) رد می‌شوند
        return preg_match('#^https?://#i', $link) === 1 ? $link : '';
    }

    /** HTML را به متن ساده تبدیل می‌کند؛ با $keepParagraphs خط‌های جدید بین بندها می‌ماند */
    private function text(string $html, bool $keepParagraphs = false): string
    {
        // محتوای script و style فقط با حذف تگ از بین نمی‌رود؛ کل بلوک حذف می‌شود
        $html = (string) preg_replace('#<(script|style)\b.*?</\1>#is', '', $html);

        if ($keepParagraphs) {
            $html = (string) preg_replace('#</(p|div|br|li)>|<br\s*/?>#i', "\n", $html);
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace('/\n\s*\n+/', "\n\n", $text);

        return trim($text);
    }
}
