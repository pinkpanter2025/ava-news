<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Services\Dashboard\DashboardInsights;
use Filament\Widgets\ChartWidget;

/** نمودار بازدید ۷ یا ۳۰ روز اخیر (از visit_daily_stats) با برچسب شمسی؛ فقط دبیر به بالا */
class VisitsChartWidget extends ChartWidget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 4;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'روند بازدید';

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '280px';

    public ?string $filter = '7';

    /**
     * کش سری داده برای جلوگیری از اجرای کوئری جداگانه در توضیح و نمودار.
     *
     * @var array{labels: list<string>, data: list<int>}|null
     */
    private ?array $seriesCache = null;

    public static function canView(): bool
    {
        return static::audience()->seesSiteWideStats();
    }

    /** @return array<int|string, string> */
    protected function getFilters(): array
    {
        return ['7' => '۷ روز اخیر', '30' => '۳۰ روز اخیر'];
    }

    public function getDescription(): ?string
    {
        return array_sum($this->series()['data']) === 0 ? 'داده‌ای ثبت نشده' : null;
    }

    protected function getType(): string
    {
        return 'line';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $series = $this->series();

        return [
            'datasets' => [[
                'label' => 'بازدید',
                'data' => $series['data'],
                'tension' => 0.3,
                'fill' => true,
                // نارنجی برند؛ زمینه‌ی کم‌رنگ زیر خط
                'borderColor' => '#f27420',
                'backgroundColor' => 'rgba(242, 116, 32, 0.15)',
                'pointBackgroundColor' => '#f27420',
            ]],
            'labels' => $series['labels'],
        ];
    }

    /** @return array{labels: list<string>, data: list<int>} */
    private function series(): array
    {
        return $this->seriesCache ??= app(DashboardInsights::class)->visitsSeries($this->filter === '30' ? 30 : 7);
    }
}
