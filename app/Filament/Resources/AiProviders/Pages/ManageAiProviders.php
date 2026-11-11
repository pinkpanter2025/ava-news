<?php

namespace App\Filament\Resources\AiProviders\Pages;

use App\Filament\Resources\AiProviders\AiProviderResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست و مدیریت ارائه‌دهنده‌های سفارشی هوش مصنوعی (ساخت و ویرایش در مودال) */
class ManageAiProviders extends ManageRecords
{
    protected static string $resource = AiProviderResource::class;
}
