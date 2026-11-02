<?php

namespace Tests\Feature\Services;

use App\Services\Content\ContentSanitizer;
use Tests\TestCase;

/** پاک‌سازی HTML ذخیره‌شده: حذف کد خطرناک، حفظ تگ‌های مجاز و قواعد لینک و تصویر */
class ContentSanitizerTest extends TestCase
{
    private ContentSanitizer $sanitizer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://ava.test']);
        $this->sanitizer = new ContentSanitizer;
    }

    public function test_dangerous_markup_is_removed(): void
    {
        $dirty = '<p onclick="steal()" style="color:red">متن</p>'
            .'<script>alert(1)</script>'
            .'<img src="x" onerror="alert(2)">'
            .'<iframe src="https://evil.test"></iframe>'
            .'<style>body{display:none}</style>'
            .'<svg onload="alert(3)"><circle/></svg>'
            .'<form action="https://evil.test"><input name="p"></form>'
            .'<object data="x"></object>'
            .'<a href="javascript:alert(4)">js</a>'
            .'<a href="data:text/html;base64,AAAA">data</a>';

        $clean = $this->sanitizer->html($dirty);

        foreach (['<script', 'alert(', 'onerror', 'onclick', 'onload', '<iframe', '<style', 'display:none', '<svg', '<form', '<input', '<object', 'javascript:', 'data:', 'style='] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $clean, "{$forbidden} باید پاک شود");
        }
        $this->assertStringContainsString('<p>متن</p>', $clean);
    }

    public function test_allowed_tags_are_kept(): void
    {
        $html = '<h2>سرتیتر</h2><h3>زیرتیتر</h3><p>متن <strong>پررنگ</strong> <em>کج</em> <b>b</b> <i>i</i> <u>زیرخط</u><br />خط بعد</p>'
            .'<blockquote><p>نقل</p></blockquote><ul><li>یک</li></ul><ol><li>دو</li></ol>';

        $this->assertSame($html, $this->sanitizer->html($html));
    }

    public function test_unknown_wrapper_tags_keep_their_text_but_lose_the_tag(): void
    {
        $this->assertSame('متن داخل div', $this->sanitizer->html('<div class="x"><span>متن داخل div</span></div>'));
    }

    public function test_external_links_get_rel_and_internal_links_do_not(): void
    {
        $clean = $this->sanitizer->html(
            '<a href="https://evil.test/x" target="_blank" rel="opener">خارجی</a> '
            .'<a href="//cdn.evil.test/y">پروتکل‌نسبی</a> '
            .'<a href="https://ava.test/news/1" rel="nofollow">داخلی مطلق</a> '
            .'<a href="https://www.ava.test/news/2">داخلی با www</a> '
            .'<a href="/about">داخلی نسبی</a> '
            .'<a href="mailto:desk@ava.test">ایمیل</a>'
        );

        $this->assertStringContainsString('<a href="https://evil.test/x" target="_blank" rel="noopener nofollow">', $clean);
        $this->assertStringContainsString('<a href="//cdn.evil.test/y" rel="noopener nofollow">', $clean);
        $this->assertStringContainsString('<a href="https://ava.test/news/1">', $clean);
        $this->assertStringContainsString('<a href="https://www.ava.test/news/2">', $clean);
        $this->assertStringContainsString('<a href="/about">', $clean);
        $this->assertStringContainsString('<a href="mailto:desk@ava.test">', $clean);
        $this->assertSame(2, substr_count($clean, 'rel="noopener nofollow"'));
        $this->assertStringNotContainsString('opener"', str_replace('noopener', '', $clean));
    }

    public function test_only_blank_target_is_kept(): void
    {
        $clean = $this->sanitizer->html('<a href="/a" target="_top">a</a>');

        $this->assertStringNotContainsString('target', $clean);
    }

    public function test_images_are_limited_to_internal_storage_paths(): void
    {
        $clean = $this->sanitizer->html(
            '<img src="https://ava.test/storage/media/2026/11/a.webp" data-id="media/2026/11/a.webp" alt="الف" width="100" height="x" class="big" onerror="x()">'
            .'<img src="/storage/media/b.webp">'
            .'<img src="https://evil.test/track.png">'
            .'<img src="//evil.test/track.png">'
            .'<img src="data:image/png;base64,AAAA">'
            .'<img src="/storage/../.env">'
            .'<img src="media/relative.webp">'
            .'<img alt="بدون src">'
        );

        // آدرس مطلق خودی نسبی می‌شود و ویژگی‌های غیرمجاز یا نامعتبر می‌افتند
        $this->assertStringContainsString('<img src="/storage/media/2026/11/a.webp" alt="الف" width="100">', $clean);
        $this->assertStringContainsString('<img src="/storage/media/b.webp">', $clean);
        $this->assertSame(2, substr_count($clean, '<img'));
        foreach (['evil.test', 'data:', '.env', 'relative.webp', 'data-id', 'class=', 'height='] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $clean);
        }
    }

    public function test_sanitizing_is_idempotent_and_long_text_survives(): void
    {
        $dirty = '<p>x<script>1</script></p><a href="https://evil.test">l</a><img src="/storage/a.webp">';
        $once = $this->sanitizer->html($dirty);

        $this->assertSame($once, $this->sanitizer->html($once));

        // سقف پیش‌فرض کتابخانه ۲۰ هزار نویسه است و متن بلندتر را کاملاً خالی می‌کرد
        $long = '<p>'.str_repeat('الف', 60_000).'</p>';
        $this->assertSame($long, $this->sanitizer->html($long));
    }

    public function test_plain_text_has_no_tags_or_angle_brackets(): void
    {
        $this->assertSame('لید a & b', $this->sanitizer->plainText('<b>لید</b><script>alert(1)</script> a &amp; b'));
        $this->assertSame('script', $this->sanitizer->plainText('&lt;script&gt;'));
        $this->assertSame('', $this->sanitizer->plainText('<style>p{}</style>'));
    }
}
