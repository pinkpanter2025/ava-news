<?php

namespace App\Filament\Resources\PriceSources\Pages;

use App\Filament\Resources\PriceSources\PriceSourceResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست و مدیریت منابع قیمت (ساخت و ویرایش در مودال) */
class ManagePriceSources extends ManageRecords
{
    protected static string $resource = PriceSourceResource::class;
}
