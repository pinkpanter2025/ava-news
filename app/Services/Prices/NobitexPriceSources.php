<?php

namespace App\Services\Prices;

use App\Models\PriceItem;
use App\Models\PriceSource;

/**
 * منبع «نوبیتکس» برای تتر و رمزارزهای اصلی؛ بر پایه‌ی API عمومی و بدون توکن نوبیتکس (GET /market/stats).
 *
 * چرا یک منبع به‌ازای هر ارز: ساختار منابع قیمت «یک آدرس ← یک قلم» است و همه‌ی قواعد قبلی
 * (سقف تغییر، هشدار، اولویت ورود دستی، خطا روی داشبورد) خودکار برای هر ارز کار می‌کنند.
 * قیمت نوبیتکس ریال است؛ ضریب ۰٫۱ آن را به تومان می‌برد. فاصله‌ی ۵ دقیقه (حداقل مجاز) با سقف رسمی
 * ۲۰ درخواست در دقیقه‌ی این API فاصله‌ی زیادی دارد (حداکثر چند درخواست در هر ۵ دقیقه).
 */
class NobitexPriceSources
{
    public const BASE_URL = 'https://apiv2.nobitex.ir/market/stats';

    public const INTERVAL_MINUTES = 5;

    /** ریال ← تومان */
    public const RIAL_TO_TOMAN = 0.1;

    /** ارزهای قابل انتخاب در پنل: نماد ← [نام فارسی، نام انگلیسی] (تست‌شده با API زنده) */
    public const COINS = [
        'usdt' => ['تتر', 'Tether'],
        'btc' => ['بیت‌کوین', 'Bitcoin'],
        'eth' => ['اتریوم', 'Ethereum'],
        'bnb' => ['بایننس کوین', 'BNB'],
        'ltc' => ['لایت‌کوین', 'Litecoin'],
        'trx' => ['ترون', 'TRON'],
        'xrp' => ['ریپل', 'XRP'],
        'doge' => ['دوج‌کوین', 'Dogecoin'],
        'sol' => ['سولانا', 'Solana'],
        'ada' => ['کاردانو', 'Cardano'],
    ];

    /** انتخاب پیش‌فرض: تتر و دو رمزارز اصلی */
    public const DEFAULTS = ['usdt', 'btc', 'eth'];

    public static function url(string $symbol): string
    {
        return self::BASE_URL.'?srcCurrency='.$symbol.'&dstCurrency=rls';
    }

    /**
     * نمادهایی که الان منبع فعال دارند.
     *
     * @return list<string>
     */
    public function active(): array
    {
        $urls = PriceSource::query()->where('is_active', true)->where('url', 'like', self::BASE_URL.'%')->pluck('url')->all();

        return array_values(array_filter(array_keys(self::COINS), fn (string $symbol): bool => in_array(self::url($symbol), $urls, true)));
    }

    /**
     * منبع ارزهای انتخابی را می‌سازد/روشن می‌کند و بقیه را خاموش می‌کند (حذف نمی‌شوند تا تاریخچه و تنظیمات بماند).
     * هر منبع با save() ذخیره می‌شود.
     *
     * @param  list<string>  $symbols
     * @return int تعداد منبع فعال
     */
    public function sync(array $symbols): int
    {
        $symbols = array_values(array_intersect(array_keys(self::COINS), $symbols));

        foreach (self::COINS as $symbol => [$fa, $en]) {
            $source = PriceSource::query()->where('url', self::url($symbol))->first();

            if (! in_array($symbol, $symbols, true)) {
                if ($source !== null && $source->is_active) {
                    $source->is_active = false;
                    $source->save();
                }

                continue;
            }

            $item = $this->item($symbol, $fa, $en);
            $source ??= new PriceSource;
            $source->name = 'نوبیتکس — '.$fa;
            $source->url = self::url($symbol);
            $source->price_item_id = $item->id;
            $source->method = 'GET';
            $source->format = 'json';
            $source->data_path = "stats.{$symbol}-rls.latest";
            $source->multiplier = (string) self::RIAL_TO_TOMAN;
            $source->max_change_percent ??= (string) config('automation.prices.max_change_percent', 15);
            $source->fetch_interval_minutes = self::INTERVAL_MINUTES;
            $source->is_active = true;
            $source->save();
        }

        return count($symbols);
    }

    /** قلم قیمت ارز (اگر نبود ساخته می‌شود؛ ترتیب آخر فهرست) */
    private function item(string $symbol, string $fa, string $en): PriceItem
    {
        $item = PriceItem::query()->where('key', 'crypto_'.$symbol)->first();
        if ($item !== null) {
            return $item;
        }

        $item = new PriceItem;
        $item->key = 'crypto_'.$symbol;
        $item->setTranslations('name', ['fa' => $fa, 'en' => $en]);
        $item->unit = 'تومان';
        $item->sort_order = (int) PriceItem::query()->max('sort_order') + 1;
        $item->show_in_ticker = true;
        $item->show_in_table = true;
        $item->save();

        return $item;
    }
}
