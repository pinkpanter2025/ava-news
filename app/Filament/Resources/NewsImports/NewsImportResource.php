<?php

namespace App\Filament\Resources\NewsImports;

use App\Enums\NewsImportStatus;
use App\Filament\Resources\NewsImports\Pages\ListNewsImports;
use App\Models\NewsImport;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * سابقه ایمپورت‌های اکسل اخبار و گزارش ردیف‌های خطادار (فقط دبیر به بالا).
 * آپلود و دانلود فایل نمونه در ListNewsImports است؛ این Resource فقط نمایش نتیجه است (ساخت و ویرایش و حذف دستی ندارد).
 */
class NewsImportResource extends Resource
{
    protected static ?string $model = NewsImport::class;

    protected static ?string $slug = 'news-imports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'ایمپورت اکسل اخبار';

    protected static ?string $modelLabel = 'ایمپورت';

    protected static ?string $pluralModelLabel = 'ایمپورت‌های اکسل اخبار';

    /** فقط دبیر به بالا؛ بررسی روی کلاس Resource تا آدرس مستقیم هم ۴۰۳ بدهد */
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && NewsPolicy::managesAll($user);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /** مسیر فایل (path) در فهرست خوانده نمی‌شود */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('user:id,name')->select([
            'id', 'user_id', 'original_name', 'status', 'total_rows', 'imported_rows', 'failed_rows', 'errors',
            'error_message', 'started_at', 'finished_at', 'created_at',
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('created_at')
                    ->label('زمان آپلود')
                    ->state(fn (NewsImport $record): string => PersianFormat::dateTime($record->created_at)),
                TextColumn::make('original_name')->label('فایل')->limit(40),
                TextColumn::make('user.name')->label('آپلودکننده')->placeholder('—'),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (NewsImportStatus $state): string => $state->label())
                    ->color(fn (NewsImportStatus $state): string => $state->color()),
                TextColumn::make('total_rows')->label('ردیف‌ها')->state(fn (NewsImport $record): string => PersianFormat::number($record->total_rows)),
                TextColumn::make('imported_rows')->label('واردشده')->state(fn (NewsImport $record): string => PersianFormat::number($record->imported_rows)),
                TextColumn::make('failed_rows')->label('خطادار')->state(fn (NewsImport $record): string => PersianFormat::number($record->failed_rows)),
            ])
            ->recordActions([
                Action::make('report')
                    ->label('گزارش')
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->color('gray')
                    ->modalHeading(fn (NewsImport $record): string => 'گزارش ایمپورت: '.$record->original_name)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('بستن')
                    ->modalContent(fn (NewsImport $record): View => view('filament.admin.news-import-report', ['import' => $record])),
            ])
            ->emptyStateHeading('هنوز فایلی ایمپورت نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListNewsImports::route('/'),
        ];
    }
}
