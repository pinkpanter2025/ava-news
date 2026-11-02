<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Spatie\Translatable\HasTranslations;

/**
 * فایل رسانه‌ای
 *
 * @property int $id
 * @property string $path
 * @property string $disk
 * @property array<string, array{path: string, width: int, height: int}>|null $sizes
 */
#[Fillable(['path', 'disk', 'mime', 'size', 'width', 'height', 'alt', 'sizes', 'uploaded_by'])]
// شناسه آپلودکننده داخلی است و در خروجی JSON عمومی نمی‌آید
#[Hidden(['uploaded_by'])]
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
     * رابطه uploader
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
