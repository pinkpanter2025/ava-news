<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Services\Dashboard\DashboardInsights;
use Filament\Widgets\ChartWidget;

/** سهم بازدید هر دسته در ۳۰ روز اخیر (نمودار حلقه‌ای؛ فقط دبیر به بالا؛ بارگذاری تنبل) */
class CategoryShareChartWidget extends ChartWidget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 7;

    protected int|string|array $columnSpan = 1;

    protected ?string $heading = 'سهم بازدید دسته‌ها (۳۰ روز)';

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '260px';

    /** رنگ‌های برند و مکمل؛ ترتیب ثابت تا هر دسته همیشه همان رنگ را بگیرد */
    private const COLORS = ['#f27420', '#13213f', '#1d3461', '#ff9a4d', '#1a7f4b', '#5a6178', '#c4202b'];

    /**
     * کش سری داده در طول یک رندر؛ توضیح و نمودار باید از همان نتیجه استفاده کنند.
     *
     * @var array{labels: list<string>, data: list<int>}|null
     */
    private ?array $seriesCache = null;

    public static function canView(): bool
    {
        return static::audience()->seesSiteWideStats();
    }

    public function getDescription(): ?string
    {
        return array_sum($this->categoryShare()['data']) === 0 ? 'داده‌ای ثبت نشده' : null;
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $share = $this->categoryShare();

        return [
            'datasets' => [['label' => 'بازدید', 'data' => $share['data'], 'backgroundColor' => array_slice(self::COLORS, 0, max(1, count($share['data'])))]],
            'labels' => $share['labels'],
        ];
    }

    /** @return array{labels: list<string>, data: list<int>} */
    private function categoryShare(): array
    {
        return $this->seriesCache ??= app(DashboardInsights::class)->categoryShare();
    }
}
