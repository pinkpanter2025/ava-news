<?php

namespace App\Filament\Resources\Categories\Pages;

use App\Filament\Resources\Categories\CategoryResource;
use Filament\Resources\Pages\ManageRecords;

/** فهرست و مدیریت دسته‌ها (ساخت و ویرایش در مودال؛ دکمه‌ها در جدول تعریف شده‌اند) */
class ManageCategories extends ManageRecords
{
    protected static string $resource = CategoryResource::class;
}
