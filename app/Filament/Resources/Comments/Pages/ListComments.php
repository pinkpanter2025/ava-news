<?php

namespace App\Filament\Resources\Comments\Pages;

use App\Filament\Resources\Comments\CommentResource;
use Filament\Resources\Pages\ListRecords;

/** فهرست نظرها با فیلتر وضعیت و خبر، جستجو، تأیید/رد و پاسخ */
class ListComments extends ListRecords
{
    protected static string $resource = CommentResource::class;
}
