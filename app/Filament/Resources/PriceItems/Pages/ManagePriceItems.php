<?php

namespace App\Filament\Resources\PriceItems\Pages;

use App\Filament\Resources\PriceItems\PriceItemResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست و مدیریت اقلام بازار (ساخت و ویرایش در مودال) */
class ManagePriceItems extends ManageRecords
{
    protected static string $resource = PriceItemResource::class;
}
