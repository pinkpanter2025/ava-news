<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Filament\Resources\BreakingNews\BreakingNewsResource;
use App\Filament\Resources\News\NewsResource;
use Filament\Widgets\Widget;

/** دسترسی سریع: افزودن خبر و خبر فوری (هر کدام فقط برای نقشی که اجازه‌اش را دارد) */
class QuickAccessWidget extends Widget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 3;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 1;

    /** @var view-string */
    protected string $view = 'filament.widgets.quick-access';

    public static function canView(): bool
    {
        return static::audience()->userId !== null;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $links = [];

        if (NewsResource::canCreate()) {
            $links[] = ['label' => 'افزودن خبر', 'icon' => 'heroicon-o-plus-circle', 'url' => NewsResource::getUrl('create'), 'primary' => true];
        }

        if (BreakingNewsResource::canAccess()) {
            $links[] = ['label' => 'خبر فوری', 'icon' => 'heroicon-o-bolt', 'url' => BreakingNewsResource::getUrl('index'), 'primary' => false];
        }

        return ['links' => $links];
    }
}
