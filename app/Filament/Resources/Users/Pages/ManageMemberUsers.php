<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\MemberUserResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست اعضای سایت (فقط مشاهده و فعال/غیرفعال) */
class ManageMemberUsers extends ManageRecords
{
    protected static string $resource = MemberUserResource::class;
}
