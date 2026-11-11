<?php

namespace App\Policies;

use App\Models\AiProvider;
use App\Models\User;

/** ارائه‌دهنده‌ها و مدل‌های هوش مصنوعی: فقط مدیر کل با دسترسی ai.manage (مثل «تنظیمات هوش مصنوعی») */
class AiProviderPolicy
{
    private function allowed(User $user): bool
    {
        return $user->hasRole('super_admin') && $user->can('ai.manage');
    }

    public function viewAny(User $user): bool
    {
        return $this->allowed($user);
    }

    public function view(User $user, AiProvider $record): bool
    {
        return $this->allowed($user);
    }

    public function create(User $user): bool
    {
        return $this->allowed($user);
    }

    public function update(User $user, AiProvider $record): bool
    {
        return $this->allowed($user);
    }

    public function delete(User $user, AiProvider $record): bool
    {
        return $this->allowed($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->allowed($user);
    }
}
