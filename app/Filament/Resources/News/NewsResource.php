<?php

namespace App\Filament\Resources\News;

use App\Filament\Resources\News\Pages\CreateNews;
use App\Filament\Resources\News\Pages\EditNews;
use App\Filament\Resources\News\Pages\ListNews;
use App\Filament\Resources\News\RelationManagers\RevisionsRelationManager;
use App\Filament\Resources\News\Schemas\NewsForm;
use App\Filament\Resources\News\Tables\NewsTable;
use App\Models\News;
use App\Models\User;
use App\Policies\NewsPolicy;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

class NewsResource extends Resource
{
    protected static ?string $model = News::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'خبر';

    protected static ?string $pluralModelLabel = 'اخبار';

    protected static ?string $navigationLabel = 'اخبار';

    public static function form(Schema $schema): Schema
    {
        return NewsForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return NewsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            RevisionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListNews::route('/'),
            'create' => CreateNews::route('/create'),
            'edit' => EditNews::route('/{record}/edit'),
        ];
    }

    /** عنوان فارسی خبر برای عنوان صفحه و مسیر (title ستون JSON است و مستقیم قابل نمایش نیست) */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof News ? $record->getTranslation('title', 'fa') : 'خبر';
    }

    /**
     * خبرنگار فقط خبرهای خودش را می‌بیند (لایه اول، در خود کوئری)؛ policy لایه دوم است.
     * چرا در کوئری: هم فهرست، هم عملیات گروهی و هم باز کردن مستقیم آدرس خبر دیگران از همین کوئری می‌گذرند،
     * پس خبر دیگران اصلاً پیدا نمی‌شود (۴۰۴).
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        return NewsPolicy::managesAll($user) ? $query : $query->where('author_id', $user->getKey());
    }

    /** خبر حذف‌شده هم باید برای بازگردانی و حذف دائمی قابل باز شدن باشد (policy دسترسی را کنترل می‌کند) */
    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
