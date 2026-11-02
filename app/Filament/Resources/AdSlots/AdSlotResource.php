<?php

namespace App\Filament\Resources\AdSlots;

use App\Enums\AdSlotType;
use App\Filament\Resources\AdSlots\Pages\EditAdSlot;
use App\Filament\Resources\AdSlots\Pages\ListAdSlots;
use App\Models\AdSlot;
use App\Models\Media;
use App\Models\User;
use App\Policies\AdSlotPolicy;
use App\Services\AdminActionException;
use App\Services\Ads\AdSlotService;
use App\Services\Media\ImageProcessor;
use App\Services\Media\InvalidImageException;
use App\Support\PersianFormat;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

/**
 * جایگاه‌های تبلیغاتی: فقط ویرایش پنج جایگاه ثابت (ساخت و حذف بسته است؛ کلید و اندازه قابل ویرایش نیستند).
 * تبلیغ تصویری: دبیر به بالا. تبلیغ کدی: فقط مدیر کل، هم در فرم (فیلد کد پنهان) و هم در policy و AdSlotService.
 */
class AdSlotResource extends Resource
{
    protected static ?string $model = AdSlot::class;

    protected static ?string $slug = 'ad-slots';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'جایگاه تبلیغ';

    protected static ?string $pluralModelLabel = 'تبلیغات';

