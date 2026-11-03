<?php

namespace App\Filament\Resources\Redirects\Pages;

use App\Filament\Resources\Redirects\RedirectResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست و مدیریت ریدایرکت‌ها (ساخت و ویرایش در مودال) */
class ManageRedirects extends ManageRecords
{
    protected static string $resource = RedirectResource::class;
}
