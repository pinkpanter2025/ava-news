<?php

namespace App\Filament\Resources\RssFeeds\Pages;

use App\Filament\Resources\RssFeeds\RssFeedResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست و مدیریت فیدهای RSS (ساخت و ویرایش در مودال) */
class ManageRssFeeds extends ManageRecords
{
    protected static string $resource = RssFeedResource::class;
}
