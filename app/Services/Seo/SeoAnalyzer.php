<?php

namespace App\Services\Seo;

use App\Support\PersianFormat;
use App\Support\Slug;

/**
 * تحلیل سئوی یک خبر (مشابه Yoast) و امتیاز ۰ تا ۱۰۰.
 *
 * چرا کلاس مستقل: نوار زنده‌ی فرم، ذخیره‌ی seo_score هنگام ذخیره خبر و بهینه‌ساز سئو همه از همین منطق استفاده می‌کنند
 * تا امتیاز در هیچ‌کجا با جای دیگر فرق نکند. هیچ وابستگی به Filament، پایگاه داده یا درخواست ندارد (فقط config آدرس سایت).
 *
 * امتیاز: مجموع وزن معیارهای قبول‌شده (مجموع وزن‌ها دقیقاً ۱۰۰ است).
 */
class SeoAnalyzer
{
    /** کمترین امتیاز برچسب «خوب» و «متوسط» */
    public const GOOD_FROM = 70;

    public const AVERAGE_FROM = 40;

    /** کلید معیارها (در seo_issues ذخیره می‌شود؛ تغییر نام آن‌ها فیلتر بهینه‌ساز را خراب می‌کند) */
    public const TITLE_LENGTH = 'title_length';

    public const KEYWORD_IN_TITLE = 'keyword_in_title';

    public const KEYWORD_IN_LEAD = 'keyword_in_lead';

    public const KEYWORD_IN_FIRST_PARAGRAPH = 'keyword_in_first_paragraph';

    public const KEYWORD_IN_SLUG = 'keyword_in_slug';

    public const SEO_TITLE_LENGTH = 'seo_title_length';

    public const SEO_DESCRIPTION_LENGTH = 'seo_description_length';

    public const BODY_LENGTH = 'body_length';

    public const KEYWORD_DENSITY = 'keyword_density';

    public const SUBHEADINGS = 'subheadings';

    public const IMAGE_ALT = 'image_alt';

    public const INTERNAL_LINK = 'internal_link';

    public const TAGS = 'tags';

    public const READABILITY = 'readability';

    /** @var array<string, int> وزن هر معیار؛ مجموع = ۱۰۰ */
    public const WEIGHTS = [
        self::TITLE_LENGTH => 6,
        self::KEYWORD_IN_TITLE => 10,
        self::KEYWORD_IN_LEAD => 6,
        self::KEYWORD_IN_FIRST_PARAGRAPH => 8,
        self::KEYWORD_IN_SLUG => 6,
        self::SEO_TITLE_LENGTH => 7,
        self::SEO_DESCRIPTION_LENGTH => 7,
        self::BODY_LENGTH => 12,
        self::KEYWORD_DENSITY => 8,
        self::SUBHEADINGS => 6,
        self::IMAGE_ALT => 8,
        self::INTERNAL_LINK => 5,
        self::TAGS => 5,
        self::READABILITY => 6,
    ];

    /** @var array<string, string> برچسب فارسی معیارها برای فیلتر بهینه‌ساز */
    public const LABELS = [
        self::TITLE_LENGTH => 'طول تیتر',
        self::KEYWORD_IN_TITLE => 'کلمه کلیدی در تیتر',
        self::KEYWORD_IN_LEAD => 'کلمه کلیدی در لید',
        self::KEYWORD_IN_FIRST_PARAGRAPH => 'کلمه کلیدی در پاراگراف اول',
        self::KEYWORD_IN_SLUG => 'کلمه کلیدی در نامک',
        self::SEO_TITLE_LENGTH => 'طول عنوان سئو',
        self::SEO_DESCRIPTION_LENGTH => 'طول توضیح سئو',
        self::BODY_LENGTH => 'طول متن',
        self::KEYWORD_DENSITY => 'تراکم کلمه کلیدی',
        self::SUBHEADINGS => 'میان‌تیتر',
        self::IMAGE_ALT => 'تصویر اصلی با متن جایگزین',
        self::INTERNAL_LINK => 'لینک داخلی',
        self::TAGS => 'برچسب‌ها',
        self::READABILITY => 'خوانایی (جمله‌های بلند)',
    ];

    public const TITLE_MIN = 30;

    public const TITLE_MAX = 70;

    public const SEO_TITLE_MIN = 30;

    public const SEO_TITLE_MAX = 60;

    public const SEO_DESCRIPTION_MIN = 70;

    public const SEO_DESCRIPTION_MAX = 160;

