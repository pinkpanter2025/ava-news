<?php

namespace Tests\Unit;

use App\Services\TextReplace\TextPattern;
use PHPUnit\Framework\TestCase;

/** هسته‌ی جستجو و جایگزینی: کل کلمه، حروف، ی/ک و سالم ماندن HTML */
class TextPatternTest extends TestCase
{
    public function test_plain_replace_counts_and_replaces_every_occurrence(): void
    {
        $pattern = new TextPattern('تهران', 'اصفهان');

        $this->assertSame(2, $pattern->count('تهران و باز هم تهران', false));
        $this->assertSame('اصفهان و باز هم اصفهان', $pattern->apply('تهران و باز هم تهران', false));
    }

    public function test_whole_word_skips_parts_of_longer_words_including_zwnj(): void
    {
        $pattern = new TextPattern('کتاب', 'دفتر', wholeWord: true);
        $text = "کتاب خوب، کتاب\u{200C}ها و کتابخانه.";

        $this->assertSame(1, $pattern->count($text, false));
        $this->assertSame("دفتر خوب، کتاب\u{200C}ها و کتابخانه.", $pattern->apply($text, false));
        $this->assertSame(3, (new TextPattern('کتاب', 'دفتر'))->count($text, false));
    }

    public function test_case_sensitivity_is_optional(): void
    {
        $this->assertSame(2, (new TextPattern('iran', 'Iran'))->count('Iran and iran', false));
        $this->assertSame(1, (new TextPattern('iran', 'Iran', caseSensitive: true))->count('Iran and iran', false));
    }

    public function test_arabic_and_persian_yeh_and_kaf_match_each_other(): void
    {
        $pattern = new TextPattern('کشتی', 'قایق');
        // «كشتي» با ک و ی عربی
        $this->assertSame('قایق و قایق', $pattern->apply('كشتي و کشتی', false));
    }

    public function test_html_tags_and_attributes_are_never_changed(): void
    {
        $html = '<p class="tehran"><a href="https://tehran.ir/tehran">tehran news</a> <img src="/tehran.jpg" alt="x"> in tehran</p>';
        $pattern = new TextPattern('tehran', 'isfahan');

        $this->assertSame(2, $pattern->count($html, true));
        $this->assertSame('<p class="tehran"><a href="https://tehran.ir/tehran">isfahan news</a> <img src="/tehran.jpg" alt="x"> in isfahan</p>', $pattern->apply($html, true));
    }

    public function test_replacement_text_cannot_inject_html_and_entities_are_matched(): void
    {
        $pattern = new TextPattern('A & B', '<script>x</script> $1');

        $html = '<p>A &amp; B and A&nbsp;&amp; B</p>';
        $this->assertSame(2, $pattern->count($html, true));
        $this->assertSame('<p>&lt;script&gt;x&lt;/script&gt; $1 and &lt;script&gt;x&lt;/script&gt; $1</p>', $pattern->apply($html, true));
        // در متن ساده همان‌طور که نوشته شده (متن ساده هنگام ذخیره در مدل پاک‌سازی می‌شود)
        $this->assertSame('<script>x</script> $1', $pattern->apply('A & B', false));
    }

    public function test_snippet_shows_text_before_and_after_with_marks(): void
    {
        $snippet = (new TextPattern('دلار', 'ارز'))->snippet('<p>قیمت <b>دلار</b> امروز</p>', true);

        $this->assertSame(['before' => 'قیمت ⟦دلار⟧ امروز', 'after' => 'قیمت ⟦ارز⟧ امروز'], $snippet);
    }
}
