<?php

namespace App\Filament\Resources\AiJobs\Pages;

use App\Filament\Resources\AiJobs\AiJobResource;
use Filament\Resources\Pages\ListRecords;

/** فهرست کارهای هوش مصنوعی (فقط مشاهده) */
class ListAiJobs extends ListRecords
{
    protected static string $resource = AiJobResource::class;
}
