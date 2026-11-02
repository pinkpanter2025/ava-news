<?php

namespace App\Filament\Resources\ContactMessages\Pages;

use App\Filament\Resources\ContactMessages\ContactMessageResource;
use Filament\Resources\Pages\ListRecords;

/** فهرست پیام‌های تماس با فیلتر خوانده/نخوانده و پاسخ‌داده‌شده */
class ListContactMessages extends ListRecords
{
    protected static string $resource = ContactMessageResource::class;
}