    public const BODY_MIN_WORDS = 300;

    public const DENSITY_MIN = 0.5;

    public const DENSITY_MAX = 2.5;

    public const MIN_TAGS = 2;

    /** جمله‌ی «خیلی بلند» بیش از این تعداد کلمه است */
    public const LONG_SENTENCE_WORDS = 30;

    /** حداکثر سهم جمله‌های خیلی بلند (درصد) برای قبول شدن خوانایی */
    public const LONG_SENTENCE_MAX_PERCENT = 20;

    public function analyze(SeoInput $input): SeoReport
    {
        $keyword = $this->normalize($input->focusKeyword);
        $title = $this->normalize($input->title);
        $lead = $this->normalize($input->lead);
        $bodyText = $this->plainText($input->bodyHtml);
        $firstParagraph = $this->normalize($this->firstParagraph($input->bodyHtml, $bodyText));
        $wordCount = $this->wordCount($bodyText);

        $checks = [
            $this->titleLength($input),
            $this->keywordCheck(self::KEYWORD_IN_TITLE, $keyword, str_contains($title, $keyword), 'کلمه کلیدی در تیتر آمده است.', 'کلمه کلیدی اصلی را در تیتر بیاورید.'),
            $this->keywordCheck(self::KEYWORD_IN_LEAD, $keyword, str_contains($lead, $keyword), 'کلمه کلیدی در لید آمده است.', 'کلمه کلیدی اصلی را در لید (خلاصه‌ی ابتدای خبر) بیاورید.'),
            $this->keywordCheck(self::KEYWORD_IN_FIRST_PARAGRAPH, $keyword, str_contains($firstParagraph, $keyword), 'کلمه کلیدی در پاراگراف اول آمده است.', 'کلمه کلیدی اصلی را در پاراگراف اول متن بیاورید.'),
            $this->keywordCheck(self::KEYWORD_IN_SLUG, $keyword, $this->keywordInSlug($input, $keyword), 'کلمه کلیدی در نامک آمده است.', 'کلمه کلیدی اصلی را در نامک (بخش انتهایی آدرس) بیاورید.'),
            $this->rangeCheck(self::SEO_TITLE_LENGTH, mb_strlen(trim($input->seoTitle)), self::SEO_TITLE_MIN, self::SEO_TITLE_MAX, 'عنوان سئو', 'نویسه'),
            $this->rangeCheck(self::SEO_DESCRIPTION_LENGTH, mb_strlen(trim($input->seoDescription)), self::SEO_DESCRIPTION_MIN, self::SEO_DESCRIPTION_MAX, 'توضیح سئو', 'نویسه'),
            $this->bodyLength($wordCount),
            $this->density($keyword, $bodyText, $wordCount),
            $this->subheadings($input->bodyHtml),
            $this->imageAlt($input),
            $this->internalLink($input->bodyHtml),
            $this->tags($input->tagCount),
            $this->readability($bodyText),
        ];

        $score = array_sum(array_map(fn (SeoCheck $check): int => $check->passed ? $check->weight : 0, $checks));

        return new SeoReport(min(100, max(0, $score)), $checks);
    }

    private function titleLength(SeoInput $input): SeoCheck
    {
        return $this->rangeCheck(self::TITLE_LENGTH, mb_strlen(trim($input->title)), self::TITLE_MIN, self::TITLE_MAX, 'تیتر', 'نویسه');
    }

    /** معیار «طول در بازه»؛ پیام وضعیت عدد فعلی را هم نشان می‌دهد */
    private function rangeCheck(string $key, int $length, int $min, int $max, string $subject, string $unit): SeoCheck
    {
        $passed = $length >= $min && $length <= $max;
        $range = PersianFormat::number($min).' تا '.PersianFormat::number($max).' '.$unit;
        $current = PersianFormat::number($length).' '.$unit;

        return new SeoCheck(
            $key,
            $passed,
            self::WEIGHTS[$key],
            $passed ? "طول {$subject} مناسب است ({$current})." : "طول {$subject} فعلاً {$current} است.",
            "طول {$subject} را بین {$range} نگه دارید.",
        );
    }

    /** معیار کلمه کلیدی؛ بدون کلمه کلیدی همه‌ی این معیارها رد می‌شوند و راهنما کلمه کلیدی را می‌خواهد */
    private function keywordCheck(string $key, string $keyword, bool $found, string $okMessage, string $advice): SeoCheck
    {
        if ($keyword === '') {
            return new SeoCheck($key, false, self::WEIGHTS[$key], 'کلمه کلیدی اصلی وارد نشده است.', 'ابتدا کلمه کلیدی اصلی را در فیلد «کلمه کلیدی اصلی» بنویسید.');
        }

        return new SeoCheck($key, $found, self::WEIGHTS[$key], $found ? $okMessage : 'کلمه کلیدی پیدا نشد.', $advice);
    }

