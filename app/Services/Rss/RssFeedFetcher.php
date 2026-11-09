<?php

namespace App\Services\Rss;

use App\Enums\RssItemStatus;
use App\Models\RssFeed;
use App\Models\RssItem;
use App\Services\SettingService;
use App\Support\Net\SafeHttpClient;
use App\Support\Net\UnsafeUrlException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * دریافت یک فید و ذخیره‌ی آیتم‌های تازه در جدول خبرهای خام (rss_items)، نه در news.
 *
 * خطا: آیتم‌های قبلی دست‌نخورده می‌مانند؛ فقط خطا روی فید (و داشبورد) و در لاگ ثبت می‌شود.
 */
class RssFeedFetcher
{
    public const DEFAULT_SIMILARITY = 85;

    public function __construct(
        private readonly RssParser $parser,
        private readonly SettingService $settings,
    ) {}

    /**
     * @return array{new: int, duplicates: int, failed: bool}
     */
    public function fetch(RssFeed $feed): array
    {
        $feed->last_fetched_at = now();

        try {
            $response = SafeHttpClient::get($feed->url);
            if ($response['status'] < 200 || $response['status'] >= 300) {
                throw new RuntimeException('پاسخ سرور موفق نبود (کد '.$response['status'].').');
            }

            $items = $this->parser->parse($response['body'], (int) config('automation.rss.max_items', 50));
        } catch (UnsafeUrlException|RuntimeException $exception) {
            $feed->last_error = $exception->getMessage();
            $feed->last_error_at = now();
            $feed->consecutive_failures++;
            $feed->save();
            Log::error('RSS feed fetch failed', ['feed_id' => $feed->id, 'host' => parse_url($feed->url, PHP_URL_HOST), 'error' => $exception->getMessage()]);

            return ['new' => 0, 'duplicates' => 0, 'failed' => true];
        }

        $detector = new RssDuplicateDetector($this->similarityThreshold(), (int) config('automation.rss.duplicate_window_days', 3));
        $new = 0;
        $duplicates = 0;

        // قدیمی‌ترِ فهرست اول: اگر دو خبر مشابه در یک دریافت بودند، اولی می‌ماند
        foreach (array_reverse($items) as $item) {
            if ($detector->reason($item['url'], $item['title'], $item['body']) !== null) {
                $duplicates++;

                continue;
            }

            // هر آیتم با save() جدا (نه insert گروهی)؛ کلید یکتای (فید، guid) از دوبار ثبت جلوگیری می‌کند
            $record = RssItem::query()->firstOrNew(['rss_feed_id' => $feed->id, 'guid' => $item['guid']]);
            if ($record->exists) {
                $duplicates++;

                continue;
            }

            $record->original_title = $item['title'];
            $record->original_body = $item['body'];
            $record->original_url = $item['url'];
            $record->url_hash = RssDuplicateDetector::urlHash($item['url']);
            $record->fingerprint = RssDuplicateDetector::fingerprint($item['title'], $item['body']);
            $record->status = RssItemStatus::New;
            $record->save();

            $detector->remember($item['title']);
            $new++;
        }

        // دریافت موفق خطای قدیمی را پاک می‌کند؛ وگرنه خطای گذرای ساعت‌ها قبل کنار خبرهای تازه می‌ماند
        $feed->last_error = null;
        $feed->last_error_at = null;
        $feed->last_success_at = now();
        $feed->consecutive_failures = 0;
        $feed->save();

        return ['new' => $new, 'duplicates' => $duplicates, 'failed' => false];
    }

    /** آستانه‌ی شباهت تیتر (درصد) از تنظیمات پنل؛ مقدار نامعتبر به پیش‌فرض برمی‌گردد */
    private function similarityThreshold(): int
    {
        $value = $this->settings->get('rss_title_similarity', self::DEFAULT_SIMILARITY);

        return is_numeric($value) && (int) $value >= 50 && (int) $value <= 100 ? (int) $value : self::DEFAULT_SIMILARITY;
    }
}
