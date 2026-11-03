<?php

namespace App\Services\Rss;

use App\Support\Net\SafeHttpClient;
use App\Support\Net\UnsafeUrlException;
use RuntimeException;
use SimpleXMLElement;

/**
 * تست یک آدرس فید: دریافت امن (SSRF، timeout، سقف حجم) و شمارش آیتم‌ها.
 *
 * چرا رد DOCTYPE/ENTITY: فید از بیرون می‌آید؛ تعریف entity در XML راه حمله XXE و «billion laughs» است و فید معتبر به آن نیاز ندارد.
 * این تست چیزی در دیتابیس نمی‌نویسد (خواندن و ذخیره‌ی خودکار فیدها در فاز ۵ است).
 */
class RssFeedTester
{
    /**
     * @return array{ok: bool, count: int, message: string}
     */
    public function test(string $url): array
    {
        try {
            $response = SafeHttpClient::get($url);
        } catch (UnsafeUrlException|RuntimeException $exception) {
            return $this->failure($exception->getMessage());
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            return $this->failure('پاسخ سرور موفق نبود (کد '.$response['status'].').');
        }

        return $this->parse($response['body']);
    }

    /**
     * شمارش آیتم‌های RSS 2.0، RSS 1.0 (RDF) و Atom.
     *
     * @return array{ok: bool, count: int, message: string}
     */
    public function parse(string $body): array
    {
        if (trim($body) === '') {
            return $this->failure('پاسخ خالی است.');
        }

        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $body) === 1) {
            return $this->failure('فید شامل تعریف DOCTYPE/ENTITY است و به‌دلایل امنیتی پذیرفته نمی‌شود.');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($xml === false) {
            return $this->failure('پاسخ، فید XML معتبر نیست.');
        }

        $count = match (strtolower($xml->getName())) {
            'rss' => count($xml->channel->item ?? []),
            'feed' => count($xml->entry ?? []),
            'rdf' => count($xml->item ?? []),
            default => null,
        };

        if ($count === null) {
            return $this->failure('قالب فید شناخته نشد (RSS یا Atom نیست).');
        }

        if ($count === 0) {
            return ['ok' => true, 'count' => 0, 'message' => 'فید معتبر است ولی هیچ آیتمی ندارد.'];
        }

        return ['ok' => true, 'count' => $count, 'message' => "فید معتبر است؛ {$count} آیتم پیدا شد."];
    }

    /**
     * @return array{ok: bool, count: int, message: string}
     */
    private function failure(string $message): array
    {
        return ['ok' => false, 'count' => 0, 'message' => $message];
    }
}
