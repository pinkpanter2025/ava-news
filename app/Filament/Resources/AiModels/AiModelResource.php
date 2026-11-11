<?php

namespace App\Filament\Resources\AiModels;

use App\Filament\Pages\AiSettings;
use App\Filament\Resources\AiModels\Pages\ManageAiModels;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Services\Ai\AiCatalog;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\Ai\Service\AiServiceException;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * مدل‌های هر ارائه‌دهنده‌ی هوش مصنوعی (آماده یا سفارشی) برای مدیر کل: نام مدل، برچسب فارسی، قیمت هر یک میلیون توکن (سقف هزینه)،
 * thinking در صورت پشتیبانی و مدل پیش‌فرض. «تست اتصال» هر مدل با کلید ثبت‌شده چند توکن می‌فرستد.
 */
class AiModelResource extends Resource
{
    protected static ?string $model = AiModel::class;

    protected static ?string $slug = 'ai-models';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 8;

    protected static ?string $navigationLabel = 'مدل‌های هوش مصنوعی';

    protected static ?string $modelLabel = 'مدل';

    protected static ?string $pluralModelLabel = 'مدل‌های هوش مصنوعی';

    public static function canViewAny(): bool
    {
        return AiSettings::canAccess();
    }

    public static function canCreate(): bool
    {
        return AiSettings::canAccess();
    }

    public static function canEdit(Model $record): bool
    {
        return AiSettings::canAccess();
    }

    public static function canDelete(Model $record): bool
    {
        return AiSettings::canAccess();
    }

    /** @return array<string, string> همه‌ی ارائه‌دهنده‌ها (آماده + همه‌ی سفارشی‌ها، حتی غیرفعال) */
    private static function providerOptions(): array
    {
        $options = AiCatalog::builtinProviders();
        foreach (AiProvider::query()->orderBy('id')->get() as $provider) {
            $options[$provider->slug] = $provider->name;
        }

        return $options;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('provider')->label('ارائه‌دهنده')->options(fn (): array => self::providerOptions())->required()->native(false)->live(),
            TextInput::make('model')
                ->label('نام مدل')
                ->helperText('دقیقاً همان نامی که ارائه‌دهنده می‌خواهد؛ مثل deepseek-chat.')
                ->required()
                ->maxLength(80)
                ->regex('/^[A-Za-z0-9._:-]+$/')
                ->extraInputAttributes(['dir' => 'ltr'])
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('provider', $get('provider'))),
            TextInput::make('label')->label('برچسب فارسی')->maxLength(120),
            TextInput::make('price_in')->label('قیمت ورودی (دلار به ازای یک میلیون توکن)')->numeric()->required()->default(0)->minValue(0)->maxValue(100000),
            TextInput::make('price_out')->label('قیمت خروجی (دلار به ازای یک میلیون توکن)')->numeric()->required()->default(0)->minValue(0)->maxValue(100000),
            Toggle::make('supports_thinking')->label('این مدل thinking دارد')->live(),
            Toggle::make('thinking_enabled')->label('thinking روشن باشد')->visible(fn (Get $get): bool => (bool) $get('supports_thinking')),
            Toggle::make('is_default')->label('مدل پیش‌فرض این ارائه‌دهنده')->helperText('هر ارائه‌دهنده یک مدل پیش‌فرض دارد؛ با روشن کردن این، پیش‌فرض قبلی برداشته می‌شود.'),
            Toggle::make('is_active')->label('فعال')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('provider')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('provider')->label('ارائه‌دهنده')->state(fn (AiModel $record): string => self::providerOptions()[$record->provider] ?? $record->provider)->searchable(),
                TextColumn::make('model')->label('مدل')->searchable()->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('label')->label('برچسب')->placeholder('—'),
                TextColumn::make('price_in')->label('قیمت ورودی')->state(fn (AiModel $record): string => rtrim(rtrim((string) $record->price_in, '0'), '.')),
                TextColumn::make('price_out')->label('قیمت خروجی')->state(fn (AiModel $record): string => rtrim(rtrim((string) $record->price_out, '0'), '.')),
                TextColumn::make('thinking')->label('thinking')->state(fn (AiModel $record): string => ! $record->supports_thinking ? '—' : ($record->thinking_enabled ? 'روشن' : 'خاموش')),
                TextColumn::make('is_default')->label('پیش‌فرض')->badge()->state(fn (AiModel $record): ?string => $record->is_default ? 'پیش‌فرض' : null)->color('success')->placeholder('—'),
                TextColumn::make('is_active')->label('وضعیت')->badge()
                    ->state(fn (AiModel $record): string => $record->is_active ? 'فعال' : 'غیرفعال')
                    ->color(fn (string $state): string => $state === 'فعال' ? 'success' : 'gray'),
            ])
            ->filters([SelectFilter::make('provider')->label('ارائه‌دهنده')->options(fn (): array => self::providerOptions())])
            ->recordActions([
                Action::make('testConnection')
                    ->label('تست اتصال')
                    ->icon(Heroicon::OutlinedBeaker)
                    ->action(fn (AiModel $record) => self::test($record)),
                EditAction::make()->modalHeading('ویرایش مدل'),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                CreateAction::make()->label('مدل جدید')->modalHeading('مدل جدید')
                    ->mutateDataUsing(function (array $data): array {
                        abort_unless(AiSettings::canAccess(), 403);

                        return $data;
                    }),
            ])
            ->emptyStateHeading('هنوز مدلی ثبت نشده');
    }

    public static function getPages(): array
    {
        return ['index' => ManageAiModels::route('/')];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof AiModel ? $record->model : 'مدل';
    }

    /** چند توکن با کلید ثبت‌شده؛ نتیجه (و خطای فارسی سرویس) نمایش داده می‌شود، کلید هرگز */
    private static function test(AiModel $model): void
    {
        abort_unless(AiSettings::canAccess(), 403);

        if ($model->provider === 'fake') {
            Notification::make()->success()->title('ارائه‌دهنده‌ی آزمایشی همیشه آماده است')->send();

            return;
        }

        try {
            $result = app(AiServiceClient::class)->testKey($model->provider, $model->model);
        } catch (AiServiceException $exception) {
            Notification::make()->danger()->title('تست ناموفق بود')->body($exception->getMessage())->send();

            return;
        }

        $result['ok']
            ? Notification::make()->success()->title('اتصال به «'.$model->model.'» برقرار است')->send()
            : Notification::make()->danger()->title('اتصال برقرار نشد')->body((string) $result['error'])->send();
    }
}
