<?php

namespace App\Filament\Resources\Polls\Pages;

use App\Filament\Resources\Polls\PollResource;
use App\Models\Poll;
use App\Services\AdminActionException;
use App\Services\Polls\PollService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** ساخت نظرسنجی؛ ذخیره از PollService می‌گذرد (قواعد تاریخ و خبر)، گزینه‌ها را Repeater بعد از آن ذخیره می‌کند */
class CreatePoll extends CreateRecord
{
    protected static string $resource = PollResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PollService::class)->save(new Poll, $data);
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
            $this->halt();

            return new Poll;
        }
    }
}
