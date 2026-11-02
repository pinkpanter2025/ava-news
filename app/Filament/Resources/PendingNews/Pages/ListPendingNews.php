<?php

namespace App\Filament\Resources\PendingNews\Pages;

use App\Filament\Resources\PendingNews\PendingNewsResource;
use Filament\Resources\Pages\ListRecords;

class ListPendingNews extends ListRecords
{
    protected static string $resource = PendingNewsResource::class;

    protected static ?string $title = 'صف تأیید';
}
