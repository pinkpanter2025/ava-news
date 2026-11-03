<?php

namespace App\Filament\Resources\RssItems\Pages;

use App\Filament\Resources\RssItems\RssItemResource;
use Filament\Resources\Pages\ListRecords;

/** فهرست خبرهای خام RSS (فقط مشاهده) */
class ListRssItems extends ListRecords
{
    protected static string $resource = RssItemResource::class;
}
