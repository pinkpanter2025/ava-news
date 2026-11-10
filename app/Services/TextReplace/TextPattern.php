<?php

namespace App\Services\TextReplace;

/**
 * الگوی جستجو و جایگزینی ابزار «جایگزینی متن».
 *
 * - ی/ک عربی و فارسی در جستجو یکی حساب می‌شوند (متن واردشده از منابع مختلف هر دو شکل را دارد)؛ متن جایگزین همان‌طور
 *   که مدیر نوشته درج می‌شود.
 * - «کل کلمه»: پیش و پس از مورد پیدا شده حرف، عدد، اعراب یا نیم‌فاصله نباشد (پس «کتاب» در «کتاب‌ها» پیدا نمی‌شود).
 * - در HTML فقط متن قابل نمایش عوض می‌شود: تگ‌ها و ویژگی‌ها (لینک، کلاس، آدرس تصویر) دست نمی‌خورند و متن جایگزین
 *   escape می‌شود تا نتواند HTML تازه بسازد.
 */
final class TextPattern
{
    private const WORD_CHAR = '\p{L}\p{N}\p{M}_\x{200C}';

    /** حروفی که شکل عربی و فارسی دارند ← کلاس هم‌ارز */
    private const EQUIVALENTS = [
        'ی' => '[یيى]', 'ي' => '[یيى]', 'ى' => '[یيى]',
        'ک' => '[کك]', 'ك' => '[کك]',
    ];

    private readonly string $plainRegex;

    private readonly string $htmlRegex;

    public function __construct(
        public readonly string $find,
        public readonly string $replace,
        public readonly bool $wholeWord = false,
        public readonly bool $caseSensitive = false,
    ) {
        $this->plainRegex = $this->build($find, false);
        // در HTML همان متن به‌صورت encode‌شده (&amp; و &lt;) ذخیره شده است؛ فاصله ممکن است &nbsp; باشد
        $this->htmlRegex = $this->build(htmlspecialchars($find, ENT_NOQUOTES | ENT_HTML5, 'UTF-8'), true);
    }

    public function isEmpty(): bool
    {
        return trim($this->find) === '';
    }

    /** شمار موارد پیدا شده در یک مقدار */
    public function count(string $value, bool $html): int
    {
        if ($this->isEmpty() || $value === '') {
            return 0;
        }

        if (! $html) {
            return (int) preg_match_all($this->plainRegex, $value);
        }

        $count = 0;
        foreach ($this->textSegments($value) as [$segment, $isText]) {
            if ($isText) {
                $count += (int) preg_match_all($this->htmlRegex, $segment);
            }
        }

        return $count;
    }

    /** متن پس از جایگزینی؛ در HTML فقط بخش‌های متنی (بیرون از تگ‌ها) */
    public function apply(string $value, bool $html): string
    {
        if ($this->isEmpty() || $value === '') {
            return $value;
        }

        if (! $html) {
            return $this->replaceWith($this->plainRegex, $value, $this->replace);
        }

        $escaped = htmlspecialchars($this->replace, ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
        $result = '';
        foreach ($this->textSegments($value) as [$segment, $isText]) {
            $result .= $isText ? $this->replaceWith($this->htmlRegex, $segment, $escaped) : $segment;
        }

        return $result;
    }

    /**
     * تکه‌ای از متن قابل نمایش دور اولین مورد، برای پیش‌نمایش (قبل و بعد).
     *
     * @return array{before: string, after: string}|null
     */
    public function snippet(string $value, bool $html, int $radius = 45): ?array
    {
        $visible = $html ? trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) : $value;

        if (preg_match($this->plainRegex, $visible, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $offset = mb_strlen(substr($visible, 0, $match[0][1]));
        $length = mb_strlen($match[0][0]);
        $start = max(0, $offset - $radius);
        $prefix = ($start > 0 ? '…' : '').mb_substr($visible, $start, $offset - $start);
        $end = $offset + $length;
        $suffix = mb_substr($visible, $end, $radius).($end + $radius < mb_strlen($visible) ? '…' : '');

        return [
            'before' => $prefix.'⟦'.$match[0][0].'⟧'.$suffix,
            'after' => $prefix.'⟦'.$this->replace.'⟧'.$suffix,
        ];
    }

    private function build(string $find, bool $html): string
    {
        $parts = '';
        foreach (mb_str_split($find) as $char) {
            if (isset(self::EQUIVALENTS[$char])) {
                $parts .= self::EQUIVALENTS[$char];
            } elseif ($html && preg_match('/\s/u', $char) === 1) {
                $parts .= '(?:\s|\x{00A0}|&nbsp;|&#160;)';
            } else {
                $parts .= preg_quote($char, '/');
            }
        }

        if ($this->wholeWord) {
            $parts = '(?<!['.self::WORD_CHAR.'])'.$parts.'(?!['.self::WORD_CHAR.'])';
        }

        return '/'.$parts.'/u'.($this->caseSensitive ? '' : 'i');
    }

    /** callback به‌جای رشته‌ی جایگزین تا «$1» یا «\\1» در متن مدیر معنی خاص پیدا نکند */
    private function replaceWith(string $regex, string $subject, string $replacement): string
    {
        return (string) preg_replace_callback($regex, fn (): string => $replacement, $subject);
    }

    /**
     * HTML به تکه‌های «تگ» و «متن» شکسته می‌شود. محتوای script و style (که پاک‌ساز اصلاً نگه نمی‌دارد) و
     * توضیح‌های HTML هم متن قابل نمایش حساب نمی‌شوند.
     *
     * @return list<array{0: string, 1: bool}>
     */
    private function textSegments(string $html): array
    {
        $parts = preg_split('/(<!--.*?-->|<script\b.*?<\/script\s*>|<style\b.*?<\/style\s*>|<[^>]*>)/isu', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return [[$html, false]];
        }

        return array_map(fn (string $part): array => [$part, ! str_starts_with($part, '<')], $parts);
    }
}
