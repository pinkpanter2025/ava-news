<?php

namespace App\Services\Ai\Pipeline;

use App\Models\AiJob;
use App\Services\SettingService;
use Carbon\CarbonImmutable;

/**
 * سقف هزینه‌ی روزانه‌ی هوش مصنوعی (دلار؛ تنظیم ai_daily_budget_usd در «تنظیمات هوش مصنوعی»).
 *
 * با رسیدن هزینه‌ی امروز به سقف، ارسال کار تازه تا روز بعد متوقف می‌شود (نتیجه‌ی کارهای در راه همچنان گرفته می‌شود)
 * و کارت «هزینه هوش مصنوعی امروز» داشبورد قرمز می‌شود. این کلاس زنده می‌خواند (بدون کش).
 */
class AiBudget
{
    public const DEFAULT_BUDGET = 1.0;

    public function __construct(private readonly SettingService $settings) {}

    public function limit(): float
    {
        $value = $this->settings->get('ai_daily_budget_usd', self::DEFAULT_BUDGET);

        return is_numeric($value) ? max(0.0, (float) $value) : self::DEFAULT_BUDGET;
    }

    public function spentToday(): float
    {
        $start = CarbonImmutable::now()->startOfDay();

        return (float) AiJob::query()->whereBetween('created_at', [$start, $start->endOfDay()])->sum('cost');
    }

    /** آیا سقف امروز تمام شده است؟ (سقف صفر یعنی هیچ هزینه‌ای مجاز نیست) */
    public function exhausted(): bool
    {
        return $this->spentToday() >= $this->limit();
    }
}
