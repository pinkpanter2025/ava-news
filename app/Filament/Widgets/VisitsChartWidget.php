<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Services\Dashboard\DashboardStats;
use Filament\Widgets\ChartWidget;

/** نمودار خطی بازدید ۷ روز اخیر با برچسب روزهای شمسی */
class VisitsChartWidget extends ChartWidget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 2;

    protected static bool $isLazy = false;

    protected ?string $heading = 'بازدید ۷ روز اخیر';

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '260px';

    public static function canView(): bool
    {
        return static::audience()->userId !== null;
    }

    public function getDescription(): ?string
    {
        $chart = app(DashboardStats::class)->visitsChart(static::audience());

        return array_sum($chart['data']) === 0 ? 'داده‌ای ثبت نشده' : null;
    }

    protected function getType(): string
    {
        return 'line';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $chart = app(DashboardStats::class)->visitsChart(static::audience());

        return [
            'datasets' => [[
                'label' => 'بازدید',
                'data' => $chart['data'],
                'tension' => 0.3,
            ]],
            'labels' => $chart['labels'],
        ];
    }
}
