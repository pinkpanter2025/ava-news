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
- Also give an English version: title_en, lead_en, body_en_html (same tag rules).
Reply with ONE JSON object only, with exactly these keys:
title, lead, body_html, category_slug, tags, seo_title, seo_description, focus_keyword, title_en, lead_en, body_en_html.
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
            'lead' => mb_substr(trim($data['lead']), 0, 500),
            'body_html' => strip_tags($data['body_html'], self::ALLOWED_TAGS),
            'category_slug' => is_string($data['category_slug'] ?? null) ? trim($data['category_slug']) : '',
            'tags' => $tags,
            'seo_title' => mb_substr(trim($data['seo_title']), 0, 70),
            'seo_description' => mb_substr(trim($data['seo_description']), 0, 170),
            'focus_keyword' => mb_substr(trim($data['focus_keyword']), 0, 80),
            'title_en' => is_string($data['title_en'] ?? null) ? mb_substr(trim($data['title_en']), 0, 250) : '',
            'lead_en' => is_string($data['lead_en'] ?? null) ? mb_substr(trim($data['lead_en']), 0, 500) : '',
            'body_en_html' => is_string($data['body_en_html'] ?? null) ? strip_tags($data['body_en_html'], self::ALLOWED_TAGS) : '',
        ];
    }
}
