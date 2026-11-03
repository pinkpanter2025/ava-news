<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Services\Dashboard\DashboardInsights;
use Filament\Widgets\Widget;

/** ۱۰ فعالیت اخیر کارکنان از لاگ فعالیت؛ فقط مدیر کل */
class RecentActivityWidget extends Widget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 9;

    protected int|string|array $columnSpan = 'full';

    /** @var view-string */
    protected string $view = 'filament.widgets.recent-activity';

    public static function canView(): bool
    {
        return static::audience()->isSuperAdmin;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['rows' => app(DashboardInsights::class)->recentActivity()];
    }
}
