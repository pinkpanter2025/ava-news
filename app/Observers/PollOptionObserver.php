<?php

namespace App\Observers;

use App\Models\PollOption;

/**
 * قفل حذف گزینه‌ی دارای رأی در لایه مدل (فرم Repeater، عملیات گروهی و هر مسیر دیگر).
 * چرا: کلید خارجی poll_votes به گزینه cascade است و حذف گزینه، رأی‌ها را برای همیشه پاک می‌کند.
 */
class PollOptionObserver
{
    /** false = لغو حذف */
    public function deleting(PollOption $option): ?bool
    {
        return $option->deletionBlockReason() === null ? null : false;
    }
}
