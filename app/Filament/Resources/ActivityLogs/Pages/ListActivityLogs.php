<?php

namespace App\Filament\Resources\ActivityLogs\Pages;

use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use Filament\Resources\Pages\ListRecords;

/** فهرست فعالیت‌ها (فقط مشاهده) */
class ListActivityLogs extends ListRecords
{
    protected static string $resource = ActivityLogResource::class;
}
