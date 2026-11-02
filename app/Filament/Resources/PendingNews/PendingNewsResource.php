<?php

namespace App\Filament\Resources\PendingNews;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Actions\NewsWorkflowActions;
use App\Filament\Resources\News\NewsResource;
use App\Filament\Resources\News\Tables\NewsTable;
use App\Filament\Resources\PendingNews\Pages\ListPendingNews;
use App\Models\News;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\News\PendingNewsCounter;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * صف تأیید: خبرهای منتظر تأیید برای دبیر به بالا.
 * چرا Resource دوم روی همان مدل: فهرست، فیلتر و دکمه‌های وضعیت همان NewsTable و NewsWorkflowActions است
 * و فقط کوئری به وضعیت pending محدود می‌شود. خبرنگار به این صفحه دسترسی ندارد.
 */
class PendingNewsResource extends Resource
{
    protected static ?string $model = News::class;

    protected static ?string $slug = 'pending-news';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'صف تأیید';

    protected static ?string $modelLabel = 'خبر منتظر تأیید';

    protected static ?string $pluralModelLabel = 'صف تأیید';

    /** فقط دبیر به بالا؛ بررسی روی کلاس Resource تا آدرس مستقیم هم ۴۰۳ بدهد */
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && NewsPolicy::managesAll($user) && $user->can('viewAny', News::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = PendingNewsCounter::count();

        return $count > 0 ? PersianFormat::number($count) : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('status', NewsStatus::Pending);
    }

    public static function table(Table $table): Table
    {
        return NewsTable::applyCommon($table)
            ->defaultSort('created_at', 'asc')
            ->columns([
                ...array_slice(NewsTable::columns(), 0, 2),
                // برچسب‌های هشدار صف: خبر بدون تصویر اصلی و خبر تولیدشده خودکار
                TextColumn::make('flags')
                    ->label('برچسب')
                    ->badge()
                    ->state(fn (News $record): array => array_values(array_filter([
                        $record->featured_media_id === null ? 'نیاز به آپلود' : null,
                        $record->is_auto_generated ? 'خودکار' : null,
                    ])))
                    ->color(fn (string $state): string => $state === 'نیاز به آپلود' ? 'danger' : 'info'),
                ...array_slice(NewsTable::columns(), 2),
            ])
            ->filters(array_values(array_filter(
                NewsTable::filters(),
                fn ($filter): bool => ! in_array($filter->getName(), ['status', 'trashed'], true),
            )))
            ->recordActions([
                NewsWorkflowActions::publish()->label('تأیید و انتشار')->modalHeading('تأیید و انتشار خبر؟'),
                Action::make('edit')
                    ->label('ویرایش')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->url(fn (News $record): string => NewsResource::getUrl('edit', ['record' => $record]))
                    ->visible(fn (News $record): bool => self::canEditRecord($record)),
                NewsWorkflowActions::reject(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    NewsWorkflowActions::bulkPublish(),
                    NewsWorkflowActions::bulkReject(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPendingNews::route('/'),
        ];
    }

    private static function canEditRecord(News $record): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('update', $record);
    }
}
