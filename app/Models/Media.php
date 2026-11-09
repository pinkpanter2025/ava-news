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
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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
 * @property array<string, mixed>|null $sizes نسخه‌ها (thumb, small, medium, large) + original + legacy؛ هر مورد {path, width, height}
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

    /**
     * مقدار srcset همه‌ی نسخه‌های WebP (به ترتیب عرض)؛ اصل و نسخه‌های قدیمی نمی‌آیند.
     * عرض هر نسخه از خود sizes خوانده می‌شود، پس رسانه‌ی قدیمی (۳۲۰/۸۰۰/۱۶۰۰) و جدید (۳۲۰/۶۴۰/۹۶۰/۱۲۸۰) هر دو درست کار می‌کنند.
     */
    public function srcset(): string
    {
        $byWidth = [];
        foreach ((array) $this->sizes as $key => $version) {
            if (in_array($key, ['original', 'legacy'], true) || ! isset($version['path'], $version['width'])) {
                continue;
            }
            $byWidth[(int) $version['width']] = Storage::disk($this->disk)->url($version['path']).' '.(int) $version['width'].'w';
        }
        ksort($byWidth);

        return implode(', ', $byWidth);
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
        $featured = $this->featuredInNews()->withTrashed()->count();

        if ($featured > 0) {
            return 'این تصویر تصویر اصلی '.PersianFormat::number($featured).' خبر است و حذف نمی‌شود. ابتدا در آن خبرها تصویر دیگری بگذارید.';
        }

        // تصویر داخل متن خبر: از جدول media_news (پر شده هنگام ذخیره خبر) خوانده می‌شود، نه جستجوی متن JSON
        $inBody = $this->usedInNews()->withTrashed()->count();

        return $inBody > 0
            ? 'این تصویر داخل متن '.PersianFormat::number($inBody).' خبر استفاده شده و حذف نمی‌شود. ابتدا آن را از متن خبرها بردارید.'
            : null;
    }

    /**
     * خبرهایی که این تصویر را تصویر اصلی خود کرده‌اند (ستون مستقیم خبر؛ منبع حقیقت تصویر اصلی).
     *
     * @return HasMany<News, $this>
     */
    public function featuredInNews(): HasMany
    {
        return $this->hasMany(News::class, 'featured_media_id');
    }

    /**
     * همه خبرهای استفاده‌کننده (تصویر اصلی یا داخل متن) از جدول media_news.
     * در pivot ستون usage یکی از featured، body یا both است.
     *
     * @return BelongsToMany<News, $this>
     */
    public function usedInNews(): BelongsToMany
    {
        return $this->belongsToMany(News::class, 'media_news')->withPivot('usage');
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
