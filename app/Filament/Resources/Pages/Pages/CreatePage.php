<?php

namespace App\Filament\Resources\Pages\Pages;

use App\Filament\Concerns\OffersDraftRecovery;
use App\Filament\Resources\Pages\PageResource;
use App\Models\Page;
use App\Services\AdminActionException;
use App\Services\Pages\PageService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** ساخت صفحه ثابت؛ نامک یکتا و متن اجباری فارسی در PageService اجبار می‌شود */
class CreatePage extends CreateRecord
{
    use OffersDraftRecovery;

    protected static string $resource = PageResource::class;

    public function mount(): void
    {
        parent::mount();
        $this->offerDraftRecovery();
    }

    protected function draftKey(): string
    {
        return 'page:new';
    }

    protected function afterCreate(): void
    {
        $this->clearDraft();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PageService::class)->create($data);
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
            $this->halt();

            return new Page;
        }
    }
}
