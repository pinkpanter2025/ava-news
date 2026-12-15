<?php

namespace App\Filament\Resources\Menus;

use App\Filament\Resources\Menus\Pages\EditMenu;
use App\Filament\Resources\Menus\Pages\ListMenus;
use App\Filament\Resources\Menus\RelationManagers\ItemsRelationManager;
use App\Models\Menu;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * سازنده‌ی منو: فقط ویرایش دو منوی ثابت سایت (هدر و فوتر) و آیتم‌های آن‌ها (دبیر به بالا، با MenuPolicy).
 * ساخت و حذف منو برای همه بسته است؛ جایگاه‌های منو در قالب سایت ثابت‌اند.
 */
class MenuResource extends Resource
{
    protected static ?string $model = Menu::class;

    protected static ?string $slug = 'menus';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBars3;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 12;

    protected static ?string $modelLabel = 'منو';

    protected static ?string $pluralModelLabel = 'منوها';

    protected static ?string $navigationLabel = 'منوها';

    /** برچسب فارسی جایگاه منو */
    private const LOCATION_LABELS = ['header' => 'منوی سربرگ (بالای سایت)', 'footer' => 'منوی پاورقی: ستون «لینک‌های سریع»', 'footer_categories' => 'منوی پاورقی: ستون «دسته‌بندی‌ها»'];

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

    /** فقط جایگاه‌های ثابت (اگر ردیف اضافه‌ای در دیتابیس باشد در پنل نمی‌آید) */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('location', Menu::LOCATIONS);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title.fa')
                ->label('عنوان (فارسی)')
                ->required()
                ->maxLength(100),
            TextInput::make('title.en')
                ->label('عنوان (انگلیسی)')
                ->maxLength(100)
                ->extraInputAttributes(['dir' => 'ltr']),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('items'))
            ->defaultSort('id')
            ->paginated(false)
            ->columns([
                TextColumn::make('title')
                    ->label('عنوان')
                    ->state(fn (Menu $record): string => $record->getTranslation('title', 'fa')),
                TextColumn::make('location')
                    ->label('جایگاه')
                    ->state(fn (Menu $record): string => self::LOCATION_LABELS[$record->location] ?? $record->location),
                TextColumn::make('items_count')
                    ->label('تعداد آیتم')
                    ->state(fn (Menu $record): string => PersianFormat::number((int) $record->getAttribute('items_count'))),
            ])
            ->recordActions([
                EditAction::make()->label('ویرایش آیتم‌ها')
                    ->mutateRecordDataUsing(fn (array $data, Menu $record): array => ['title' => $record->getTranslations('title')] + $data),
            ])
            ->recordUrl(fn (Menu $record): string => static::getUrl('edit', ['record' => $record]));
    }

    public static function getRelations(): array
    {
        return [
            ItemsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMenus::route('/'),
            'edit' => EditMenu::route('/{record}/edit'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof Menu ? $record->getTranslation('title', 'fa') : 'منو';
    }
}
