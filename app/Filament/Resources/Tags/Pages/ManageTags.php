<?php

namespace App\Filament\Resources\Tags\Pages;

use App\Filament\Resources\Tags\TagResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست و مدیریت برچسب‌ها (ساخت و ویرایش در مودال؛ دکمه‌ها در جدول تعریف شده‌اند) */
class ManageTags extends ManageRecords
{
    protected static string $resource = TagResource::class;
}
