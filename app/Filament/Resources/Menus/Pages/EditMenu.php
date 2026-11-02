<?php

namespace App\Filament\Resources\Menus\Pages;

use App\Filament\Resources\Menus\MenuResource;
use App\Models\Menu;
use App\Services\Support\LocalizedFields;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** ویرایش عنوان منو و آیتم‌های آن (زیر فرم، در جدول آیتم‌ها) */
class EditMenu extends EditRecord
{
    protected static string $resource = MenuResource::class;

    /**
     * attributesToArray فقط ترجمه زبان فعلی را می‌دهد؛ فرم هر دو زبان را لازم دارد.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Menu $menu */
        $menu = $this->getRecord();
        $data['title'] = $menu->getTranslations('title');

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof Menu, 404);

        // زبان خالی‌شده از مدل هم برداشته شود؛ جایگاه (location) هرگز از فرم عوض نمی‌شود
        LocalizedFields::replace($record, 'title', LocalizedFields::clean($data['title'] ?? []));
        $record->save();

        return $record;
    }
}
