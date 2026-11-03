<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\StaffUserResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست و مدیریت کارکنان پنل (ساخت و ویرایش در مودال) */
class ManageStaffUsers extends ManageRecords
{
    protected static string $resource = StaffUserResource::class;
}