    protected static ?string $navigationLabel = 'تبلیغات';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('جایگاه')
                ->columns(3)
                ->schema([
                    TextInput::make('title')->label('عنوان')->disabled()->dehydrated(false),
                    TextInput::make('key')->label('کلید')->disabled()->dehydrated(false)->extraInputAttributes(['dir' => 'ltr']),
                    TextInput::make('size')->label('اندازه (پیکسل)')->disabled()->dehydrated(false)->extraInputAttributes(['dir' => 'ltr']),
                ]),
            Section::make('تبلیغ')
                ->schema([
                    Select::make('type')
                        ->label('نوع تبلیغ')
                        // «کد» فقط برای مدیر کل در فهرست است؛ سمت سرور هم در AdSlotService اجبار می‌شود
                        ->options(fn (): array => self::typeOptions())
                        ->default(AdSlotType::Image->value)
                        ->required()
                        ->native(false)
                        ->live(),
                    FileUpload::make('image')
                        ->label('تصویر تبلیغ')
                        ->helperText(fn (?AdSlot $record): string => $record === null
                            ? 'JPG، PNG یا WebP تا ۵ مگابایت.'
                            : 'اندازه‌ی توصیه‌شده: '.PersianFormat::digits(AdSlotService::recommendedSize($record)).' پیکسل (یا دو برابر آن). نسبت ابعاد باید با جایگاه بخواند؛ تصویر به WebP تبدیل می‌شود.')
                        ->disk(ImageProcessor::DISK)
                        ->visibility('public')
                        ->image()
                        ->acceptedFileTypes(ImageProcessor::ALLOWED_MIMES)
                        ->maxSize((int) (ImageProcessor::MAX_BYTES / 1024))
                        // مسیر از مرورگر می‌آید؛ فقط مسیری که یک Media ساخته‌شده توسط خودمان باشد پذیرفته می‌شود
                        ->preventFilePathTampering(true, fn (string $file): bool => Media::query()
                            ->where('disk', ImageProcessor::DISK)->where('path', $file)->exists())
                        ->saveUploadedFileUsing(function (TemporaryUploadedFile $file, ?AdSlot $record): string {
                            return self::storeImage($file, $record);
                        })
                        // فایل‌های آپلودشده هرگز از storage پاک نمی‌شوند؛ حذف از فرم فقط اتصال را برمی‌دارد
                        ->deleteUploadedFileUsing(fn () => null)
                        ->visible(fn (Get $get): bool => $get('type') !== AdSlotType::Code->value),
                    TextInput::make('url')
                        ->label('لینک تبلیغ')
                        ->helperText('فقط آدرس کامل http یا https.')
                        ->maxLength(2048)
                        ->extraInputAttributes(['dir' => 'ltr'])
                        ->visible(fn (Get $get): bool => $get('type') !== AdSlotType::Code->value)
                        ->rules([
                            fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                $scheme = is_string($value) && $value !== '' ? strtolower((string) parse_url($value, PHP_URL_SCHEME)) : null;

                                if ($scheme !== null && ! in_array($scheme, ['http', 'https'], true)) {
                                    $fail('لینک تبلیغ باید با http یا https شروع شود.');
                                }
                            },
                        ]),
                    Textarea::make('code')
                        ->label('کد تبلیغ (فقط مدیر کل)')
                        ->helperText('این کد در سایت اجرا می‌شود؛ فقط کد شبکه‌ی تبلیغاتی معتبر را بگذارید. هر تغییر در لاگ فعالیت ثبت می‌شود.')
                        ->rows(8)
                        ->maxLength(AdSlotService::MAX_CODE_LENGTH)
                        ->extraInputAttributes(['dir' => 'ltr'])
                        ->visible(fn (Get $get): bool => self::canManageCode() && $get('type') === AdSlotType::Code->value),
                ]),
            Section::make('زمان‌بندی')
                ->columns(3)
                ->schema([
                    DateTimePicker::make('starts_at')->label('شروع')->jalali()->seconds(false),
                    DateTimePicker::make('ends_at')
                        ->label('پایان')
                        ->jalali()
                        ->seconds(false)
                        ->rules([
                            fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                $starts = $get('starts_at');

                                if (filled($value) && filled($starts) && Carbon::parse((string) $value)->lessThanOrEqualTo(Carbon::parse((string) $starts))) {
                                    $fail('تاریخ پایان باید بعد از تاریخ شروع باشد.');
                                }
                            },
                        ]),
                    Toggle::make('is_active')
                        ->label('فعال')
                        ->helperText('تبلیغ فقط وقتی نمایش داده می‌شود که فعال و در بازه‌ی تاریخ باشد.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->paginated(false)
            ->columns([
                ImageColumn::make('image_preview')
                    ->label('تصویر')
                    ->state(fn (AdSlot $record): ?string => $record->type === AdSlotType::Image ? $record->image : null)
                    ->disk(ImageProcessor::DISK)
                    ->imageHeight(40),
                TextColumn::make('title')->label('جایگاه')->description(fn (AdSlot $record): string => $record->key),
                TextColumn::make('size')->label('اندازه')->state(fn (AdSlot $record): string => PersianFormat::digits((string) $record->size)),
                TextColumn::make('type')
                    ->label('نوع')
                    ->badge()
                    ->state(fn (AdSlot $record): string => $record->type === AdSlotType::Code ? 'کد' : 'تصویر')
                    ->color(fn (string $state): string => $state === 'کد' ? 'warning' : 'gray'),
                TextColumn::make('state')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (AdSlot $record): string => self::stateLabel($record))
                    ->color(fn (string $state): string => match ($state) {
                        'در حال نمایش' => 'success',
                        'زمان‌بندی‌شده' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('starts_at')->label('شروع')->state(fn (AdSlot $record): string => PersianFormat::dateTime($record->starts_at)),
                TextColumn::make('ends_at')->label('پایان')->state(fn (AdSlot $record): string => PersianFormat::dateTime($record->ends_at)),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->recordUrl(fn (AdSlot $record): ?string => self::canEdit($record) ? static::getUrl('edit', ['record' => $record]) : null);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdSlots::route('/'),
            'edit' => EditAdSlot::route('/{record}/edit'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof AdSlot ? $record->title : 'جایگاه تبلیغ';
    }

    /** آیا کاربر فعلی پنل مدیر کل (مجاز به کار با کد تبلیغ) است؟ */
    public static function canManageCode(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && AdSlotPolicy::canManageCode($user);
    }

    /**
     * @return array<string, string>
     */
    private static function typeOptions(): array
    {
        $options = [AdSlotType::Image->value => 'تصویر'];

        if (self::canManageCode()) {
            $options[AdSlotType::Code->value] = 'کد (فقط مدیر کل)';
        }

        return $options;
    }

    /** در حال نمایش / غیرفعال / زمان‌بندی‌شده (هنوز شروع نشده) / منقضی */
    private static function stateLabel(AdSlot $slot): string
    {
        if (! $slot->is_active) {
            return 'غیرفعال';
        }
        if ($slot->starts_at !== null && $slot->starts_at->isFuture()) {
            return 'زمان‌بندی‌شده';
        }
        if ($slot->ends_at !== null && ! $slot->ends_at->isFuture()) {
            return 'منقضی';
        }

        return 'در حال نمایش';
    }

    /**
     * ذخیره‌ی تصویر تبلیغ از مسیر امن ImageProcessor (نوع واقعی، حجم، پیکسل، حذف EXIF، WebP).
     * نسبت ابعاد قبل از پردازش با جایگاه سنجیده می‌شود تا تصویر نامتناسب ذخیره نشود. مسیر نسخه‌ی بزرگ در ستون image می‌ماند.
     */
    private static function storeImage(TemporaryUploadedFile $file, ?AdSlot $slot): string
    {
        try {
            $path = (string) $file->getRealPath();

            if ($slot !== null) {
                $info = @getimagesize($path);
                if ($info !== false) {
                    app(AdSlotService::class)->assertRatioMatches($slot, (int) $info[0], (int) $info[1]);
                }
            }

            $userId = Filament::auth()->id();

            return app(ImageProcessor::class)->process($path, $userId === null ? null : (int) $userId)->path;
        } catch (InvalidImageException|AdminActionException $exception) {
            throw ValidationException::withMessages(['data.image' => $exception->getMessage()]);
        }
    }
}
