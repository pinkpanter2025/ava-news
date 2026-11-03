<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Filament\Resources\News\NewsResource;
use App\Services\Dashboard\DashboardInsights;
use App\Support\PersianFormat;
use Filament\Widgets\Widget;

/** پربازدیدترین خبرهای امروز و ۷ روز اخیر (فقط دبیر به بالا) */
class TopNewsWidget extends Widget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = 1;

    /** @var view-string */
    protected string $view = 'filament.widgets.top-news';

    public static function canView(): bool
    {
        return static::audience()->seesSiteWideStats();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $insights = app(DashboardInsights::class);
        $canOpen = NewsResource::canViewAny();
        $decorate = fn (array $rows): array => array_map(fn (array $row): array => $row + [
            'display' => PersianFormat::number($row['views']),
            'url' => $canOpen ? NewsResource::getUrl('edit', ['record' => $row['id']]) : null,
        ], $rows);

        return ['today' => $decorate($insights->topNews('today')), 'week' => $decorate($insights->topNews('week'))];
    }
}
