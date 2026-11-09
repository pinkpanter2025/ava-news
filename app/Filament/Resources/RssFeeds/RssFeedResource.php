<?php

namespace App\Filament\Resources\RssFeeds;

use App\Filament\Resources\PriceSources\PriceSourceResource;
use App\Filament\Resources\RssFeeds\Pages\ManageRssFeeds;
use App\Models\RssFeed;
use App\Models\User;
use App\Services\News\CategoryOptions;
use App\Services\Rss\RssFeedTester;
use App\Support\PersianFormat;
use BackedEnum;
use Closure;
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
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * مدیریت فیدهای RSS (سردبیر و مدیر کل؛ RssFeedPolicy).
 * خواندن خودکار فیدها در فاز ۵ است؛ اینجا تعریف فید و دکمه «تست فید» (دریافت امن، بدون ذخیره‌ی چیزی) است.
 * آدرس با محافظ SSRF (UrlGuard) هم هنگام ذخیره و هم هنگام تست سنجیده می‌شود.
 */
class RssFeedResource extends Resource
{
    protected static ?string $model = RssFeed::class;

    protected static ?string $slug = 'rss-feeds';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRss;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'فیدهای RSS';

    protected static ?string $modelLabel = 'فید RSS';

    protected static ?string $pluralModelLabel = 'فیدهای RSS';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('عنوان')->required()->maxLength(150),
            TextInput::make('url')
                ->label('آدرس فید')
                ->helperText('فقط http یا https عمومی؛ آدرس داخل شبکه پذیرفته نمی‌شود.')
                ->required()
                ->maxLength(1000)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->rules([fn (): Closure => PriceSourceResource::safeUrlRule()]),
            Select::make('default_category_id')
                ->label('دسته پیش‌فرض')
                ->helperText('خبرهای این فید، اگر دسته‌ی دیگری مشخص نشود، در این دسته قرار می‌گیرند.')
                ->required()
                ->searchable()
                ->options(fn (?RssFeed $record): array => app(CategoryOptions::class)->forSelect($record?->default_category_id)),
            TextInput::make('fetch_interval_minutes')
                ->label('فاصله خواندن (دقیقه)')
                ->numeric()
                ->integer()
                ->required()
                ->default(30)
                ->minValue(PriceSourceResource::MIN_INTERVAL)
                ->maxValue(PriceSourceResource::MAX_INTERVAL),
            Toggle::make('is_active')->label('فعال')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('defaultCategory:id,name'))
            ->defaultSort('id', 'desc')
            ->paginated([25, 50])
            ->columns([
                TextColumn::make('title')->label('عنوان')->searchable(),
                TextColumn::make('url')->label('آدرس')->limit(45)->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('category')
                    ->label('دسته پیش‌فرض')
                    ->state(fn (RssFeed $record): string => $record->defaultCategory?->getTranslation('name', 'fa') ?? '—'),
                TextColumn::make('fetch_interval_minutes')
                    ->label('فاصله')
                    ->state(fn (RssFeed $record): string => PersianFormat::number((int) $record->fetch_interval_minutes).' دقیقه'),
                TextColumn::make('is_active')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (RssFeed $record): string => $record->is_active ? 'فعال' : 'غیرفعال')
                    ->color(fn (string $state): string => $state === 'فعال' ? 'success' : 'gray'),
                TextColumn::make('last_success_at')
                    ->label('آخرین دریافت موفق')
                    ->state(fn (RssFeed $record): string => $record->last_success_at === null ? 'هنوز موفق نبوده' : PersianFormat::ago($record->last_success_at))
                    ->description(fn (RssFeed $record): ?string => $record->last_success_at === null ? null : PersianFormat::dateTime($record->last_success_at)),
                // متن خطا از سرور بیرونی است؛ TextColumn آن را escape می‌کند
                TextColumn::make('last_error')
                    ->label('آخرین خطا')
                    ->limit(60)
                    ->placeholder('—')
                    ->color('danger')
                    ->description(fn (RssFeed $record): ?string => $record->last_error_at === null ? null : PersianFormat::dateTime($record->last_error_at).' ('.PersianFormat::number((int) $record->consecutive_failures).' بار پشت‌سرهم)'),
            ])
            ->recordActions([
                self::testAction(),
                EditAction::make()->modalHeading('ویرایش فید')->visible(fn (RssFeed $record): bool => self::userCan('update', $record)),
                DeleteAction::make()->modalDescription('فقط تعریف فید حذف می‌شود؛ آیتم‌های خام و خبرهای ساخته‌شده‌ی قبلی می‌مانند.'),
            ])
            ->toolbarActions([
                CreateAction::make()->label('فید جدید')->modalHeading('فید جدید RSS'),
            ])
            ->emptyStateHeading('هنوز فیدی تعریف نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageRssFeeds::route('/'),
        ];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof RssFeed ? $record->title : 'فید RSS';
    }

    /** تست فید: فقط نتیجه را نشان می‌دهد (تعداد آیتم یا خطا)؛ چیزی ذخیره نمی‌شود */
    private static function testAction(): Action
    {
        return Action::make('testFeed')
            ->label('تست فید')
            ->icon(Heroicon::OutlinedBolt)
            ->color('gray')
            ->visible(fn (RssFeed $record): bool => self::userCan('view', $record))
            ->action(function (RssFeed $record): void {
                $result = app(RssFeedTester::class)->test($record->url);

                Notification::make()
                    ->title($result['ok'] ? 'تست فید موفق بود' : 'تست فید ناموفق بود')
                    ->body($result['message'])
                    ->color($result['ok'] ? 'success' : 'danger')
                    ->send();
            });
    }

    private static function userCan(string $ability, RssFeed $record): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability, $record);
    }
}
