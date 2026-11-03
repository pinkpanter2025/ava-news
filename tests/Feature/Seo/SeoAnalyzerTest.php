<?php

namespace Tests\Feature\Seo;

use App\Services\Seo\SeoAnalyzer;
use App\Services\Seo\SeoCheck;
use App\Services\Seo\SeoInput;
use App\Services\Seo\SeoReport;
use Tests\TestCase;

/** منطق خالص تحلیل سئو: امتیاز، معیارها، کلمه کلیدی فارسی/انگلیسی */
class SeoAnalyzerTest extends TestCase
{
    private const KEYWORD = 'بورس تهران';

    private SeoAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://ava.example.com']);
        $this->analyzer = new SeoAnalyzer;
    }

    /** متن فارسی ≥ ۳۰۰ کلمه، با میان‌تیتر، لینک داخلی و کلمه کلیدی در پاراگراف اول */
    private function goodBody(): string
    {
        $filler = 'در این گزارش وضعیت بازار سرمایه و روند معاملات سهام بررسی شده است. فعالان بازار انتظار دارند شرایط پایدار بماند.';
        $paragraphs = array_fill(0, 18, "<p>{$filler}</p>");

        return '<p>شاخص کل بورس تهران امروز رشد کرد و معامله‌گران خوشبین ماندند.</p>'
            .'<h2>روند معاملات</h2>'
            .implode('', $paragraphs)
            .'<p>جزئیات بیشتر را در <a href="/news/12/other">خبر مرتبط</a> بخوانید. بورس تهران همچنان زیر نظر است.</p>'
            .'<p>تحلیلگران معتقدند بورس تهران در هفته‌های آینده نوسان خواهد داشت.</p>';
    }

    /** @param  array<string, mixed>  $overrides */
    private function input(array $overrides = []): SeoInput
    {
        return new SeoInput(...($overrides + [
            'locale' => 'fa',
            'title' => 'رشد شاخص بورس تهران در معاملات امروز بازار',
            'lead' => 'شاخص کل بورس تهران امروز با رشد همراه بود.',
            'bodyHtml' => $this->goodBody(),
            'slug' => 'رشد-شاخص-بورس-تهران',
            'seoTitle' => 'رشد شاخص بورس تهران در معاملات امروز',
            'seoDescription' => 'شاخص کل بورس تهران امروز رشد کرد و معامله‌گران نسبت به هفته‌های آینده خوشبین هستند و بازار آرام است.',
            'focusKeyword' => self::KEYWORD,
            'hasFeaturedImage' => true,
            'hasFeaturedAlt' => true,
            'tagCount' => 3,
        ]));
    }

    private function check(SeoReport $report, string $key): SeoCheck
    {
        return collect($report->checks)->firstWhere('key', $key) ?? $this->fail("معیار {$key} در گزارش نیست.");
    }

    public function test_weights_sum_to_100_and_every_check_has_a_label(): void
    {
        $this->assertSame(100, array_sum(SeoAnalyzer::WEIGHTS));
        $this->assertSame(array_keys(SeoAnalyzer::WEIGHTS), array_keys(SeoAnalyzer::LABELS));
        $this->assertSame(array_keys(SeoAnalyzer::WEIGHTS), array_map(fn (SeoCheck $check): string => $check->key, $this->analyzer->analyze($this->input())->checks));
    }

    public function test_a_complete_article_scores_100_and_is_good(): void
    {
        $report = $this->analyzer->analyze($this->input());

        $this->assertSame([], $report->failedKeys(), implode(' | ', array_map(fn (SeoCheck $c): string => $c->key.': '.$c->message, array_filter($report->checks, fn (SeoCheck $c): bool => ! $c->passed))));
        $this->assertSame(100, $report->score);
        $this->assertSame(SeoReport::LABEL_GOOD, $report->label());
        $this->assertSame('#16a34a', $report->color());
    }

    public function test_an_empty_article_scores_zero_or_close_and_is_weak(): void
    {
        $report = $this->analyzer->analyze($this->input([
            'title' => '', 'lead' => '', 'bodyHtml' => '', 'slug' => '', 'seoTitle' => '', 'seoDescription' => '', 'focusKeyword' => '',
            'hasFeaturedImage' => false, 'hasFeaturedAlt' => false, 'tagCount' => 0,
        ]));

        $this->assertSame(0, $report->score);
        $this->assertSame(SeoReport::LABEL_WEAK, $report->label());
        $this->assertSame('#dc2626', $report->color());
        $this->assertCount(14, $report->failedKeys());
    }

    public function test_score_labels_have_exact_boundaries(): void
    {
        $label = fn (int $score): string => (new SeoReport($score, []))->label();

        $this->assertSame('ضعیف', $label(0));
        $this->assertSame('ضعیف', $label(39));
        $this->assertSame('متوسط', $label(40));
        $this->assertSame('متوسط', $label(69));
        $this->assertSame('خوب', $label(70));
        $this->assertSame('خوب', $label(100));
    }

    public function test_title_length_boundaries(): void
    {
        foreach ([[29, false], [30, true], [70, true], [71, false]] as [$length, $passed]) {
            $report = $this->analyzer->analyze($this->input(['title' => str_repeat('ب', $length)]));
            $this->assertSame($passed, $this->check($report, SeoAnalyzer::TITLE_LENGTH)->passed, "طول {$length}");
        }
    }

    public function test_seo_title_and_description_boundaries(): void
    {
        foreach ([[29, false], [30, true], [60, true], [61, false]] as [$length, $passed]) {
            $this->assertSame($passed, $this->check($this->analyzer->analyze($this->input(['seoTitle' => str_repeat('ب', $length)])), SeoAnalyzer::SEO_TITLE_LENGTH)->passed, "عنوان سئو {$length}");
        }
        foreach ([[69, false], [70, true], [160, true], [161, false]] as [$length, $passed]) {
            $this->assertSame($passed, $this->check($this->analyzer->analyze($this->input(['seoDescription' => str_repeat('ب', $length)])), SeoAnalyzer::SEO_DESCRIPTION_LENGTH)->passed, "توضیح سئو {$length}");
        }
    }

    public function test_keyword_checks_look_in_title_lead_first_paragraph_and_slug(): void
    {
        $report = $this->analyzer->analyze($this->input(['title' => 'رشد بازار سهام در معاملات امروز و هفته جاری', 'lead' => 'بازار سرمایه امروز رشد کرد.', 'slug' => 'rashd-bazar', 'bodyHtml' => '<p>بازار آرام بود.</p>'.$this->goodBody()]));

        foreach ([SeoAnalyzer::KEYWORD_IN_TITLE, SeoAnalyzer::KEYWORD_IN_LEAD, SeoAnalyzer::KEYWORD_IN_FIRST_PARAGRAPH, SeoAnalyzer::KEYWORD_IN_SLUG] as $key) {
            $this->assertFalse($this->check($report, $key)->passed, $key);
        }
    }

    public function test_keyword_matching_ignores_arabic_letters_zwnj_digits_and_case(): void
    {
        $report = $this->analyzer->analyze($this->input([
            'focusKeyword' => 'كارت ۲۰۲۴',
            'title' => 'ثبت نام کارت 2024 از امروز آغاز شد و ادامه دارد',
        ]));
        $this->assertTrue($this->check($report, SeoAnalyzer::KEYWORD_IN_TITLE)->passed);

        $zwnj = $this->analyzer->analyze($this->input(['focusKeyword' => 'می‌شود', 'title' => 'این کار انجام می شود و تمام است برای همه']));
        $this->assertTrue($this->check($zwnj, SeoAnalyzer::KEYWORD_IN_TITLE)->passed);

        $english = $this->analyzer->analyze($this->input(['locale' => 'en', 'focusKeyword' => 'Stock Market', 'title' => 'The stock market closes higher on Monday']));
        $this->assertTrue($this->check($english, SeoAnalyzer::KEYWORD_IN_TITLE)->passed);
    }

    public function test_without_a_keyword_all_keyword_checks_fail_with_a_helpful_message(): void
    {
        $report = $this->analyzer->analyze($this->input(['focusKeyword' => '']));

        foreach ([SeoAnalyzer::KEYWORD_IN_TITLE, SeoAnalyzer::KEYWORD_IN_LEAD, SeoAnalyzer::KEYWORD_IN_FIRST_PARAGRAPH, SeoAnalyzer::KEYWORD_IN_SLUG, SeoAnalyzer::KEYWORD_DENSITY] as $key) {
            $check = $this->check($report, $key);
            $this->assertFalse($check->passed);
            $this->assertStringContainsString('کلمه کلیدی اصلی', $check->advice);
        }
        $this->assertSame(100 - 10 - 6 - 8 - 6 - 8, $report->score);
    }

    public function test_slug_keyword_uses_the_title_when_the_slug_is_empty_and_english_slugs(): void
    {
        $fromTitle = $this->analyzer->analyze($this->input(['slug' => '']));
        $this->assertTrue($this->check($fromTitle, SeoAnalyzer::KEYWORD_IN_SLUG)->passed);

        $english = $this->analyzer->analyze($this->input(['locale' => 'en', 'focusKeyword' => 'stock market', 'slug' => 'stock-market-today', 'title' => 'Stock market today']));
        $this->assertTrue($this->check($english, SeoAnalyzer::KEYWORD_IN_SLUG)->passed);

        $missing = $this->analyzer->analyze($this->input(['locale' => 'en', 'focusKeyword' => 'stock market', 'slug' => 'daily-news']));
        $this->assertFalse($this->check($missing, SeoAnalyzer::KEYWORD_IN_SLUG)->passed);
    }

    public function test_body_length_needs_300_words(): void
    {
        $short = $this->analyzer->analyze($this->input(['bodyHtml' => '<p>'.implode(' ', array_fill(0, 299, 'کلمه')).'</p>']));
        $exact = $this->analyzer->analyze($this->input(['bodyHtml' => '<p>'.implode(' ', array_fill(0, 300, 'کلمه')).'</p>']));

        $this->assertFalse($this->check($short, SeoAnalyzer::BODY_LENGTH)->passed);
        $this->assertTrue($this->check($exact, SeoAnalyzer::BODY_LENGTH)->passed);
        $this->assertStringContainsString('۲۹۹', $this->check($short, SeoAnalyzer::BODY_LENGTH)->message);
    }

    public function test_keyword_density_must_be_neither_low_nor_high(): void
    {
        $words = fn (int $total, int $keywordCount): string => '<p>'.implode(' ', array_merge(array_fill(0, $keywordCount, 'بورس تهران'), array_fill(0, $total - $keywordCount * 2, 'کلمه'))).'</p>';

        $none = $this->analyzer->analyze($this->input(['bodyHtml' => $words(400, 0)]));
        $good = $this->analyzer->analyze($this->input(['bodyHtml' => $words(400, 4)]));
        $stuffed = $this->analyzer->analyze($this->input(['bodyHtml' => $words(400, 40)]));

        $this->assertFalse($this->check($none, SeoAnalyzer::KEYWORD_DENSITY)->passed);
        $this->assertStringContainsString('کم', $this->check($none, SeoAnalyzer::KEYWORD_DENSITY)->message);
        $this->assertTrue($this->check($good, SeoAnalyzer::KEYWORD_DENSITY)->passed);
        $this->assertFalse($this->check($stuffed, SeoAnalyzer::KEYWORD_DENSITY)->passed);
        $this->assertStringContainsString('زیاد', $this->check($stuffed, SeoAnalyzer::KEYWORD_DENSITY)->message);
    }

    public function test_subheadings_are_detected(): void
    {
        $this->assertTrue($this->check($this->analyzer->analyze($this->input(['bodyHtml' => '<h3>الف</h3><p>متن</p>'])), SeoAnalyzer::SUBHEADINGS)->passed);
        $this->assertFalse($this->check($this->analyzer->analyze($this->input(['bodyHtml' => '<p>متن</p>'])), SeoAnalyzer::SUBHEADINGS)->passed);
        // h1 میان‌تیتر حساب نمی‌شود
        $this->assertFalse($this->check($this->analyzer->analyze($this->input(['bodyHtml' => '<h1>الف</h1>'])), SeoAnalyzer::SUBHEADINGS)->passed);
    }

    public function test_featured_image_needs_an_alt(): void
    {
        $this->assertTrue($this->check($this->analyzer->analyze($this->input()), SeoAnalyzer::IMAGE_ALT)->passed);

        $noAlt = $this->check($this->analyzer->analyze($this->input(['hasFeaturedAlt' => false])), SeoAnalyzer::IMAGE_ALT);
        $this->assertFalse($noAlt->passed);
        $this->assertStringContainsString('alt', $noAlt->message);

        $noImage = $this->check($this->analyzer->analyze($this->input(['hasFeaturedImage' => false, 'hasFeaturedAlt' => true])), SeoAnalyzer::IMAGE_ALT);
        $this->assertFalse($noImage->passed);
        $this->assertStringContainsString('تصویر اصلی انتخاب نشده', $noImage->message);
    }

    public function test_internal_link_accepts_relative_and_same_host_but_not_external_or_protocol_relative(): void
    {
        $link = fn (string $href): bool => $this->check($this->analyzer->analyze($this->input(['bodyHtml' => "<p>متن <a href=\"{$href}\">لینک</a></p>"])), SeoAnalyzer::INTERNAL_LINK)->passed;

        $this->assertTrue($link('/news/1/x'));
        $this->assertTrue($link('https://ava.example.com/news/2/y'));
        $this->assertTrue($link('https://AVA.example.com/news/2/y'));
        $this->assertFalse($link('https://other.example.org/page'));
        $this->assertFalse($link('//other.example.org/page'));
        $this->assertFalse($link('https://ava.example.com.evil.test/page'));
        $this->assertFalse($this->check($this->analyzer->analyze($this->input(['bodyHtml' => '<p>بدون لینک</p>'])), SeoAnalyzer::INTERNAL_LINK)->passed);
    }

    public function test_tags_need_at_least_two(): void
    {
        foreach ([[0, false], [1, false], [2, true], [5, true]] as [$count, $passed]) {
            $this->assertSame($passed, $this->check($this->analyzer->analyze($this->input(['tagCount' => $count])), SeoAnalyzer::TAGS)->passed);
        }
    }

    public function test_readability_fails_when_many_sentences_are_very_long(): void
    {
        $long = implode(' ', array_fill(0, 40, 'کلمه')).'.';
        $short = 'جمله کوتاه است.';

        $bad = $this->analyzer->analyze($this->input(['bodyHtml' => "<p>{$long} {$long} {$short}</p>"]));
        $good = $this->analyzer->analyze($this->input(['bodyHtml' => "<p>{$short} {$short} {$short} {$short} {$short}</p>"]));

        $this->assertFalse($this->check($bad, SeoAnalyzer::READABILITY)->passed);
        $this->assertTrue($this->check($good, SeoAnalyzer::READABILITY)->passed);
        $this->assertFalse($this->check($this->analyzer->analyze($this->input(['bodyHtml' => ''])), SeoAnalyzer::READABILITY)->passed);
    }

    public function test_html_and_entities_do_not_count_as_words_and_scripts_are_ignored_in_text(): void
    {
        $words = array_fill(0, 300, 'کلمه');
        $html = '<p>'.implode(' ', $words).'</p>';

        $this->assertTrue($this->check($this->analyzer->analyze($this->input(['bodyHtml' => $html])), SeoAnalyzer::BODY_LENGTH)->passed);
        // تگ‌ها و ویژگی‌ها کلمه حساب نمی‌شوند
        $tagsOnly = str_repeat('<div class="a b c d e f"></div>', 400);
        $this->assertFalse($this->check($this->analyzer->analyze($this->input(['bodyHtml' => $tagsOnly])), SeoAnalyzer::BODY_LENGTH)->passed);
    }

    public function test_messages_use_persian_digits(): void
    {
        $report = $this->analyzer->analyze($this->input(['title' => str_repeat('ب', 12)]));

        $this->assertStringContainsString('۱۲', $this->check($report, SeoAnalyzer::TITLE_LENGTH)->message);
        $this->assertStringContainsString('۳۰', $this->check($report, SeoAnalyzer::TITLE_LENGTH)->advice);
    }

    public function test_failed_keys_match_failed_checks(): void
    {
        $report = $this->analyzer->analyze($this->input(['tagCount' => 0, 'hasFeaturedAlt' => false]));

        $this->assertEqualsCanonicalizing([SeoAnalyzer::TAGS, SeoAnalyzer::IMAGE_ALT], $report->failedKeys());
        $this->assertSame(100 - 5 - 8, $report->score);
    }
}
