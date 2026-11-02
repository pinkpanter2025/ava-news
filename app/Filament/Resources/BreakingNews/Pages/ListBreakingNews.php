<?php

namespace App\Filament\Resources\BreakingNews\Pages;

use App\Filament\Resources\BreakingNews\BreakingNewsResource;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\News\BreakingNewsService;
use App\Support\PersianFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

/** فهرست خبرهای فوری فعال + ویرایش ساعت پیش‌فرض فوری بودن */
class ListBreakingNews extends ListRecords
{
    protected static string $resource = BreakingNewsResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('hours')
                ->label(fn (): string => 'ساعت خبر فوری: '.PersianFormat::number(app(BreakingNewsService::class)->hours()))
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->color('gray')
                ->modalHeading('ساعت خبر فوری')
                ->modalDescription('مدت فوری ماندن یک خبر از لحظه فوری شدن، و مقدار هر بار تمدید.')
                ->fillForm(fn (): array => ['hours' => app(BreakingNewsService::class)->hours()])
                ->schema([
                    TextInput::make('hours')
                        ->label('ساعت')
                        ->required()
                        ->numeric()
                        ->integer()
                        ->minValue(BreakingNewsService::MIN_HOURS)
                        ->maxValue(BreakingNewsService::MAX_HOURS)
                        ->helperText('عدد بین '.PersianFormat::number(BreakingNewsService::MIN_HOURS).' تا '.PersianFormat::number(BreakingNewsService::MAX_HOURS)),
                ])
                ->action(function (array $data): void {
                    $actor = Filament::auth()->user();

                    try {
                        abort_unless($actor instanceof User, 403);

                        app(BreakingNewsService::class)->setHours((int) $data['hours'], $actor);
                    } catch (AdminActionException $exception) {
                        Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();

                        return;
                    }

                    Notification::make()->success()->title('ساعت خبر فوری ذخیره شد')->send();
                }),
        ];
    }
}
