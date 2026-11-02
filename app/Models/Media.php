<?php

namespace App\Models;

use App\Observers\MediaObserver;
use App\Policies\NewsPolicy;
use App\Support\PersianFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Spatie\Translatable\HasTranslations;

/**
 * فایل رسانه‌ای
 *
 * @property int $id
 * @property string $path
 * @property string $disk
 * @property string $mime
 * @property int|null $uploaded_by
 * @property array<string, array{path: string, width: int, height: int}>|null $sizes
 */
#[Fillable(['path', 'disk', 'mime', 'size', 'width', 'height', 'alt', 'sizes', 'uploaded_by'])]
// شناسه آپلودکننده داخلی است و در خروجی JSON عمومی نمی‌آید
#[Hidden(['uploaded_by'])]
#[ObservedBy(MediaObserver::class)]
class Media extends Model
{
    use HasTranslations;

    /** نام جدول صریح، چون جمع‌بندی خودکار لاراول برای این نام درست نیست */
    protected $table = 'media';

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['alt'];

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'sizes' => 'array',
        ];
    }

    /**
     * مسیر نسخه‌ای با اندازه مشخص (thumb, medium, large)؛ اگر نبود مسیر اصلی برمی‌گردد.
     * چرا اینجا: فهرست پنل و سایت عمومی هر دو بدون دانستن ساختار JSON تصویر کوچک را می‌گیرند.
     */
    public function pathForSize(string $size): string
    {
        return $this->sizes[$size]['path'] ?? $this->path;
    }

    /** آدرس عمومی نسخه‌ای با اندازه مشخص */
    public function urlForSize(string $size = 'large'): string
    {
        return Storage::disk($this->disk)->url($this->pathForSize($size));
    }

    /**
     * رسانه‌هایی که کاربر اجازه دیدنشان را دارد: دبیر به بالا همه، بقیه (خبرنگار) فقط رسانه خودشان.
     * چرا در کوئری: فهرست، جستجو، عملیات گروهی و باز کردن مستقیم آدرس همه از همین scope می‌گذرند.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return NewsPolicy::managesAll($user)
            ? $query
            : $query->where($query->qualifyColumn('uploaded_by'), $user->getKey());
    }

    /**
     * دلیل ممنوع بودن حذف رکورد، یا null اگر حذف مجاز است.
     * چرا: حذف تصویر در حال استفاده، تصویر اصلی خبرها را بی‌صدا خالی می‌کرد (کلید خارجی nullOnDelete)
     * و خبر منتشرشده بدون تصویر می‌ماند. خبر حذف‌شده هم حساب می‌شود تا با بازگردانی خبر تصویرش گم نشده باشد.
     */
    public function deletionBlockReason(): ?string
    {
        $count = $this->featuredInNews()->withTrashed()->count();

        return $count > 0
            ? 'این تصویر تصویر اصلی '.PersianFormat::number($count).' خبر است و حذف نمی‌شود. ابتدا در آن خبرها تصویر دیگری بگذارید.'
            : null;
    }

    /**
     * خبرهایی که این تصویر را تصویر اصلی خود کرده‌اند.
     * (تصویرهای داخل متن خبر عمداً بررسی نمی‌شوند: جستجوی مسیر داخل متن JSON همه خبرها گران است.)
     *
     * @return HasMany<News, $this>
     */
    public function featuredInNews(): HasMany
    {
        return $this->hasMany(News::class, 'featured_media_id');
    }

    /**
     * رابطه uploader
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
