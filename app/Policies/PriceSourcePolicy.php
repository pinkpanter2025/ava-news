<?php

namespace App\Policies;

use App\Models\PriceSource;
use App\Models\User;

/** منابع قیمت (مدیریت؛ خواندن خودکار در فاز ۵) (prices.*)؛ دبیر به بالا */
class PriceSourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('prices.view');
    }

    public function view(User $user, PriceSource $source): bool
    {
        return $user->can('prices.view');
    }

    public function create(User $user): bool
    {
        return $user->can('prices.update');
    }

    public function update(User $user, PriceSource $source): bool
    {
        return $user->can('prices.update');
    }

    public function delete(User $user, PriceSource $source): bool
    {
        return $user->can('prices.update');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('prices.update');
    }
}
