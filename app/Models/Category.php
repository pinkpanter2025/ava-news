<?php

namespace App\Models;

use App\Enums\CategoryHomeStyle;
use App\Observers\CategoryObserver;
use App\Support\PersianFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Translatable\HasTranslations;

/**
 * دسته‌بندی خبر (درختی تا دو سطح، دوزبانه)
 *
 * @property int $id
 * @property int|null $parent_id
 * @property bool $is_active
 * @property CategoryHomeStyle|null $home_style سبک نمایش در صفحه اصلی؛ null = خودکار
 * @property int $sort_order
 */
#[Fillable(['name', 'slug', 'parent_id', 'is_active', 'sort_order', 'home_style'])]
#[ObservedBy(CategoryObserver::class)]
class Category extends Model
{
    use HasTranslations, SoftDeletes;

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['name', 'slug'];

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'home_style' => CategoryHomeStyle::class,
            'sort_order' => 'integer',
        ];
    }

    /**
     * دسته‌هایی که در سایت عمومی دیده می‌شوند: خودش فعال باشد و اگر زیردسته است، والدش هم فعال و حذف‌نشده باشد.
     * چرا scope مرکزی و نه تغییر is_active زیردسته‌ها: با غیرفعال شدن والد ستون زیردسته‌ها دست نمی‌خورد،
     * پس با فعال شدن دوباره والد، حالت قبلی هر زیردسته خودکار برمی‌گردد. (عمق مجاز دو سطح است، پس بررسی یک والد کافی است.)
     *
     * @param  Builder<Category>  $query
     * @return Builder<Category>
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query
            ->where($query->qualifyColumn('is_active'), true)
            ->where(fn (Builder $inner) => $inner
                ->whereNull($query->qualifyColumn('parent_id'))
                // رابطه parent خودش حذف نرم را اعمال می‌کند، پس والد حذف‌شده هم زیردسته را پنهان می‌کند
                ->orWhereHas('parent', fn (Builder $parent) => $parent->where('is_active', true)));
    }

    /**
     * آیا این دسته همین حالا در سایت دیده می‌شود؟ (برای نمایش وضعیت در پنل؛ بدون کوئری جدا اگر parent لود شده باشد)
     */
    public function isPubliclyVisible(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->parent_id === null) {
            return true;
        }

        $parent = $this->parent;

        return $parent instanceof Category && $parent->is_active;
    }

    /**
     * دلیل ممنوع بودن حذف، یا null اگر حذف مجاز است.
     * خبر (حتی حذف‌شده) همیشه مانع است چون ستون category_id خبر restrict است و تاریخچه نباید یتیم شود.
     * زیردسته‌ی حذف‌نشده مانع حذف نرم است؛ در حذف دائمی هر زیردسته (حتی حذف‌شده) مانع است
     * تا parent_id آن‌ها بی‌صدا null نشود.
     */
    public function deletionBlockReason(bool $permanent = false): ?string
    {
        $newsCount = $this->news()->withTrashed()->count();
        if ($newsCount > 0) {
            return 'این دسته '.PersianFormat::number($newsCount).' خبر دارد (شامل خبرهای حذف‌شده) و حذف نمی‌شود. ابتدا خبرها را به دسته دیگری منتقل کنید.';
        }

        $children = $this->children();
        $hasChildren = ($permanent ? $children->withTrashed() : $children)->exists();
        if ($hasChildren) {
            return 'این دسته زیردسته دارد و حذف نمی‌شود. ابتدا زیردسته‌ها را حذف یا به دسته دیگری منتقل کنید.';
        }

        return null;
    }

    /**
     * رابطه parent
     *
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /**
     * رابطه children
     *
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    /**
     * رابطه news
     *
     * @return HasMany<News, $this>
     */
    public function news(): HasMany
    {
        return $this->hasMany(News::class);
    }
}
