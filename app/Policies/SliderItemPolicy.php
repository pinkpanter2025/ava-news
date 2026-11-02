<?php

namespace App\Policies;

use App\Models\SliderItem;
use App\Models\User;

/** سطح دسترسی اسلایدر (slider.*)؛ همه به دبیر به بالا داده شده است */
class SliderItemPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('slider.view');
    }

    public function view(User $user, SliderItem $item): bool
    {
        return $user->can('slider.view');
    }

    public function create(User $user): bool
    {
        return $user->can('slider.create');
    }

    public function update(User $user, SliderItem $item): bool
    {
        return $user->can('slider.update');
    }

    public function delete(User $user, SliderItem $item): bool
    {
        return $user->can('slider.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('slider.delete');
    }

    /** جابه‌جایی ترتیب با کشیدن و رها کردن */
    public function reorder(User $user): bool
    {
        return $user->can('slider.update');
    }
}
