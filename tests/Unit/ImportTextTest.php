<?php

namespace Tests\Unit;

use App\Services\Import\ImportText;
use Tests\TestCase;

/** یکسان‌سازی متن ورود: ی/ک عربی، فاصله‌ها، HTML بدون دست‌زدن به تگ‌ها و تبدیل تاریخ UTC به وقت تهران */
class ImportTextTest extends TestCase
{
    public function test_letters_and_whitespace_are_normalized(): void
    {
        $this->assertSame('کتاب خوب', ImportText::line("  كتاب \u{00A0} خوب\n"));
        $this->assertSame('علی', ImportText::line('علي'));
        // نیم‌فاصله‌ی فارسی می‌ماند ولی نویسه‌های نامرئی دیگر نه
        $this->assertSame("می\u{200C}روم", ImportText::line("می\u{200C}\u{200B}روم"));
        $this->assertSame('ab', ImportText::line('<b>a</b>b'));
    }

    public function test_html_text_is_normalized_but_tags_and_attributes_stay(): void
    {
        $html = '<p class="كتاب">كتاب   خوب</p><a href="https://x.example/ي">لینك</a>';

        $this->assertSame('<p class="كتاب">کتاب خوب</p><a href="https://x.example/ي">لینک</a>', ImportText::html($html));
    }

    public function test_key_ignores_spaces_zwnj_and_arabic_letters(): void
    {
        $this->assertSame(ImportText::key('بین‌الملل'), ImportText::key('بین الملل'));
        $this->assertSame(ImportText::key('سياست'), ImportText::key('سیاست'));
    }

    public function test_dates_are_converted_from_utc_to_app_timezone(): void
    {
        $date = ImportText::date('2026-09-19T06:09:16.919Z');

        $this->assertSame('2026-09-19 09:39:16', $date?->format('Y-m-d H:i:s'));
        $this->assertNull(ImportText::date('not a date'));
        $this->assertNull(ImportText::date(''));
    }
}
