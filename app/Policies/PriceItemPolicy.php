<?php

namespace App\Policies;

use App\Models\PriceItem;
use App\Models\User;

/** اقلام بازار و ثبت قیمت (prices.*)؛ دبیر به بالا */
class PriceItemPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('prices.view');
    }

    public function view(User $user, PriceItem $item): bool
    {
        return $user->can('prices.view');
    }

    public function create(User $user): bool
    {
        return $user->can('prices.update');
    }

    public function update(User $user, PriceItem $item): bool
    {
        return $user->can('prices.update');
    }

    public function delete(User $user, PriceItem $item): bool
    {
        return $user->can('prices.update');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('prices.update');
    }
}
