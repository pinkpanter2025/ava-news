<?php

namespace App\Filament\Widgets;

use App\Enums\ServiceHealth;
use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Services\Dashboard\DashboardStats;
use Filament\Widgets\Widget;

/** سلامت سیستم (RSS، قیمت، هوش مصنوعی، بکاپ، صف)؛ بارگذاری تنبل؛ محرمانه: فقط سردبیر ارشد و مدیر کل (برای بقیه اصلاً رندر نمی‌شود) */
class ServicesStatusWidget extends Widget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 8;

    protected int|string|array $columnSpan = 'full';

    /** @var view-string */
    protected string $view = 'filament.widgets.services-status';

    public static function canView(): bool
    {
        return static::audience()->canSeeConfidential;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $services = app(DashboardStats::class)->servicesStatus();

        return [
            'services' => $services,
            'overall' => ServiceHealth::worst(...array_map(fn (array $service): ServiceHealth => $service['health'], $services)),
        ];
    }
}
