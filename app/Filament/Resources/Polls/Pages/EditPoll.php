<?php

namespace App\Filament\Resources\Polls\Pages;

use App\Filament\Resources\Polls\PollResource;
use App\Models\Poll;
use App\Services\AdminActionException;
use App\Services\Polls\PollService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** ویرایش نظرسنجی با نتایج زنده؛ حذف گزینه‌ی دارای رأی از فرم هم رد می‌شود */
class EditPoll extends EditRecord
{
    protected static string $resource = PollResource::class;

    /**
     * attributesToArray فقط ترجمه زبان فعلی را می‌دهد؛ فرم هر دو زبان را لازم دارد.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Poll $poll */
        $poll = $this->getRecord();
        $data['question'] = $poll->getTranslations('question');

        return $data;
    }

    /**
     * قفل رأی سمت سرور: درخواست Livewire قابل دستکاری است و گزینه‌ی دارای رأی را می‌شود بی‌صدا از فرم برداشت.
     * اینجا قبل از هر ذخیره‌ای بررسی می‌شود تا نه سؤال و نه گزینه‌ها تغییر نکنند.
     */
    protected function beforeSave(): void
    {
        /** @var Poll $poll */
        $poll = $this->getRecord();
        $state = $this->data['options'] ?? [];

        try {
            app(PollService::class)->assertVotedOptionsKept(
                $poll,
                PollService::optionIdsFromRepeaterState(is_array($state) ? $state : []),
            );
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
            $this->halt();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof Poll, 404);

        try {
            return app(PollService::class)->save($record, $data);
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
            $this->halt();

            return $record;
        }
    }
}
