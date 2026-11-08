<?php

namespace App\Models;

use App\Models\Concerns\SanitizesTranslations;
use App\Observers\MenuObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * منوی سایت (هدر یا ستون‌های فوتر؛ عنوان منو عنوان ستون فوتر است)
 *
 * @property int $id
 * @property string $location
 */
#[Fillable(['location', 'title'])]
#[ObservedBy(MenuObserver::class)]
class Menu extends Model
{
    use SanitizesTranslations;

    /** جایگاه‌های مجاز منو؛ ساخت یا حذف منو از پنل ممکن نیست */
    public const LOCATIONS = ['header', 'footer', 'footer_categories'];

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['title'];

    /** عنوان منو متن ساده است */
    protected function htmlTranslatableFields(): array
    {
        return [];
    }

    protected function plainTextTranslatableFields(): array
    {
        return ['title'];
    }

    /**
     * رابطه items
     *
     * @return HasMany<MenuItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }
}
