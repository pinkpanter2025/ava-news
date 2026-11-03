<?php

namespace App\Filament\Resources\ContactMessages\Pages;

use App\Filament\Resources\ContactMessages\ContactMessageResource;
use App\Models\ContactMessage;
use App\Services\Contact\ContactMessageService;
use Filament\Resources\Pages\ViewRecord;

/** مشاهده‌ی پیام؛ باز کردن آن، پیام را خوانده می‌کند (با save مدل) */
class ViewContactMessage extends ViewRecord
{
    protected static string $resource = ContactMessageResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        /** @var ContactMessage $message */
        $message = $this->getRecord();
        app(ContactMessageService::class)->markRead($message);
    }

    protected function getHeaderActions(): array
    {
        return [
            ContactMessageResource::replyAction(),
            ContactMessageResource::recordReplyAction(),
            ContactMessageResource::toggleReadAction(),
        ];
    }
}
