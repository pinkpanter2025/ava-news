<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Filament\Resources\Comments\CommentResource;
use App\Filament\Resources\ContactMessages\ContactMessageResource;
use App\Filament\Resources\News\NewsResource;
use App\Services\Dashboard\DashboardInsights;
use App\Support\Admin\DashboardLinks;
use App\Support\PersianFormat;
use Filament\Widgets\Widget;

/**
 * «کارهای من»: شمارنده‌های زنده (بدون کش) با لینک به فهرست فیلترشده‌ی همان کار.
 * هر مورد فقط برای نقشی که دسترسی آن بخش را دارد می‌آید.
 */
class MyTasksWidget extends Widget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 2;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 1;

    /** @var view-string */
    protected string $view = 'filament.widgets.my-tasks';

    public static function canView(): bool
    {
        return static::audience()->userId !== null;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $tasks = [];

        foreach (app(DashboardInsights::class)->tasks(static::audience(), ContactMessageResource::canAccess()) as $task) {
            $tasks[] = $task + [
                'display' => PersianFormat::number($task['count']),
                'url' => $this->urlFor($task['key']),
            ];
        }

        return ['tasks' => $tasks];
    }

    private function urlFor(string $key): ?string
    {
        return match ($key) {
            'pending_news' => DashboardLinks::pendingNews(),
            'needs_image' => NewsResource::canViewAny() ? NewsResource::getUrl('index', ['filters' => ['needs_image' => ['isActive' => true]]]) : null,
            'pending_comments' => CommentResource::canAccess() ? CommentResource::getUrl('index', ['filters' => ['status' => ['value' => 'pending']]]) : null,
            'unread_contacts' => ContactMessageResource::canAccess() ? ContactMessageResource::getUrl('index', ['filters' => ['is_read' => ['value' => '0']]]) : null,
            default => null,
        };
    }
}
