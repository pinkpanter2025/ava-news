<?php

namespace App\Policies;

use App\Models\AiProvider;
use App\Models\User;

/**
 * ارائه‌دهنده‌های هوش مصنوعی: فقط مدیر کل.
 * چرا بررسی نقش، نه فقط دسترسی: کلید API و هزینه حساس‌اند و حتی دادن دستی دسترسی ai.manage به نقش دیگر نباید آن را باز کند.
 */
class AiProviderPolicy
{
    private function allows(User $user): bool
    {
        return $user->hasRole('super_admin') && $user->can('ai.manage');
    }

    public function viewAny(User $user): bool
    {
        return $this->allows($user);
    }

    public function view(User $user, AiProvider $provider): bool
    {
        return $this->allows($user);
    }

    public function create(User $user): bool
    {
        return $this->allows($user);
    }

    public function update(User $user, AiProvider $provider): bool
    {
        return $this->allows($user);
    }

    public function delete(User $user, AiProvider $provider): bool
    {
        return $this->allows($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->allows($user);
    }
}
