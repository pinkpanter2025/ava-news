<?php

namespace App\Policies;

use App\Models\Media;
use App\Models\User;

/**
 * سطح دسترسی رسانه‌ها.
 * دو لایه مثل اخبار: دسترسی spatie (media.*) و مالکیت؛ دبیر به بالا (news.publish) همه رسانه‌ها را مدیریت می‌کند
 * و خبرنگار فقط رسانه‌ای را که خودش آپلود کرده می‌بیند و alt آن را ویرایش می‌کند (هماهنگ با NewsFormData::canEditAlt).
 */
class MediaPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('media.view');
    }

    public function view(User $user, Media $media): bool
    {
        return $user->can('media.view') && $this->canManage($user, $media);
    }

    public function create(User $user): bool
    {
        return $user->can('media.create');
    }

    public function update(User $user, Media $media): bool
    {
        return $user->can('media.update') && $this->canManage($user, $media);
    }

    public function delete(User $user, Media $media): bool
    {
        return $user->can('media.delete') && $this->canManage($user, $media);
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('media.delete');
    }

    /** دبیر به بالا یا آپلودکننده */
    private function canManage(User $user, Media $media): bool
    {
        return NewsPolicy::managesAll($user)
            || ($media->uploaded_by !== null && $media->uploaded_by === $user->getKey());
    }
}
