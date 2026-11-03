<?php

namespace App\Filament\Pages;

use App\Models\Feature;
use App\Models\User;
use App\Support\FeatureCatalog;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * مدیریت ویژگی‌ها (سردبیر و مدیر کل): کلید روشن/خاموش هر ویژگی سایت، در گروه‌های هدر، صفحه اصلی، صفحه خبر و عمومی.
 * هر کلید فوراً و جدا ذخیره می‌شود؛ ذخیره از مسیر مدل است تا کش ویژگی‌ها پاک شود (به Feature::booted نگاه کنید).
 */
class FeatureManagement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'سیستم';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'مدیریت ویژگی‌ها';

    protected static ?string $title = 'مدیریت ویژگی‌ها';

    protected static ?string $slug = 'features';

    protected string $view = 'filament.admin.pages.feature-management';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('features.manage');
    }

    /**
     * ویژگی‌ها به تفکیک گروه، برای نمایش.
     *
     * @return array<string, list<array{key: string, title: string, description: string, enabled: bool}>>
     */
    public function groups(): array
    {
        $groups = array_fill_keys(array_keys(FeatureCatalog::GROUPS), []);

        foreach (Feature::query()->orderBy('id')->get() as $feature) {
            $groups[FeatureCatalog::groupOf($feature->key)][] = [
                'key' => $feature->key,
                'title' => $feature->title,
                'description' => FeatureCatalog::descriptionOf($feature->key),
                'enabled' => $feature->is_enabled,
            ];
        }

        return array_filter($groups);
    }

    /** @return array<string, string> */
    public function groupTitles(): array
    {
        return FeatureCatalog::GROUPS;
    }

    /** روشن/خاموش کردن یک ویژگی؛ کلید از مرورگر می‌آید و فقط برای ویژگی موجود پذیرفته می‌شود */
    public function toggle(string $key): void
    {
        abort_unless(self::canAccess(), 403);

        $feature = Feature::query()->where('key', $key)->first();

        if (! $feature) {
            return;
        }

        $feature->is_enabled = ! $feature->is_enabled;
        $feature->save();

        activity('features')
            ->causedBy(Filament::auth()->user())
            ->performedOn($feature)
            ->event($feature->is_enabled ? 'enabled' : 'disabled')
            ->withProperties(['key' => $feature->key])
            ->log(($feature->is_enabled ? 'روشن شد: ' : 'خاموش شد: ').$feature->title);

        Notification::make()->success()->title($feature->title.($feature->is_enabled ? ' روشن شد' : ' خاموش شد'))->send();
    }
}
