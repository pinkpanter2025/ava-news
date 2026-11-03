<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\System\CacheMaintenance;
use App\Services\System\StorageReport;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Throwable;
use UnitEnum;

/**
 * مدیریت فضا (فقط مدیر کل): حجم پوشه‌های رسانه، پشتیبان و لاگ و دیتابیس، و دکمه‌های کش.
 * عمداً هیچ دکمه‌ای برای حذف رسانه یا داده وجود ندارد (قانون حفظ داده).
 */
class StorageManagement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'سیستم';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'مدیریت فضا';

    protected static ?string $title = 'مدیریت فضا';

    protected static ?string $slug = 'storage';

    protected string $view = 'filament.admin.pages.storage-management';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasRole('super_admin') && $user->can('system.manage');
    }

    /** @return list<array{label: string, size: string}> */
    public function rows(): array
    {
        $sizes = app(StorageReport::class)->sizes();

        return [
            ['label' => 'رسانه‌ها (فایل‌های آپلودی)', 'size' => StorageReport::humanSize($sizes['media'])],
            ['label' => 'پشتیبان‌ها', 'size' => StorageReport::humanSize($sizes['backups'])],
            ['label' => 'فایل‌های لاگ', 'size' => StorageReport::humanSize($sizes['logs'])],
            ['label' => 'دیتابیس', 'size' => StorageReport::humanSize($sizes['database'])],
        ];
    }

    public function clearApplicationCache(): void
    {
        $this->runMaintenance('clear_cache', 'کش برنامه پاک شد', fn () => app(CacheMaintenance::class)->clearApplicationCache());
    }

    public function clearViewCache(): void
    {
        $this->runMaintenance('clear_view_cache', 'کش قالب‌ها پاک شد', fn () => app(CacheMaintenance::class)->clearViewCache());
    }

    public function rebuildCaches(): void
    {
        $this->runMaintenance('rebuild_caches', 'کش‌ها دوباره ساخته شد', fn () => app(CacheMaintenance::class)->rebuild());
    }

    public function refreshSizes(): void
    {
        abort_unless(self::canAccess(), 403);

        app(StorageReport::class)->refresh();
    }

    private function runMaintenance(string $event, string $successTitle, callable $action): void
    {
        abort_unless(self::canAccess(), 403);

        try {
            $action();
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title('انجام نشد')->body('خطایی رخ داد؛ جزئیات در لاگ سرور است.')->send();

            return;
        }

        app(StorageReport::class)->refresh();

        activity('system')->causedBy(Filament::auth()->user())->event($event)->log($successTitle);

        Notification::make()->success()->title($successTitle)->send();
    }
}
