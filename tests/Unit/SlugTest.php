<?php

namespace Tests\Unit;

use App\Support\ReadingTime;
use App\Support\Slug;
use PHPUnit\Framework\TestCase;

/** نامک فارسی/انگلیسی و زمان مطالعه (بدون دیتابیس) */
class SlugTest extends TestCase
{
    public function test_arabic_letters_are_normalized_to_persian(): void
    {
        $this->assertSame('علی-و-کتاب', Slug::persian('علي و كتاب'));
    }

    public function test_zwnj_and_spaces_become_dashes_and_punctuation_is_removed(): void
    {
        $this->assertSame('می-خواهم-بروم', Slug::persian('می‌خواهم  بروم!؟،؛.:'));
        $this->assertSame('a-b', Slug::persian('a_b'));
        $this->assertSame('خبر-فوری-12', Slug::persian('«خبر» فوری ۱۲'));
    }

    public function test_kashida_and_diacritics_are_dropped_and_dashes_collapsed(): void
    {
        $this->assertSame('محمد-رضا', Slug::persian('مُحَمَّد -- ـ رضا'));
        $this->assertSame('', Slug::persian('!!! ???'));
    }

    public function test_english_slug_uses_latin_letters_only(): void
    {
        $this->assertSame('breaking-news-today', Slug::english('Breaking News, Today!'));
    }

    public function test_slug_length_is_limited(): void
    {
        $this->assertLessThanOrEqual(Slug::MAX_LENGTH, mb_strlen(Slug::persian(str_repeat('کلمه ', 100))));
        $this->assertStringEndsNotWith('-', Slug::persian(str_repeat('کلمه ', 100)));
    }

    public function test_unique_adds_numeric_suffix_until_free(): void
    {
        $taken = ['خبر', 'خبر-2', 'خبر-3'];
        $exists = fn (string $slug): bool => in_array($slug, $taken, true);

        $this->assertSame('خبر-4', Slug::unique('خبر', $exists));
        $this->assertSame('تازه', Slug::unique('تازه', $exists));
        $this->assertSame('', Slug::unique('', $exists));
    }

    public function test_reading_time_strips_tags_and_has_minimum_of_one_minute(): void
    {
        $this->assertSame(1, ReadingTime::minutes(''));
        $this->assertSame(1, ReadingTime::minutes('<p>کوتاه</p>'));
        // تگ‌ها کلمه حساب نمی‌شوند: ۲۰۰ کلمه دقیقاً ۱ دقیقه و ۲۰۱ کلمه ۲ دقیقه
        $words200 = '<p>'.implode(' ', array_fill(0, 200, 'واژه')).'</p>';
        $this->assertSame(1, ReadingTime::minutes($words200));
        $this->assertSame(2, ReadingTime::minutes($words200.'<p><b>یک</b></p>'));
        // کلمات مجاور بین دو تگ به هم نمی‌چسبند
        $this->assertSame(1, ReadingTime::minutes('<p>الف</p><p>ب</p>'));
    }
}
