<?php

namespace App\Support;

/** محاسبه زمان مطالعه خبر از متن (HTML ویرایشگر) */
final class ReadingTime
{
    /** سرعت متوسط مطالعه (کلمه در دقیقه) */
    public const WORDS_PER_MINUTE = 200;

    /** زمان مطالعه به دقیقه، همیشه حداقل ۱ */
    public static function minutes(string $html): int
    {
        // تگ‌ها با فاصله جایگزین می‌شوند، وگرنه «</p><p>» دو کلمه مجاور را به هم می‌چسباند
        $text = (string) preg_replace('/<[^>]*>/', ' ', $html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $words = preg_split('/[\s\x{00A0}]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return max(1, (int) ceil(count($words) / self::WORDS_PER_MINUTE));
    }
}
