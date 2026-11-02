<?php

namespace App\Models;

use App\Models\Concerns\SanitizesTranslations;
use App\Observers\MenuItemObserver;
use App\Support\PersianFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * آیتم منو (آدرس سفارشی، آدرس ویژه یا لینک به مدل)
 *
 * @property int $id
 * @property int $menu_id
 * @property int|null $parent_id
 * @property string|null $url
 * @property string|null $linkable_type
 * @property int|null $linkable_id
 * @property int $sort_order
 * @property bool $is_active
 */
#[Fillable(['menu_id', 'parent_id', 'title', 'url', 'linkable_type', 'linkable_id', 'sort_order', 'is_active'])]
#[ObservedBy(MenuItemObserver::class)]
class MenuItem extends Model
{
    use SanitizesTranslations;

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['title'];

    /** عنوان آیتم متن ساده است */
    protected function htmlTranslatableFields(): array
    {
        return [];
    }

    protected function plainTextTranslatableFields(): array
    {
        return ['title'];
    }

    /** مقدار پیش‌فرض تا آیتم تازه‌ساخته‌شده فعال باشد (همان پیش‌فرض ستون) */
    protected $attributes = [
        'is_active' => true,
    ];

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** دلیل ممنوع بودن حذف (داشتن زیرآیتم)، یا null اگر مجاز است */
    public function deletionBlockReason(): ?string
    {
        $children = $this->children()->count();

        return $children > 0
            ? 'این آیتم '.PersianFormat::number($children).' زیرآیتم دارد و حذف نمی‌شود. ابتدا زیرآیتم‌ها را حذف کنید.'
            : null;
    }

    /**
     * رابطه menu
     *
     * @return BelongsTo<Menu, $this>
     */
    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class);
    }

    /**
     * رابطه parent
     *
     * @return BelongsTo<MenuItem, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class, 'parent_id');
    }

    /**
     * رابطه children
     *
     * @return HasMany<MenuItem, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(MenuItem::class, 'parent_id');
    }

    /**
     * مدل مرتبط (چندریخت)
     *
     * @return MorphTo<Model, $this>
     */
    public function linkable(): MorphTo
    {
        return $this->morphTo();
    }
}
