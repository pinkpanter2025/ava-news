<?php

namespace App\Filament\Resources\PriceItems;

use App\Enums\PriceRecordSource;
use App\Filament\Resources\PriceItems\Pages\ManagePriceItems;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Prices\EffectivePrice;
use App\Services\Prices\PriceService;
use App\Support\PersianFormat;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * اقلام بازار (تیکر): نام دوزبانه، واحد، ترتیب، نمایش در نوار و جدول، ثبت دستی قیمت و نمودار تاریخچه.
 * دسترسی با PriceItemPolicy (prices.*؛ دبیر به بالا). منطق ثبت قیمت و ترتیب در PriceService است، نه در فرم.
 */
class PriceItemResource extends Resource
{
    protected static ?string $model = PriceItem::class;

    protected static ?string $slug = 'price-items';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'قیمت بازار';

    protected static ?string $modelLabel = 'قلم بازار';

    protected static ?string $pluralModelLabel = 'اقلام بازار';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('key')
                ->label('کلید (انگلیسی)')
                ->helperText('شناسه ثابت برای استفاده در سایت؛ بعد از ساخت قابل تغییر نیست. فقط حروف کوچک انگلیسی، عدد و زیرخط.')
                ->required()
                ->maxLength(50)
                ->regex('/^[a-z][a-z0-9_]{1,49}$/')
                ->unique(PriceItem::class, 'key', ignoreRecord: true)
                ->disabled(fn (?PriceItem $record): bool => $record?->exists === true)
                ->dehydrated(fn (?PriceItem $record): bool => $record?->exists !== true)
                ->extraInputAttributes(['dir' => 'ltr']),
            TextInput::make('name.fa')->label('نام فارسی')->required()->maxLength(100),
            TextInput::make('name.en')->label('نام انگلیسی (اختیاری)')->maxLength(100)->extraInputAttributes(['dir' => 'ltr']),
            TextInput::make('unit')->label('واحد')->helperText('مثل تومان، دلار یا امتیاز')->required()->maxLength(30),
            Toggle::make('show_in_ticker')->label('نمایش در نوار قیمت')->default(true),
            Toggle::make('show_in_table')->label('نمایش در جدول قیمت')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->addSelect([
                // آخرین قیمت و درصد تغییر با زیرکوئری، بدون N+1
                'latest_price' => self::latestHistory('price'),
                'latest_change' => self::latestHistory('change_percent'),
                'latest_at' => self::latestHistory('recorded_at'),
            ]))
            ->defaultSort('sort_order')
            ->paginated(false)
            ->columns([
                TextColumn::make('sort_order')->label('ترتیب')->state(fn (PriceItem $record): string => PersianFormat::number((int) $record->sort_order)),
                TextColumn::make('name')
                    ->label('نام')
                    ->state(fn (PriceItem $record): string => $record->getTranslation('name', 'fa'))
                    ->description(fn (PriceItem $record): string => $record->key),
                TextColumn::make('unit')->label('واحد'),
                TextColumn::make('latest_price')
                    ->label('قیمت نمایشی')
                    ->state(fn (PriceItem $record): string => self::effective($record) === null
                        ? 'ثبت نشده'
                        : PersianFormat::number((float) self::effective($record)['history']->price, 2))
                    ->description(function (PriceItem $record): ?string {
                        $change = self::effective($record)['history']->change_percent ?? null;

                        return $change === null ? null : 'تغییر: '.self::formatChange((float) $change);
                    }),
                TextColumn::make('price_mode')
                    ->label('منبع قیمت')
                    ->badge()
                    ->state(fn (PriceItem $record): string => match (self::effective($record)['mode'] ?? null) {
                        'auto' => 'خودکار',
                        'manual' => 'دستی',
                        default => '—',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'خودکار' => 'success',
                        'دستی' => 'warning',
                        default => 'gray',
                    })
                    ->description(fn (PriceItem $record): ?string => (self::effective($record)['fallback'] ?? false) ? 'خودکار کهنه یا خطادار است' : null),
                TextColumn::make('latest_at')
                    ->label('زمان به‌روزرسانی')
                    ->state(fn (PriceItem $record): string => self::effective($record) === null
                        ? '—'
                        : PersianFormat::ago(self::effective($record)['history']->recorded_at))
                    ->description(fn (PriceItem $record): ?string => self::effective($record) === null ? null : PersianFormat::dateTime(self::effective($record)['history']->recorded_at)),
                TextColumn::make('show_in_ticker')
                    ->label('نوار')
                    ->badge()
                    ->state(fn (PriceItem $record): string => $record->show_in_ticker ? 'بله' : 'خیر')
                    ->color(fn (string $state): string => $state === 'بله' ? 'success' : 'gray'),
                TextColumn::make('show_in_table')
                    ->label('جدول')
                    ->badge()
                    ->state(fn (PriceItem $record): string => $record->show_in_table ? 'بله' : 'خیر')
                    ->color(fn (string $state): string => $state === 'بله' ? 'success' : 'gray'),
            ])
            ->recordActions([
                self::recordPriceAction(),
                self::chartAction(),
                self::moveAction('up', 'بالا', Heroicon::OutlinedArrowUp),
                self::moveAction('down', 'پایین', Heroicon::OutlinedArrowDown),
                EditAction::make()
                    ->modalHeading('ویرایش قلم بازار')
                    ->mutateRecordDataUsing(function (array $data, PriceItem $record): array {
                        // attributesToArray فقط ترجمه زبان فعلی را می‌دهد؛ فرم هر دو زبان را لازم دارد
                        $data['name'] = $record->getTranslations('name');

                        return $data;
                    }),
                DeleteAction::make()
                    ->modalDescription('قلمی که قیمت ثبت‌شده دارد حذف نمی‌شود (تاریخچه از بین می‌رود)؛ برای مخفی کردن آن، نمایش در نوار و جدول را خاموش کنید.')
                    ->using(function (Model $record, DeleteAction $action): bool {
                        abort_unless($record instanceof PriceItem, 404);

                        if ($record->history()->exists()) {
                            $action->failureNotificationTitle('این قلم قیمت ثبت‌شده دارد و حذف نمی‌شود؛ نمایش آن را خاموش کنید.');

                            return false;
                        }

                        return (bool) $record->delete();
                    }),
            ])
            ->toolbarActions([
                CreateAction::make()->label('قلم جدید')->modalHeading('قلم جدید بازار'),
            ])
            ->emptyStateHeading('هنوز قلمی تعریف نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePriceItems::route('/'),
        ];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof PriceItem ? $record->getTranslation('name', 'fa') : 'قلم بازار';
    }

    /**
     * قیمت نمایشی یک قلم؛ برای کل اقلام یک بار در هر درخواست حساب می‌شود (بدون N+1).
     *
     * @return array{history: PriceHistory, mode: 'auto'|'manual', fallback: bool}|null
     */
    private static function effective(PriceItem $record): ?array
    {
        return app(EffectivePrice::class)->forItem((int) $record->getKey());
    }

    /**
     * زیرکوئری یک ستون از آخرین ردیف تاریخچه‌ی هر قلم
     *
     * @return Builder<PriceHistory>
     */
    private static function latestHistory(string $column): Builder
    {
        return PriceHistory::query()
            ->select($column)
            ->whereColumn('price_history.price_item_id', 'price_items.id')
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->limit(1);
    }

    /** «+۱٫۲۳٪» یا «−۰٫۵۰٪»؛ جهت با علامت و متن مشخص است، نه فقط رنگ */
    private static function formatChange(float $percent): string
    {
        $sign = $percent > 0 ? '+' : ($percent < 0 ? '−' : '');

        return $sign.PersianFormat::number(abs($percent), 2).'٪';
    }

    /** ثبت دستی قیمت: قیمت فعلی را می‌گیرد؛ درصد تغییر سمت سرور حساب می‌شود */
    private static function recordPriceAction(): Action
    {
        return Action::make('recordPrice')
            ->label('ثبت قیمت')
            ->icon(Heroicon::OutlinedPlusCircle)
            ->color('primary')
            ->modalHeading(fn (PriceItem $record): string => 'ثبت قیمت: '.$record->getTranslation('name', 'fa'))
            ->modalDescription(function (PriceItem $record): string {
                $last = app(PriceService::class)->latestPrice($record);

                return $last === null
                    ? 'هنوز قیمتی ثبت نشده است.'
                    : 'آخرین قیمت: '.PersianFormat::number($last, 2).' '.$record->unit.'. درصد تغییر خودکار حساب می‌شود.';
            })
            ->modalSubmitActionLabel('ثبت')
            ->schema([
                TextInput::make('price')
                    ->label(fn (PriceItem $record): string => 'قیمت ('.$record->unit.')')
                    ->required()
                    ->inputMode('decimal')
                    ->extraInputAttributes(['dir' => 'ltr'])
                    ->rules([
                        fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            $normalized = is_string($value) ? strtr(trim($value), ['٬' => '', ',' => '', '٫' => '.']) : $value;
                            if (! is_numeric($normalized) || (float) $normalized <= 0) {
                                $fail('قیمت باید عددی بزرگ‌تر از صفر باشد.');
                            }
                        },
                    ]),
            ])
            ->visible(fn (PriceItem $record): bool => self::userCan('update', $record))
            ->action(function (PriceItem $record, array $data, Action $action): void {
                try {
                    $history = app(PriceService::class)->record($record, (string) ($data['price'] ?? ''), self::actor());

                    Notification::make()->success()->title('قیمت ثبت شد')
                        ->body($history->change_percent === null ? 'اولین قیمت این قلم است.' : 'تغییر نسبت به قبل: '.self::formatChange((float) $history->change_percent))
                        ->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('ثبت نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    /** نمودار ساده‌ی تاریخچه‌ی قیمت (SVG)، به‌همراه جدول چند ثبت آخر */
    private static function chartAction(): Action
    {
        return Action::make('chart')
            ->label('نمودار')
            ->icon(Heroicon::OutlinedChartBar)
            ->color('gray')
            ->modalHeading(fn (PriceItem $record): string => 'تاریخچه قیمت: '.$record->getTranslation('name', 'fa'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('بستن')
            ->modalContent(fn (PriceItem $record): View => view('filament.admin.price-history', [
                'item' => $record,
                'series' => app(PriceService::class)->series($record),
                'manual' => PriceRecordSource::Manual,
            ]));
    }

    /** @param  'up'|'down'  $direction */
    private static function moveAction(string $direction, string $label, Heroicon $icon): Action
    {
        return Action::make('move_'.$direction)
            ->label($label)
            ->iconButton()
            ->icon($icon)
            ->tooltip('انتقال '.$label)
            ->color('gray')
            ->visible(fn (PriceItem $record): bool => self::userCan('update', $record))
            ->action(function (PriceItem $record, Action $action) use ($direction): void {
                try {
                    app(PriceService::class)->move($record, $direction, self::actor());
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    private static function userCan(string $ability, ?PriceItem $record = null): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return $record === null ? $user->can($ability, PriceItem::class) : $user->can($ability, $record);
    }

    private static function actor(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
