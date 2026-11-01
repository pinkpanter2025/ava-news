<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Translatable\HasTranslations;

/** فایل رسانه‌ای */
#[Fillable(['path', 'disk', 'mime', 'size', 'width', 'height', 'alt', 'sizes', 'uploaded_by'])]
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
     * رابطه uploader
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
