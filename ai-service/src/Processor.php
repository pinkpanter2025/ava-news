<?php

declare(strict_types=1);

namespace AvaAi;

use AvaAi\Providers\Provider;
use AvaAi\Providers\ProviderException;

/**
 * بازنویسی یک خبر خام: ساخت پرامپت، فراخوانی ارائه‌دهنده و اعتبارسنجی خروجی JSON.
 *
 * خروجی همیشه یک شکل ثابت دارد، هر ارائه‌دهنده‌ای که باشد. HTML خروجی فقط فهرست تگ‌های مجاز را نگه می‌دارد
 * (سایت اصلی هم دوباره پاک‌سازی می‌کند؛ این لایه‌ی اول است).
 */
final class Processor
{
    /** @var list<string> کلیدهای الزامی خروجی */
    public const REQUIRED = ['title', 'lead', 'body_html', 'seo_title', 'seo_description', 'focus_keyword'];

    /** نوع کار: بازنویسی کامل خبر خام (پیش‌فرض) یا فقط پیشنهاد سئو برای خبر نوشته‌شده */
    public const TASK_REWRITE = 'rewrite';

    public const TASK_SEO = 'seo';

    private const ALLOWED_TAGS = '<p><h2><h3><ul><ol><li><strong><em><blockquote><br>';

    private const MAX_TOKENS = 4096;

    private const SYSTEM = <<<'TXT'
You are the editor of a Persian news website. Rewrite the given raw news item COMPLETELY in your own words in fluent, neutral, professional Persian.
Rules:
- Do not copy sentences from the source. Do not mention the source, the news agency, or any link. Do not use images or image tags.
- Keep every fact accurate; never invent facts, quotes, numbers or names.
- body_html: 3-6 short paragraphs using only these tags: p, h2, h3, ul, ol, li, strong, em, blockquote.
- Pick category_slug ONLY from the given CATEGORIES list (use the "slug" value), or an empty string if none fits.
- tags: up to 5 short Persian tags.
- seo_title up to 60 characters; seo_description up to 155 characters; focus_keyword is one short Persian phrase that appears in the title.
- kicker is an OPTIONAL very short Persian label shown above the title (up to 60 characters, for example the topic or report type); use an empty string if nothing natural fits.
- Also give an English version: title_en, lead_en, body_en_html (same tag rules) and optionally kicker_en.
Reply with ONE JSON object only, with exactly these keys:
title, kicker, lead, body_html, category_slug, tags, seo_title, seo_description, focus_keyword, title_en, kicker_en, lead_en, body_en_html.
TXT;

    private const SEO_SYSTEM = <<<'TXT'
You are the SEO editor of a news website. You are given an ALREADY WRITTEN news article. Suggest SEO metadata for it; never rewrite or change the article and never invent facts.
Rules:
- Write every value in the language given by LANGUAGE (fa = Persian, en = English).
- seo_title up to 60 characters and contains the focus keyword; seo_description 70-155 characters, accurate, not clickbait, contains the focus keyword once.
- focus_keyword is one short phrase (1-4 words) that really appears in the article.
- slug: a short URL slug made of the main words of the title (words separated by hyphens, no punctuation).
- tags: up to 5 short tags (proper names and key topics); do not repeat EXISTING_TAGS.
- image_alt: a short factual description (up to 120 characters) of what a photo for this news would show; empty string if you cannot tell.
Reply with ONE JSON object only, with exactly these keys: seo_title, seo_description, focus_keyword, slug, tags, image_alt.
TXT;

