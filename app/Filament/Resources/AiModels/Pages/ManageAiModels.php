<?php

namespace App\Filament\Resources\AiModels\Pages;

use App\Filament\Resources\AiModels\AiModelResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست و مدیریت مدل‌های هر ارائه‌دهنده (ساخت و ویرایش در مودال) */
class ManageAiModels extends ManageRecords
{
    protected static string $resource = AiModelResource::class;
}
