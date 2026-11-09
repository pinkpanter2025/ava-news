<?php

namespace App\Filament\Resources\Pages\Pages;

use App\Filament\Concerns\GuardsConcurrentEdits;
use App\Filament\Concerns\OffersDraftRecovery;
use App\Filament\Resources\Pages\PageResource;
use App\Models\Page;
use App\Services\AdminActionException;
use App\Services\Pages\PageService;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** ویرایش صفحه ثابت */
class EditPage extends EditRecord
{
    use GuardsConcurrentEdits;
    use OffersDraftRecovery;

    protected static string $resource = PageResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->initConcurrentEditGuard();
        $this->offerDraftRecovery();
    }

    protected function draftKey(): string
    {
        return 'page:'.$this->getRecord()->getKey();
    }

    protected function afterSave(): void
    {
        $this->refreshConcurrentEditGuard();
        $this->clearDraft();
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    /**
     * attributesToArray فقط ترجمه زبان فعلی را می‌دهد؛ فرم هر دو زبان را لازم دارد.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Page $page */
        $page = $this->getRecord();

        foreach (['title', 'body', 'slug', 'seo_title', 'seo_description'] as $field) {
            $data[$field] = $page->getTranslations($field);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof Page, 404);

        try {
            return app(PageService::class)->update($record, $data);
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
            $this->halt();

            return $record;
        }
    }
}
