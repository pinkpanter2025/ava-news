<?php

namespace App\Filament\Resources\AdSlots\Pages;

use App\Filament\Resources\AdSlots\AdSlotResource;
use App\Models\AdSlot;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Ads\AdSlotService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** ویرایش یک جایگاه تبلیغاتی؛ همه قواعد (از جمله «کد فقط مدیر کل») در AdSlotService اجبار می‌شود */
class EditAdSlot extends EditRecord
{
    protected static string $resource = AdSlotResource::class;

    /**
     * نوع تبلیغ به‌صورت مقدار رشته‌ای وارد فرم می‌شود. کد فقط برای مدیر کل وارد state فرم می‌شود
     * (state فرم به مرورگر می‌رود؛ دبیر هرگز کد را نمی‌بیند).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var AdSlot $slot */
        $slot = $this->getRecord();

        $data['type'] = $slot->type->value;
        $data['code'] = AdSlotResource::canManageCode() ? $slot->code : null;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->guard((string) config('admin.guard'))->user();
        abort_unless($actor instanceof User && $record instanceof AdSlot, 403);

        try {
            return app(AdSlotService::class)->update($record, $data, $actor);
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
            $this->halt();

            return $record;
        }
    }
}
