<?php

namespace App\Filament\Concerns;

use App\Models\User;
use App\Services\Dashboard\DashboardAudience;
use Filament\Facades\Filament;

/** تعیین مخاطب داشبورد از کاربر واردشده به پنل؛ مشترک بین همه ویجت‌ها */
trait ResolvesDashboardAudience
{
    protected static function audience(): DashboardAudience
    {
        $user = Filament::auth()->user();

        return DashboardAudience::for($user instanceof User ? $user : null);
    }
}
