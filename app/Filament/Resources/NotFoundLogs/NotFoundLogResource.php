<?php

namespace App\Filament\Resources\NotFoundLogs;

use App\Filament\Resources\NotFoundLogs\Pages\ListNotFoundLogs;
use App\Filament\Resources\Redirects\RedirectResource;
use App\Models\NotFoundLog;
use App\Models\Redirect;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Redirects\RedirectService;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * آدرس‌هایی که ۴۰۴ داده‌اند، با تعداد؛ فقط مشاهده + دکمه‌ی «ساخت ریدایرکت».
 * آدرس از بیرون می‌آید (هر کسی می‌تواند هر آدرسی را باز کند)، پس همه‌جا escape می‌شود.
 */
class NotFoundLogResource extends Resource
{
    protected static ?string $model = NotFoundLog::class;

    protected static ?string $slug = 'not-found-logs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'خطاهای ۴۰۴';

    protected static ?string $modelLabel = 'آدرس ۴۰۴';

    protected static ?string $pluralModelLabel = 'خطاهای ۴۰۴';

    public static function canCreate(): bool
    {
        return false;
    }

    // فقط مشاهده. چرا صریح در Resource: Gate::before مدیر کل را برای هر ability مجاز می‌کند و policy آن را نمی‌بندد
    public static function canEdit(Model $record): bool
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

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->addSelect([
                // یک زیرکوئری برای کل فهرست، نه exists جداگانه برای هر ردیف ۴۰۴.
                'redirect_exists' => Redirect::query()->selectRaw('count(*)')->whereColumn('from_path', 'not_found_logs.path'),
            ]))
            ->defaultSort('hits', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('path')->label('آدرس')->searchable()->limit(80)->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('hits')->label('تعداد')->sortable()->state(fn (NotFoundLog $record): string => PersianFormat::number((int) $record->hits)),
                TextColumn::make('last_seen_at')
                    ->label('آخرین بازدید')
                    ->sortable()
                    ->state(fn (NotFoundLog $record): string => PersianFormat::ago($record->last_seen_at)),
                TextColumn::make('has_redirect')
                    ->label('ریدایرکت')
                    ->badge()
                    ->state(fn (NotFoundLog $record): string => (int) $record->getAttribute('redirect_exists') > 0 ? 'دارد' : 'ندارد')
                    ->color(fn (string $state): string => $state === 'دارد' ? 'success' : 'gray'),
            ])
            ->filters([
                // پیش‌فرض فقط آدرس‌های بدون ریدایرکت: همان کاری که دبیر باید انجام دهد
                Filter::make('without_redirect')
                    ->label('فقط بدون ریدایرکت')
                    ->default()
                    ->query(fn (Builder $query): Builder => $query->whereNotIn('path', Redirect::query()->select('from_path'))),
            ])
            ->recordActions([
                self::createRedirectAction(),
            ])
            ->emptyStateHeading('هیچ آدرس ۴۰۴ ثبت نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListNotFoundLogs::route('/'),
        ];
    }

    /** ساخت ریدایرکت از همین آدرس ۴۰۴؛ مبدأ از لاگ می‌آید و قابل دستکاری نیست */
    private static function createRedirectAction(): Action
    {
        return Action::make('createRedirect')
            ->label('ساخت ریدایرکت')
            ->icon(Heroicon::OutlinedArrowUturnRight)
            ->color('primary')
            ->modalHeading(fn (NotFoundLog $record): string => 'ریدایرکت برای '.$record->path)
            ->modalSubmitActionLabel('ساخت')
            ->schema(array_values(array_filter(
                RedirectResource::formFields(),
                fn ($field): bool => $field->getName() !== 'from_path',
            )))
            ->visible(function (NotFoundLog $record): bool {
                $user = Filament::auth()->user();

                return $user instanceof User && $user->can('create', Redirect::class)
                    && (int) $record->getAttribute('redirect_exists') === 0;
            })
            ->action(function (NotFoundLog $record, array $data, Action $action): void {
                try {
                    app(RedirectService::class)->create($record->path, (string) $data['to_path'], (int) $data['status_code'], RedirectResource::actor());

                    Notification::make()->success()->title('ریدایرکت ساخته شد')->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('ساخته نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }
}
