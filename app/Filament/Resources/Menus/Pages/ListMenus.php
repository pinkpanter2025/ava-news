<?php

namespace App\Filament\Resources\Menus\Pages;

use App\Filament\Resources\Menus\MenuResource;
use Filament\Resources\Pages\ListRecords;

/** فهرست دو منوی ثابت سایت */
class ListMenus extends ListRecords
{
    protected static string $resource = MenuResource::class;
}
