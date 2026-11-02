<?php

namespace App\Observers;

use App\Models\Media;

/**
 * قفل حذف رسانه در لایه مدل.
 * چرا اینجا: دکمه حذف، حذف گروهی و هر مسیر آینده (کنسول، API) از delete() می‌گذرند؛
 * رکورد تصویر در حال استفاده هرگز حذف نمی‌شود. فایل روی دیسک در هیچ حالتی پاک نمی‌شود (قانون حفظ داده).
 */
class MediaObserver
{
    /** false = لغو حذف */
    public function deleting(Media $media): ?bool
    {
        return $media->deletionBlockReason() === null ? null : false;
    }
}
