<?php

namespace App\Filament\Resources\AiProviders;

use App\Filament\Resources\AiProviders\Pages\ManageAiProviders;
use App\Models\AiProvider;
use App\Models\User;
use App\Services\Ai\AiConnectionTester;
use App\Services\Ai\AiDriverRegistry;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * ارائه‌دهنده‌های هوش مصنوعی (فقط مدیر کل؛ AiProviderPolicy).
 *
 * امنیت کلید API: در دیتابیس رمزنگاری‌شده (cast encrypted)، در JSON پنهان (Hidden)، در لاگ نیست و در فرم هیچ‌وقت کامل
 * نشان داده نمی‌شود (فقط ۴ کاراکتر آخر). فیلد کلید در ویرایش خالی است؛ خالی ماندن یعنی «بدون تغییر».
 */
class AiProviderResource extends Resource
{
    protected static ?string $model = AiProvider::class;

    protected static ?string $slug = 'ai-providers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'ارائه‌دهنده‌های هوش مصنوعی';

    protected static ?string $modelLabel = 'ارائه‌دهنده';

    protected static ?string $pluralModelLabel = 'ارائه‌دهنده‌های هوش مصنوعی';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('نام')->required()->maxLength(100),
            Select::make('driver')
                ->label('درایور')
                ->options(fn (): array => app(AiDriverRegistry::class)->options())
                ->required()
                ->native(false)
                ->live()
                // مدل پیشنهادی درایور فقط وقتی پر می‌شود که فیلد مدل هنوز خالی باشد
                ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                    $driver = $state === null ? null : app(AiDriverRegistry::class)->find($state);
                    if ($driver !== null && blank($get('model'))) {
                        $set('model', $driver->defaultModel());
                    }
                }),
            TextInput::make('model')
                ->label('مدل')
                ->required()
                ->maxLength(100)
                ->extraInputAttributes(['dir' => 'ltr']),
            TextInput::make('api_key')
                ->label('کلید API')
                ->password()
                ->autocomplete('new-password')
                ->maxLength(500)
                ->helperText(fn (?AiProvider $record): string => $record?->exists
                    ? 'کلید فعلی: '.$record->maskedKey().' — برای تغییر، کلید تازه را وارد کنید؛ خالی یعنی بدون تغییر.'
                    : 'کلید پس از ذخیره رمزنگاری می‌شود و دیگر کامل نمایش داده نمی‌شود.')
                // کلید خالی نباید کلید ذخیره‌شده را پاک کند
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->extraInputAttributes(['dir' => 'ltr']),
            Toggle::make('is_active')->label('فعال')->default(false),
            Toggle::make('is_default')
                ->label('پیش‌فرض')
                ->helperText('فقط یک ارائه‌دهنده پیش‌فرض است؛ با روشن کردن این گزینه، پیش‌فرض قبلی خاموش می‌شود.')
                ->default(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label('نام'),
                TextColumn::make('driver')
                    ->label('درایور')
                    ->state(fn (AiProvider $record): string => app(AiDriverRegistry::class)->find($record->driver)?->label() ?? $record->driver),
                TextColumn::make('model')->label('مدل')->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('api_key')
                    ->label('کلید API')
                    ->state(fn (AiProvider $record): string => $record->maskedKey())
                    ->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('is_active')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (AiProvider $record): string => $record->is_active ? 'فعال' : 'غیرفعال')
                    ->color(fn (string $state): string => $state === 'فعال' ? 'success' : 'gray'),
                TextColumn::make('is_default')
                    ->label('پیش‌فرض')
                    ->badge()
                    ->state(fn (AiProvider $record): string => $record->is_default ? 'پیش‌فرض' : '—')
                    ->color(fn (string $state): string => $state === 'پیش‌فرض' ? 'primary' : 'gray'),
            ])
            ->recordActions([
                self::testAction(),
                EditAction::make()->modalHeading('ویرایش ارائه‌دهنده'),
                DeleteAction::make()->modalDescription('فقط تعریف ارائه‌دهنده و کلید آن حذف می‌شود؛ کارهای انجام‌شده‌ی قبلی در فهرست کارها می‌مانند.'),
            ])
            ->toolbarActions([
                CreateAction::make()->label('ارائه‌دهنده جدید')->modalHeading('ارائه‌دهنده جدید هوش مصنوعی'),
            ])
            ->emptyStateHeading('هنوز ارائه‌دهنده‌ای تعریف نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageAiProviders::route('/'),
        ];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof AiProvider ? $record->name : 'ارائه‌دهنده';
    }

    /** تست اتصال: یک درخواست خیلی کوتاه؛ پیام نتیجه یا خطای فارسی بدون کلید */
    private static function testAction(): Action
    {
        return Action::make('testConnection')
            ->label('تست اتصال')
            ->icon(Heroicon::OutlinedBolt)
            ->color('gray')
            ->action(function (AiProvider $record): void {
                $user = Filament::auth()->user();
                abort_unless($user instanceof User, 403);

                $result = app(AiConnectionTester::class)->test($record, $user);

                Notification::make()
                    ->title($result['ok'] ? 'اتصال موفق بود' : 'اتصال ناموفق بود')
                    ->body($result['message'])
                    ->color($result['ok'] ? 'success' : 'danger')
                    ->send();
            });
    }
}
