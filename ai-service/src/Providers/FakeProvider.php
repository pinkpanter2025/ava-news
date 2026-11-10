<?php

declare(strict_types=1);

namespace AvaAi\Providers;

/**
 * ارائه‌دهنده‌ی آزمایشی (پیش‌فرض توسعه): خروجی قطعی از روی تیتر منبع، بدون شبکه و بدون هزینه.
 * با همان ساختار JSON واقعی پاسخ می‌دهد تا کل خط تولید بدون کلید واقعی آزمایش شود.
 */
final class FakeProvider implements Provider
{
    public function name(): string
    {
        return 'fake';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function complete(string $system, string $user, string $model, int $maxTokens): array
    {
        if (str_starts_with($user, 'TASK: seo')) {
            return $this->seo($user);
        }

        // تیتر منبع از متن کاربر (خط «TITLE: ...»)
        $title = preg_match('/^TITLE:\s*(.+)$/mu', $user, $match) === 1 ? trim($match[1]) : 'خبر آزمایشی';
        $slug = preg_match('/^CATEGORIES:\s*(.+)$/mu', $user, $categories) === 1 ? (string) (json_decode($categories[1], true)[0]['slug'] ?? '') : '';
        $short = mb_substr($title, 0, 80);

        $result = [
            'title' => 'بازنویسی آزمایشی: '.$short,
            'kicker' => 'گزارش آزمایشی',
            'lead' => 'این لید آزمایشی است و از روی تیتر «'.$short.'» ساخته شده است.',
            'body_html' => '<p>این متن آزمایشی برای خبر «'.htmlspecialchars($short, ENT_QUOTES).'» ساخته شده و محتوای واقعی ندارد.</p><p>بند دوم آزمایشی برای دیدن ظاهر خبر در صف تأیید.</p>',
            'category_slug' => $slug,
            'tags' => ['آزمایشی', 'خودکار'],
            'seo_title' => mb_substr('آزمایشی: '.$short, 0, 60),
            'seo_description' => mb_substr('توضیح سئوی آزمایشی برای '.$short, 0, 155),
            'focus_keyword' => 'آزمایشی',
            'title_en' => 'Test rewrite '.substr(md5($title), 0, 8),
            'kicker_en' => 'Test report',
            'lead_en' => 'A deterministic test lead.',
            'body_en_html' => '<p>Deterministic test body for the demo pipeline.</p>',
        ];

        $text = (string) json_encode($result, JSON_UNESCAPED_UNICODE);

        return ['text' => $text, 'tokens_in' => (int) (strlen($user) / 4), 'tokens_out' => (int) (strlen($text) / 4)];
    }

    /** @return array{text: string, tokens_in: int, tokens_out: int} پیشنهاد سئوی قطعی از روی تیتر */
    private function seo(string $user): array
    {
        $title = preg_match('/^TITLE:\s*(.+)$/mu', $user, $match) === 1 ? trim($match[1]) : 'خبر آزمایشی';
        $short = mb_substr($title, 0, 50);
        $text = (string) json_encode([
            'seo_title' => mb_substr('پیشنهاد: '.$short, 0, 60),
            'seo_description' => mb_substr('توضیح سئوی پیشنهادیِ آزمایشی برای خبر «'.$short.'» که از روی تیتر ساخته شده است.', 0, 155),
            'focus_keyword' => mb_substr($short, 0, 20),
            'slug' => str_replace(' ', '-', mb_substr($short, 0, 40)),
            'tags' => ['پیشنهادی', 'آزمایشی'],
            'image_alt' => 'تصویر آزمایشی مرتبط با '.$short,
        ], JSON_UNESCAPED_UNICODE);

        return ['text' => $text, 'tokens_in' => (int) (strlen($user) / 4), 'tokens_out' => (int) (strlen($text) / 4)];
    }
}
