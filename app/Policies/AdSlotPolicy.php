<?php

namespace App\Policies;

use App\Models\AdSlot;
use App\Models\User;

/**
 * سطح دسترسی تبلیغات.
 * تبلیغ تصویری: ads.* برای دبیر به بالا. جایگاه کدی (نوع کد یا دارای کد): فقط نقش مدیر کل.
 * چرا بر پایه نقش و نه دسترسی spatie: کد تبلیغ در سایت عمومی اجرا می‌شود و نباید با تغییر دستی دسترسی‌ها در اختیار کسی بیفتد.
 * ساخت و حذف جایگاه هرگز مجاز نیست (پنج جایگاه ثابت)؛ مدیر کل با Gate::before از policy رد می‌شود،
 * پس خود Resource هم ساخت و حذف را بسته است.
 */
class AdSlotPolicy
{
    /** نقشی که اجازه کار با کد تبلیغ دارد */
    public const CODE_ROLE = 'super_admin';

    public static function canManageCode(User $user): bool
    {
        return $user->hasRole(self::CODE_ROLE);
    }

    public function viewAny(User $user): bool
    {
        return $user->can('ads.view');
    }

    public function view(User $user, AdSlot $slot): bool
    {
        return $user->can('ads.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AdSlot $slot): bool
    {
        if ($slot->holdsCode() && ! self::canManageCode($user)) {
            return false;
        }

        return $user->can('ads.update');
    }

    public function delete(User $user, AdSlot $slot): bool
    {
        return false;
    }
}