    /**
     * @param  array<string, mixed>  $payload  {source: {title, body}, categories: list<{slug,name}>}
     * @return array{result: array<string, mixed>, tokens_in: int, tokens_out: int}
     *
     * @throws ProviderException
     */
    public function process(Provider $provider, string $model, array $payload): array
    {
        $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
        $title = trim((string) ($source['title'] ?? ''));
        $body = mb_substr(trim((string) ($source['body'] ?? '')), 0, 12000);

        if ($title === '') {
            throw new ProviderException('تیتر خبر خام خالی است.');
        }

        if (($payload['task'] ?? self::TASK_REWRITE) === self::TASK_SEO) {
            return $this->suggestSeo($provider, $model, $payload, $title, $body);
        }

        $categories = is_array($payload['categories'] ?? null) ? array_values($payload['categories']) : [];
        $instructions = trim((string) ($payload['instructions'] ?? ''));
        $system = self::SYSTEM.($instructions === '' ? '' : '

Additional editor instructions from the site (follow them, but keep the JSON format):
'.mb_substr($instructions, 0, 16000));
        $user = "TITLE: {$title}\nCATEGORIES: ".json_encode($categories, JSON_UNESCAPED_UNICODE)."\nBODY:\n{$body}";

        $response = $provider->complete($system, $user, $model, self::MAX_TOKENS);

        try {
            $result = $this->parse($response['text']);
        } catch (ProviderException $exception) {
            // هزینه‌ی همین تلاش حتی با خروجی خراب مصرف شده است؛ سایت آن را ثبت می‌کند
            throw new ProviderException($exception->getMessage().' (توکن‌ها: '.$response['tokens_in'].'/'.$response['tokens_out'].')');
        }

        return ['result' => $result, 'tokens_in' => $response['tokens_in'], 'tokens_out' => $response['tokens_out']];
    }

    /**
     * پیشنهاد سئو برای خبر نوشته‌شده (فقط همین چند کلید؛ هیچ متنی بازنویسی نمی‌شود).
     *
     * @param  array<string, mixed>  $payload
     * @return array{result: array<string, mixed>, tokens_in: int, tokens_out: int}
     *
     * @throws ProviderException
     */
    private function suggestSeo(Provider $provider, string $model, array $payload, string $title, string $body): array
    {
        $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
        $locale = ($payload['locale'] ?? 'fa') === 'en' ? 'en' : 'fa';
        $tags = is_array($source['tags'] ?? null) ? array_slice(array_values(array_filter($source['tags'], 'is_string')), 0, 20) : [];
        $instructions = trim((string) ($payload['instructions'] ?? ''));
        $system = self::SEO_SYSTEM.($instructions === '' ? '' : "\n\nAdditional editor instructions from the site (follow them, but keep the JSON format):\n".mb_substr($instructions, 0, 16000));
        $user = "TASK: seo\nLANGUAGE: {$locale}\nTITLE: {$title}\nLEAD: ".mb_substr(trim((string) ($source['lead'] ?? '')), 0, 600)."\nEXISTING_TAGS: ".json_encode($tags, JSON_UNESCAPED_UNICODE)."\nBODY:\n{$body}";

        $response = $provider->complete($system, $user, $model, 1024);

        try {
            $result = $this->parseSeo($response['text']);
        } catch (ProviderException $exception) {
            // هزینه‌ی همین تلاش مصرف شده است؛ سایت آن را ثبت می‌کند
            throw new ProviderException($exception->getMessage().' (توکن‌ها: '.$response['tokens_in'].'/'.$response['tokens_out'].')');
        }

        return ['result' => $result, 'tokens_in' => $response['tokens_in'], 'tokens_out' => $response['tokens_out']];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ProviderException
     */
    public function parseSeo(string $text): array
    {
        $text = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
        $data = json_decode($text, true);

        if (! is_array($data)) {
            throw new ProviderException('خروجی ارائه‌دهنده JSON معتبر نیست.');
        }

        $string = fn (string $key, int $max): string => is_string($data[$key] ?? null) ? mb_substr(trim(strip_tags($data[$key])), 0, $max) : '';
        $tags = [];
        foreach (is_array($data['tags'] ?? null) ? $data['tags'] : [] as $tag) {
            if (is_string($tag) && trim($tag) !== '' && count($tags) < 5) {
                $tags[] = mb_substr(trim(strip_tags($tag)), 0, 40);
            }
        }

        $result = [
            'seo_title' => $string('seo_title', 70),
            'seo_description' => $string('seo_description', 170),
            'focus_keyword' => $string('focus_keyword', 80),
            'slug' => $string('slug', 120),
            'tags' => $tags,
            'image_alt' => $string('image_alt', 255),
        ];

        if ($result['seo_title'] === '' && $result['seo_description'] === '' && $result['focus_keyword'] === '') {
            throw new ProviderException('خروجی ارائه‌دهنده هیچ پیشنهاد سئویی ندارد.');
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ProviderException
     */
    public function parse(string $text): array
    {
        $text = trim($text);
        // بعضی مدل‌ها JSON را داخل ```json قرار می‌دهند
        $text = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text);
        $data = json_decode($text, true);

        if (! is_array($data)) {
            throw new ProviderException('خروجی ارائه‌دهنده JSON معتبر نیست.');
        }

        foreach (self::REQUIRED as $key) {
            if (! isset($data[$key]) || ! is_string($data[$key]) || trim($data[$key]) === '') {
                throw new ProviderException('در خروجی ارائه‌دهنده کلید «'.$key.'» نیست.');
            }
        }

        $tags = [];
        foreach (is_array($data['tags'] ?? null) ? $data['tags'] : [] as $tag) {
            if (is_string($tag) && trim($tag) !== '' && count($tags) < 5) {
                $tags[] = mb_substr(trim($tag), 0, 40);
            }
        }

        return [
            'title' => mb_substr(trim($data['title']), 0, 250),
            // روتیتر اختیاری است؛ نبودنش خطا نیست
            'kicker' => is_string($data['kicker'] ?? null) ? mb_substr(trim($data['kicker']), 0, 100) : '',
            'lead' => mb_substr(trim($data['lead']), 0, 500),
            'body_html' => strip_tags($data['body_html'], self::ALLOWED_TAGS),
            'category_slug' => is_string($data['category_slug'] ?? null) ? trim($data['category_slug']) : '',
            'tags' => $tags,
            'seo_title' => mb_substr(trim($data['seo_title']), 0, 70),
            'seo_description' => mb_substr(trim($data['seo_description']), 0, 170),
            'focus_keyword' => mb_substr(trim($data['focus_keyword']), 0, 80),
            'title_en' => is_string($data['title_en'] ?? null) ? mb_substr(trim($data['title_en']), 0, 250) : '',
            'kicker_en' => is_string($data['kicker_en'] ?? null) ? mb_substr(trim($data['kicker_en']), 0, 100) : '',
            'lead_en' => is_string($data['lead_en'] ?? null) ? mb_substr(trim($data['lead_en']), 0, 500) : '',
            'body_en_html' => is_string($data['body_en_html'] ?? null) ? strip_tags($data['body_en_html'], self::ALLOWED_TAGS) : '',
        ];
    }
}