    private function keywordInSlug(SeoInput $input, string $keyword): bool
    {
        if ($keyword === '') {
            return false;
        }

        $toSlug = fn (string $text): string => $input->locale === 'fa' ? Slug::persian($text) : Slug::english($text);
        // نامک خالی یعنی از تیتر ساخته می‌شود (همان رفتار ذخیره‌ی خبر)
        $slug = trim($input->slug) !== '' ? $toSlug($input->slug) : $toSlug($input->title);
        $keywordSlug = $toSlug($keyword);

        return $keywordSlug !== '' && str_contains($slug, $keywordSlug);
    }

    private function bodyLength(int $wordCount): SeoCheck
    {
        $passed = $wordCount >= self::BODY_MIN_WORDS;

        return new SeoCheck(
            self::BODY_LENGTH,
            $passed,
            self::WEIGHTS[self::BODY_LENGTH],
            $passed ? 'طول متن مناسب است ('.PersianFormat::number($wordCount).' کلمه).' : 'متن فعلاً '.PersianFormat::number($wordCount).' کلمه است.',
            'متن را به حداقل '.PersianFormat::number(self::BODY_MIN_WORDS).' کلمه برسانید.',
        );
    }

    private function density(string $keyword, string $bodyText, int $wordCount): SeoCheck
    {
        $key = self::KEYWORD_DENSITY;
        $advice = 'تراکم کلمه کلیدی را بین '.PersianFormat::number(self::DENSITY_MIN, 1).' و '.PersianFormat::number(self::DENSITY_MAX, 1).' درصد نگه دارید.';

        if ($keyword === '') {
            return new SeoCheck($key, false, self::WEIGHTS[$key], 'کلمه کلیدی اصلی وارد نشده است.', 'ابتدا کلمه کلیدی اصلی را در فیلد «کلمه کلیدی اصلی» بنویسید.');
        }

        if ($wordCount === 0) {
            return new SeoCheck($key, false, self::WEIGHTS[$key], 'متنی برای محاسبه‌ی تراکم نیست.', $advice);
        }

        $occurrences = substr_count($this->normalize($bodyText), $keyword);
        $keywordWords = max(1, $this->wordCount($keyword));
        $percent = round(($occurrences * $keywordWords / $wordCount) * 100, 1);
        $passed = $percent >= self::DENSITY_MIN && $percent <= self::DENSITY_MAX;

        $message = match (true) {
            $passed => 'تراکم کلمه کلیدی مناسب است ('.PersianFormat::number($percent, 1).' درصد).',
            $percent < self::DENSITY_MIN => 'تراکم کلمه کلیدی کم است ('.PersianFormat::number($percent, 1).' درصد).',
            default => 'تراکم کلمه کلیدی زیاد است ('.PersianFormat::number($percent, 1).' درصد).',
        };

        return new SeoCheck($key, $passed, self::WEIGHTS[$key], $message, $advice);
    }

    private function subheadings(string $html): SeoCheck
    {
        $passed = preg_match('/<h[2-4][\s>]/i', $html) === 1;

        return new SeoCheck(
            self::SUBHEADINGS,
            $passed,
            self::WEIGHTS[self::SUBHEADINGS],
            $passed ? 'متن میان‌تیتر دارد.' : 'متن میان‌تیتر ندارد.',
            'برای خوانایی و سئو، متن را با میان‌تیتر (عنوان ۲ یا ۳) بخش‌بندی کنید.',
        );
    }

    private function imageAlt(SeoInput $input): SeoCheck
    {
        $passed = $input->hasFeaturedImage && $input->hasFeaturedAlt;
        $message = match (true) {
            $passed => 'تصویر اصلی با متن جایگزین (alt) دارد.',
            ! $input->hasFeaturedImage => 'تصویر اصلی انتخاب نشده است.',
            default => 'تصویر اصلی متن جایگزین (alt) ندارد.',
        };

        return new SeoCheck(self::IMAGE_ALT, $passed, self::WEIGHTS[self::IMAGE_ALT], $message, 'تصویر اصلی را بگذارید و متن جایگزین (alt) آن را در تب «تنظیمات» بنویسید.');
    }

