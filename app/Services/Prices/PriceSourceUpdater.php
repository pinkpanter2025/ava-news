<?php

namespace App\Services\Prices;

use App\Enums\PriceRecordSource;
use App\Models\PriceHistory;
use App\Models\PriceSource;
use App\Support\Net\SafeHttpClient;
use App\Support\Net\UnsafeUrlException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * دریافت قیمت از یک منبع و ثبت آن با چند محافظ.
 *
 * قواعد: ۱) ورود دستیِ اخیر همیشه اولویت دارد؛ ۲) تغییر نامعقول (بیش از سقف منبع) ذخیره نمی‌شود و هشدار می‌دهد؛
 * ۳) با خطا، آخرین قیمت معتبر می‌ماند و خطا روی منبع (و داشبورد) دیده می‌شود. هر منبع با save() ذخیره می‌شود.
 */
class PriceSourceUpdater
{
    public const RECORDED = 'recorded';

    public const SKIPPED = 'skipped';

    public const REJECTED = 'rejected';

    public const FAILED = 'failed';

    public function __construct(
        private readonly PriceExtractor $extractor,
        private readonly PriceService $prices,
    ) {}

    /** دریافت و ثبت؛ نتیجه یکی از ثابت‌های بالا */
    public function update(PriceSource $source): string
    {
        $source->last_fetched_at = now();

        try {
            $item = $source->item;
            if ($item === null) {
                throw new RuntimeException('قلمی برای این منبع انتخاب نشده است.');
            }

            $latest = PriceHistory::query()->where('price_item_id', $item->id)->orderByDesc('recorded_at')->orderByDesc('id')->first();
            $holdMinutes = (int) config('automation.prices.manual_priority_minutes', 360);

            if ($latest !== null && $latest->source === PriceRecordSource::Manual && $latest->recorded_at->gt(now()->subMinutes($holdMinutes))) {
                // ورود دستی اولویت دارد: نه خطاست نه ثبت
                $source->save();

                return self::SKIPPED;
            }

            $value = $this->fetchValue($source);
            $previous = $latest === null ? null : (float) $latest->price;

            if ($previous !== null && $previous > 0) {
                $change = abs(($value - $previous) / $previous * 100);
                if ($change > (float) $source->max_change_percent) {
                    return $this->reject($source, $value, $previous, $change);
                }
            }

            $this->prices->recordFromSource($item, $value, $source);
            $source->last_error = null;
            $source->consecutive_failures = 0;
            $source->save();

            return self::RECORDED;
        } catch (UnsafeUrlException|RuntimeException $exception) {
            return $this->fail($source, $exception->getMessage());
        }
    }

    /**
     * فقط خواندن عدد (برای دکمه‌ی «تست منبع»)؛ چیزی ذخیره نمی‌شود.
     *
     * @throws RuntimeException|UnsafeUrlException
     */
    public function preview(PriceSource $source): float
    {
        return $this->fetchValue($source);
    }

    /**
     * @throws RuntimeException|UnsafeUrlException
     */
    private function fetchValue(PriceSource $source): float
    {
        $body = $this->download($source->url);
        $raw = $this->extractor->extract($body, $source->format, (string) $source->data_path);
        $value = $raw * (float) $source->multiplier;

        if ($value <= 0 || $value > PriceService::MAX_PRICE) {
            throw new RuntimeException('عدد دریافتی خارج از بازه‌ی مجاز است.');
        }

        return round($value, 2);
    }

    /**
     * با تایم‌اوت (SafeHttpClient) و چند تلاش؛ آدرس ناامن هرگز دوباره تلاش نمی‌شود.
     *
     * @throws RuntimeException|UnsafeUrlException
     */
    private function download(string $url): string
    {
        $attempts = max(1, (int) config('automation.prices.attempts', 3));
        $last = new RuntimeException('دریافت قیمت ناموفق بود.');

        for ($try = 1; $try <= $attempts; $try++) {
            try {
                $response = SafeHttpClient::get($url);
                if ($response['status'] === 200) {
                    return $response['body'];
                }
                $last = new RuntimeException('پاسخ منبع با کد '.$response['status'].' بود.');
            } catch (UnsafeUrlException $exception) {
                throw $exception;
            } catch (RuntimeException $exception) {
                $last = $exception;
            }

            if ($try < $attempts) {
                usleep(max(0, (int) config('automation.prices.retry_ms', 500)) * 1000);
            }
        }

        throw $last;
    }

    private function reject(PriceSource $source, float $value, float $previous, float $change): string
    {
        $source->last_error = 'هشدار: تغییر نامعقول ('.round($change, 1).'٪) نسبت به قیمت قبلی؛ ذخیره نشد.';
        $source->consecutive_failures++;
        $source->save();

        Log::warning('Price source value rejected', ['source_id' => $source->id, 'new' => $value, 'previous' => $previous, 'change_percent' => round($change, 2)]);

        return self::REJECTED;
    }

    private function fail(PriceSource $source, string $message): string
    {
        $source->last_error = $message;
        $source->consecutive_failures++;
        $source->save();

        // آخرین قیمت معتبر دست‌نخورده می‌ماند؛ فقط خطا ثبت می‌شود
        Log::error('Price source fetch failed', ['source_id' => $source->id, 'host' => parse_url($source->url, PHP_URL_HOST), 'error' => $message]);

        return self::FAILED;
    }
}
