<?php

namespace App\Models;

use App\Observers\TagObserver;
use App\Support\PersianFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Translatable\HasTranslations;

/**
 * برچسب خبر
 *
 * @property int $id
 * @property string $slug نامک اصلی (از نام فارسی)
 * @property string|null $slug_en نامک انگلیسی اختیاری
 */
#[Fillable(['name', 'slug', 'slug_en'])]
#[ObservedBy(TagObserver::class)]
class Tag extends Model
{
    use HasTranslations;

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['name'];

    /**
     * جستجو در نام فارسی/انگلیسی و نامک‌ها (بدون حساسیت به بزرگی حروف).
     * % و _ در متن جستجو به‌عنوان الگو تعبیر نمی‌شوند.
     *
     * @param  Builder<Tag>  $query
     * @return Builder<Tag>
     */
    public function scopeSearchTerm(Builder $query, string $search): Builder
    {
        $term = '%'.addcslashes($search, '%_\\').'%';

        return $query->where(fn (Builder $inner) => $inner
            ->whereRaw("json_unquote(json_extract(`name`, '$.fa')) collate utf8mb4_unicode_ci like ?", [$term])
            ->orWhereRaw("json_unquote(json_extract(`name`, '$.en')) collate utf8mb4_unicode_ci like ?", [$term])
            ->orWhere('slug', 'like', $term)
            ->orWhere('slug_en', 'like', $term));
    }

    /**
     * دلیل ممنوع بودن حذف، یا null اگر حذف مجاز است.
     * چرا حذف برچسب دارای خبر ممنوع است: حذف، برچسب را بی‌صدا از همه خبرها برمی‌داشت (cascade)؛
     * راه درست برای چنین برچسبی «ادغام» در برچسب دیگر است.
     */
    public function deletionBlockReason(): ?string
    {
        // خبر حذف‌شده هم حساب می‌شود: با بازگردانی خبر، برچسبش نباید گم شده باشد
        $count = $this->news()->withTrashed()->count();

        return $count > 0
            ? 'این برچسب روی '.PersianFormat::number($count).' خبر است و حذف نمی‌شود. اگر برچسب تکراری است آن را با برچسب دیگر ادغام کنید.'
            : null;
    }

    /**
     * رابطه news
     *
     * @return BelongsToMany<News, $this>
     */
    public function news(): BelongsToMany
    {
        return $this->belongsToMany(News::class, 'news_tag');
    }
}