    private function internalLink(string $html): SeoCheck
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $passed = false;

        if (preg_match_all('/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1/is', $html, $matches) > 0) {
            foreach ($matches[2] as $href) {
                $href = trim(html_entity_decode($href));
                $linkHost = parse_url($href, PHP_URL_HOST);
                $isRelative = str_starts_with($href, '/') && ! str_starts_with($href, '//');

                if ($isRelative || ($host !== '' && is_string($linkHost) && strcasecmp($linkHost, $host) === 0)) {
                    $passed = true;
                    break;
                }
            }
        }

        return new SeoCheck(
            self::INTERNAL_LINK,
            $passed,
            self::WEIGHTS[self::INTERNAL_LINK],
            $passed ? 'متن لینک داخلی دارد.' : 'متن لینک داخلی ندارد.',
            'حداقل یک لینک به خبر یا صفحه‌ی مرتبط دیگر سایت در متن بگذارید.',
        );
    }

    private function tags(int $count): SeoCheck
    {
        $passed = $count >= self::MIN_TAGS;

        return new SeoCheck(
            self::TAGS,
            $passed,
            self::WEIGHTS[self::TAGS],
            $passed ? 'تعداد برچسب‌ها کافی است ('.PersianFormat::number($count).').' : 'تعداد برچسب‌ها '.PersianFormat::number($count).' است.',
            'حداقل '.PersianFormat::number(self::MIN_TAGS).' برچسب مرتبط برای خبر انتخاب کنید.',
        );
    }

    /** خوانایی: سهم جمله‌های خیلی بلند نباید از سقف بیشتر باشد */
    private function readability(string $bodyText): SeoCheck
    {
        $sentences = array_values(array_filter(
            array_map('trim', preg_split('/[.!?؟۔…\n]+/u', $bodyText) ?: []),
            fn (string $sentence): bool => $sentence !== '',
        ));

        $advice = 'جمله‌های بلندتر از '.PersianFormat::number(self::LONG_SENTENCE_WORDS).' کلمه را کوتاه یا به چند جمله تقسیم کنید.';

        if ($sentences === []) {
            return new SeoCheck(self::READABILITY, false, self::WEIGHTS[self::READABILITY], 'متنی برای بررسی خوانایی نیست.', $advice);
        }

        $long = count(array_filter($sentences, fn (string $sentence): bool => $this->wordCount($sentence) > self::LONG_SENTENCE_WORDS));
        $percent = (int) round(($long / count($sentences)) * 100);
        $passed = $percent <= self::LONG_SENTENCE_MAX_PERCENT;

        return new SeoCheck(
            self::READABILITY,
            $passed,
            self::WEIGHTS[self::READABILITY],
            $passed ? 'جمله‌های خیلی بلند کم است ('.PersianFormat::number($percent).' درصد).' : PersianFormat::number($percent).' درصد جمله‌ها خیلی بلند است.',
            $advice,
        );
    }

    /**
     * متن ساده‌ی HTML: پایان بلوک‌ها به خط جدید تبدیل می‌شود تا پاراگراف‌ها و جمله‌ها از هم جدا بمانند.
     */
    private function plainText(string $html): string
    {
        $withBreaks = (string) preg_replace('/<\/(p|h[1-6]|li|blockquote|div)>|<br\s*\/?>/i', "\n", $html);
        $text = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text));
    }

    /** متن اولین پاراگراف (اولین <p> غیرخالی؛ در نبودن آن اولین خط متن) */
    private function firstParagraph(string $html, string $plainText): string
    {
        if (preg_match_all('/<p\b[^>]*>(.*?)<\/p>/is', $html, $matches) > 0) {
            foreach ($matches[1] as $paragraph) {
                $text = trim(html_entity_decode(strip_tags($paragraph), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($text !== '') {
                    return $text;
                }
            }
        }

        foreach (explode("\n", $plainText) as $line) {
            if (trim($line) !== '') {
                return trim($line);
            }
        }

        return '';
    }

    private function wordCount(string $text): int
    {
        $words = preg_split('/[\s\x{00A0}]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? 0 : count($words);
    }

    /**
     * یکسان‌سازی برای مقایسه: حروف کوچک، «ي/ك» عربی، ارقام فارسی، نیم‌فاصله و فاصله‌های پیاپی، حذف اعراب.
     */
    private function normalize(string $text): string
    {
        $text = strtr($text, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', "\u{200C}" => ' ']);
        $text = strtr($text, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);

        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }
}
