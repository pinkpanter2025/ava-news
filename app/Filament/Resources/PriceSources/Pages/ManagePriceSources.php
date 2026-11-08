<?php

namespace App\Filament\Resources\PriceSources\Pages;

use App\Filament\Resources\PriceSources\PriceSourceResource;
use App\Services\Prices\NobitexPriceSources;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

/** فهرست و مدیریت منابع قیمت (ساخت و ویرایش در مودال) */
class ManagePriceSources extends ManageRecords
{
    protected static string $resource = PriceSourceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // انتخاب ارزهای نوبیتکس؛ منبع هر ارز ساخته یا روشن می‌شود و بقیه خاموش می‌شوند
            Action::make('nobitex')
                ->label('منبع نوبیتکس (تتر و رمزارز)')
                ->icon(Heroicon::OutlinedCurrencyDollar)
                ->color('gray')
                ->visible(fn (): bool => PriceSourceResource::canCreate())
                ->modalHeading('منبع نوبیتکس')
                ->modalDescription('قیمت از API عمومی نوبیتکس هر ۵ دقیقه خوانده می‌شود و از ریال به تومان تبدیل می‌شود. قاعده‌های معمول منابع (سقف تغییر ۱۵٪ و هشدار، اولویت ورود دستی) برقرار است. ارزهای انتخاب‌نشده خاموش می‌شوند.')
                ->modalSubmitActionLabel('ذخیره')
                ->fillForm(fn (): array => ['coins' => app(NobitexPriceSources::class)->active() ?: NobitexPriceSources::DEFAULTS])
                ->schema([
                    CheckboxList::make('coins')
                        ->label('ارزها')
                        ->options(array_map(fn (array $names): string => $names[0], NobitexPriceSources::COINS))
                        ->columns(2),
                ])
                ->action(function (array $data): void {
                    abort_unless(PriceSourceResource::canCreate(), 403);

                    $count = app(NobitexPriceSources::class)->sync(array_values(array_filter((array) ($data['coins'] ?? []), 'is_string')));
                    Notification::make()->success()->title('منبع نوبیتکس ذخیره شد: '.$count.' ارز فعال')->send();
                }),
            ...parent::getHeaderActions(),
        ];
    }
}
