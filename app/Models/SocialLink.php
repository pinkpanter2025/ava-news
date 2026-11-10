<?php

namespace App\Models;

use App\Services\Social\SocialLinkService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * شبکه اجتماعی سایت (نام، آدرس https، آیکون، ترتیب، فعال)
 *
 * @property int $id
 * @property string $name
 * @property string|null $url null = هنوز لینکی وارد نشده (آیکون فوتر کم‌رنگ و غیرقابل کلیک)
 * @property string $icon
 * @property string|null $custom_icon
 * @property int $sort_order
 * @property bool $is_active
 */
#[Fillable(['name', 'url', 'icon', 'custom_icon', 'sort_order', 'is_active'])]
class SocialLink extends Model
{
    /** هر تغییر (فقط از مسیر مدل) کش فهرست عمومی را پاک می‌کند */
    protected static function booted(): void
    {
        static::saved(fn () => SocialLinkService::flush());
        static::deleted(fn () => SocialLinkService::flush());
    }

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
