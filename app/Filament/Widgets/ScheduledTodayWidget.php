<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Filament\Resources\News\NewsResource;
use App\Services\Dashboard\DashboardInsights;
use Filament\Widgets\Widget;

/** خبرهای زمان‌بندی‌شده برای انتشار امروز (فقط دبیر به بالا) */
class ScheduledTodayWidget extends Widget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 6;

    protected int|string|array $columnSpan = 1;

    /** @var view-string */
    protected string $view = 'filament.widgets.scheduled-today';

    public static function canView(): bool
    {
        return static::audience()->seesSiteWideStats();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $canOpen = NewsResource::canViewAny();

        return ['rows' => array_map(fn (array $row): array => $row + [
            'url' => $canOpen ? NewsResource::getUrl('edit', ['record' => $row['id']]) : null,
        ], app(DashboardInsights::class)->scheduledToday())];
    }
}
