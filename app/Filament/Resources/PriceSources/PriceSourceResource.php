<?php

namespace App\Filament\Resources\PriceSources;

use App\Filament\Resources\PriceSources\Pages\ManagePriceSources;
use App\Models\PriceItem;
use App\Models\PriceSource;
use App\Services\Prices\PriceSourceUpdater;
use App\Support\Net\UnsafeUrlException;
use App\Support\Net\UrlGuard;
use App\Support\PersianFormat;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use UnitEnum;

/**
 * منابع قیمت (مدیریت). دریافت خودکار با ava:fetch-prices و صف انجام می‌شود (PriceSourceUpdater)؛ اینجا تعریف و تست منبع است.
 * آدرس همین‌جا با محافظ SSRF (UrlGuard) سنجیده می‌شود تا آدرس داخلی هرگز ذخیره نشود؛ در زمان خواندن هم دوباره سنجیده می‌شود.
 */
class PriceSourceResource extends Resource
{
    protected static ?string $model = PriceSource::class;

    protected static ?string $slug = 'price-sources';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'منابع قیمت';

    protected static ?string $modelLabel = 'منبع قیمت';

    protected static ?string $pluralModelLabel = 'منابع قیمت';

    /** کمترین فاصله‌ی خواندن (دقیقه)؛ جلوگیری از فشار روی منبع بیرونی */
    public const MIN_INTERVAL = 5;

    public const MAX_INTERVAL = 1440;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('نام')->required()->maxLength(150),
            TextInput::make('url')
                ->label('آدرس')
                ->helperText('فقط http یا https عمومی؛ آدرس داخل شبکه پذیرفته نمی‌شود.')
                ->required()
                ->maxLength(1000)
                ->extraInputAttributes(['dir' => 'ltr'])
                // Filament بسته‌ی rules را با تزریق وابستگی اجرا می‌کند؛ قاعده‌ی اصلی باید از یک closure بیرونی برگردد
                ->rules([fn (): Closure => self::safeUrlRule()]),
            Select::make('price_item_id')
                ->label('قلم قیمت')
                ->helperText('این منبع قیمت کدام قلم را می‌دهد. بدون قلم، دریافت خودکار انجام نمی‌شود.')
                ->options(fn (): array => PriceItem::query()->orderBy('sort_order')->get()->mapWithKeys(fn (PriceItem $item): array => [$item->id => $item->getTranslation('name', 'fa')])->all())
                ->searchable()
                ->native(false),
            Select::make('method')->label('روش درخواست')->options(['GET' => 'GET', 'POST' => 'POST'])->default('GET')->required()->native(false),
            Select::make('format')->label('نوع پاسخ')->options(['json' => 'JSON', 'html' => 'HTML'])->default('json')->required()->native(false),
            TextInput::make('data_path')
                ->label('مسیر داده (JSON) یا انتخابگر CSS (HTML)')
                ->helperText('مثال JSON: data.usd.price — مثال HTML: #price .value')
                ->maxLength(500)
                ->extraInputAttributes(['dir' => 'ltr']),
            TextInput::make('multiplier')
                ->label('ضریب تبدیل به تومان')
                ->helperText('عدد دریافتی در این ضریب ضرب می‌شود (مثلاً ۰٫۱ برای تبدیل ریال به تومان).')
                ->numeric()
                ->required()
                ->default(1)
                ->minValue(0.000001)
                ->maxValue(1000000),
            TextInput::make('max_change_percent')
                ->label('سقف تغییر مجاز (درصد)')
                ->helperText('تغییر بیشتر از این نسبت به قیمت قبلی ذخیره نمی‌شود و هشدار می‌دهد.')
                ->numeric()
                ->required()
                ->default(fn (): float => (float) config('automation.prices.max_change_percent', 15))
                ->minValue(1)
                ->maxValue(100),
            TextInput::make('fetch_interval_minutes')
                ->label('فاصله خواندن (دقیقه)')
                ->numeric()
                ->integer()
                ->required()
                ->default(fn (): int => (int) config('automation.prices.default_interval_minutes', 10))
                ->minValue(self::MIN_INTERVAL)
                ->maxValue(self::MAX_INTERVAL),
            Toggle::make('is_active')->label('فعال')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginated([25, 50])
            ->columns([
                TextColumn::make('name')->label('نام')->searchable(),
                TextColumn::make('url')->label('آدرس')->limit(50)->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('method')->label('روش'),
                TextColumn::make('fetch_interval_minutes')
                    ->label('فاصله')
                    ->state(fn (PriceSource $record): string => PersianFormat::number((int) $record->fetch_interval_minutes).' دقیقه'),
                TextColumn::make('is_active')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (PriceSource $record): string => $record->is_active ? 'فعال' : 'غیرفعال')
                    ->color(fn (string $state): string => $state === 'فعال' ? 'success' : 'gray'),
                TextColumn::make('last_fetched_at')
                    ->label('آخرین خواندن')
                    ->state(fn (PriceSource $record): string => $record->last_fetched_at === null ? 'هنوز خوانده نشده' : PersianFormat::ago($record->last_fetched_at)),
                // متن خطا از منبع بیرونی است؛ TextColumn آن را escape می‌کند
                TextColumn::make('last_error')->label('آخرین خطا')->limit(60)->placeholder('—')->color('danger'),
            ])
            ->recordActions([
                // خواندن آزمایشی؛ چیزی ذخیره نمی‌شود و فقط عدد استخراج‌شده را نشان می‌دهد
                Action::make('testFetch')
                    ->label('تست منبع')
                    ->icon(Heroicon::OutlinedBeaker)
                    ->action(function (PriceSource $record): void {
                        try {
                            $value = app(PriceSourceUpdater::class)->preview($record);
                            Notification::make()->success()->title('عدد دریافت‌شده: '.PersianFormat::number($value, 2))->send();
                        } catch (UnsafeUrlException|RuntimeException $exception) {
                            Notification::make()->danger()->title('تست ناموفق بود')->body($exception->getMessage())->send();
                        }
                    }),
                EditAction::make()->modalHeading('ویرایش منبع قیمت'),
                DeleteAction::make()->modalDescription('فقط تعریف منبع حذف می‌شود؛ قیمت‌های ثبت‌شده‌ی قبلی در تاریخچه می‌مانند.'),
            ])
            ->toolbarActions([
                CreateAction::make()->label('منبع جدید')->modalHeading('منبع جدید قیمت'),
            ])
            ->emptyStateHeading('هنوز منبعی تعریف نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePriceSources::route('/'),
        ];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof PriceSource ? $record->name : 'منبع قیمت';
    }

    /** قاعده‌ی اعتبارسنجی آدرس امن (SSRF) برای فرم */
    public static function safeUrlRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                UrlGuard::assertPublicHttpUrl((string) $value);
            } catch (UnsafeUrlException $exception) {
                $fail($exception->getMessage());
            }
        };
    }
}
