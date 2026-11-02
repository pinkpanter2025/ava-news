<?php

namespace App\Observers;

use App\Models\Poll;

/**
 * قفل حذف نظرسنجی دارای رأی در لایه مدل.
 * چرا اینجا: حذف از دکمه، عملیات گروهی یا هر مسیر آینده (کنسول، API) از delete() می‌گذرد؛
 * بدون این قفل، cascade دیتابیس همه رأی‌ها را بی‌صدا پاک می‌کرد.
 */
class PollObserver
{
    /** false = لغو حذف */
    public function deleting(Poll $poll): ?bool
    {
        return $poll->deletionBlockReason() === null ? null : false;
    }
}
