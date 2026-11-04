<?php

namespace App\Services\Rss;

use App\Models\RssItem;

/**
 * تشخیص خبر تکراری با سه معیار: لینک (هش آدرس)، هش متن و شباهت تیتر.
 *
 * چرا شباهت فقط با تیترهای اخیر: همان خبر را چند خبرگزاری با کمی تفاوت می‌دهند، ولی مقایسه با کل تاریخچه
 * هم کند است و هم تیترهای قدیمی را اشتباه تکراری می‌کند. آستانه‌ی شباهت (درصد) از تنظیمات پنل می‌آید.
 */
class RssDuplicateDetector
{
    /** @var list<string> تیترهای اخیر (نرمال‌شده) برای مقایسه؛ با هر آیتم تازه بزرگ می‌شود */
    private array $recentTitles = [];

    public function __construct(
        private readonly int $thresholdPercent,
        private readonly int $windowDays,
        private readonly int $maxCompared = 800,
    ) {
        $titles = RssItem::query()
            ->where('created_at', '>=', now()->subDays($this->windowDays))
            ->orderByDesc('id')
            ->limit($this->maxCompared)
            ->pluck('original_title')
            ->map(fn (string $title): string => self::normalize($title))
            ->all();
        $this->recentTitles = array_values($titles);
    }

    /** دلیل تکراری بودن، یا null اگر خبر تازه است */
    public function reason(string $url, string $title, string $body): ?string
    {
        if (RssItem::query()->where('url_hash', self::urlHash($url))->exists()) {
            return 'link';
        }

        if (RssItem::query()->where('fingerprint', self::fingerprint($title, $body))->exists()) {
            return 'content';
        }

        $normalized = self::normalize($title);
        foreach ($this->recentTitles as $existing) {
            similar_text($normalized, $existing, $percent);
            if ($percent >= $this->thresholdPercent) {
                return 'title';
            }
        }

        return null;
    }

    /** بعد از ذخیره‌ی آیتم، تیترش به مقایسه‌ی آیتم‌های بعدی همان دریافت اضافه می‌شود */
    public function remember(string $title): void
    {
        array_unshift($this->recentTitles, self::normalize($title));
    }

    public static function urlHash(string $url): string
    {
        // پارامترهای رهگیری و # در مقایسه نادیده گرفته می‌شوند
        $clean = (string) preg_replace('/[?#].*$/', '', mb_strtolower(trim($url)));

        return hash('sha256', rtrim($clean, '/'));
    }

    public static function fingerprint(string $title, string $body): string
    {
        return hash('sha256', self::normalize($title).'|'.self::normalize(mb_substr($body, 0, 2000)));
    }

    /** حروف عربی/فارسی یکسان، بدون اعراب و علامت، فاصله‌ی تکی */
    private static function normalize(string $text): string
    {
        $text = strtr(mb_strtolower($text), ['ي' => 'ی', 'ك' => 'ک', 'ۀ' => 'ه', 'ة' => 'ه', "\u{200C}" => ' ']);
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return trim($text);
    }
}
