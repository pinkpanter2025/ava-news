<?php

namespace App\Services\Ai\Pipeline;

use App\Models\AiModel;
use App\Services\SettingService;

/**
 * هزینه‌ی هر کار هوش مصنوعی از روی توکن‌ها و قیمت هر مدل (دلار به ازای یک میلیون توکن).
 *
 * قیمت‌ها از تنظیم ai_prices (قابل ویرایش در «تنظیمات هوش مصنوعی») خوانده می‌شود و اگر برای مدلی ثبت نشده بود
 * از مقدار پیش‌فرض config/automation.php می‌آید. چرا روی خود کار ثبت می‌شود: با عوض شدن قیمت یا مدل، هزینه‌ی کارهای قبلی تغییر نکند.
 */
class AiCostCalculator
{
    public function __construct(private readonly SettingService $settings) {}

    /** @return array{in: float, out: float} */
    public function priceOf(string $model): array
    {
        $stored = $this->settings->get('ai_prices');
        if (is_array($stored) && is_array($stored[$model] ?? null)) {
            $entry = $stored[$model];
        } else {
            // بعد از قیمت صریحِ ai_prices، قیمت ردیف مدل در فهرست مدل‌ها و آخر مقدار پیش‌فرض config
            $row = AiModel::query()->where('model', $model)->orderByDesc('is_active')->first();
            $entry = $row !== null ? ['in' => $row->price_in, 'out' => $row->price_out] : (array) config('automation.ai.prices.'.$model, []);
        }

        return ['in' => max(0.0, (float) ($entry['in'] ?? 0)), 'out' => max(0.0, (float) ($entry['out'] ?? 0))];
    }

    /** هزینه به دلار با شش رقم اعشار */
    public function cost(string $model, int $tokensIn, int $tokensOut): float
    {
        $price = $this->priceOf($model);

        return round(($tokensIn * $price['in'] + $tokensOut * $price['out']) / 1_000_000, 6);
    }
}
