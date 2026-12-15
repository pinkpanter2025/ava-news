<?php

namespace App\Filament\Resources\ActivityLogs;

use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Models\TextReplacementRun;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\TextReplace\TextReplaceService;
use App\Support\ActivityLabels;
use App\Support\PersianFormat;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;
use UnitEnum;

/**
 * لاگ فعالیت‌های پنل (سردبیر و مدیر کل): فقط مشاهده، با فیلتر کاربر، نوع و بازه‌ی تاریخ.
 * هیچ ایجاد، ویرایش یا حذفی وجود ندارد. متن‌های لاگ از ورودی کاربران می‌آیند و همه escape می‌شوند.
 * تنها اقدام: «برگرداندن این جایگزینی» روی ردیف اجرای ابزار جایگزینی متن (فقط مدیر کل).
 */
class ActivityLogResource extends Resource
{
    protected static ?string $model = Activity::class;

    protected static ?string $slug = 'activity-log';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'سیستم';

    protected static ?int $navigationSort = 8;

    protected static ?string $navigationLabel = 'لاگ فعالیت‌ها';

    protected static ?string $modelLabel = 'فعالیت';

    protected static ?string $pluralModelLabel = 'لاگ فعالیت‌ها';

    public static function canCreate(): bool
    {
        return false;
    }

    // چرا صریح در Resource: Gate::before مدیر کل را برای هر ability مجاز می‌کند و policy آن را نمی‌بندد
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

    /** عامل رویداد یک‌جا با کوئری اصلی خوانده می‌شود (بدون N+1) */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('causer');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('created_at')
                    ->label('زمان')
                    ->sortable()
                    ->state(fn (Activity $record): string => PersianFormat::dateTime($record->created_at)),
                TextColumn::make('causer')
                    ->label('کاربر')
                    ->state(fn (Activity $record): string => $record->causer instanceof User ? $record->causer->name : '—'),
                TextColumn::make('log_name')
                    ->label('نوع')
                    ->badge()
                    ->state(fn (Activity $record): string => ActivityLabels::type($record->log_name)),
                TextColumn::make('description')->label('عمل')->searchable()->wrap()->limit(120),
                TextColumn::make('subject')
                    ->label('موضوع')
                    ->state(fn (Activity $record): string => ActivityLabels::subject($record->subject_type, $record->subject_id)),
                TextColumn::make('ip')
                    ->label('IP')
                    ->extraAttributes(['dir' => 'ltr'])
                    // ردیف‌های ورود/خروج، آی‌پی را داخل properties دارند؛ بقیه در ستون ip_address
                    ->state(fn (Activity $record): string => (string) ($record->getAttribute('ip_address') ?: $record->properties->get('ip', '—'))),
            ])
            ->filters([
                Filter::make('causer')
                    ->label('کاربر')
                    ->schema([
                        Select::make('causer_id')
                            ->label('کاربر')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => User::query()
                                ->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')
                                ->orderBy('name')->limit(20)->pluck('name', 'id')->all())
                            ->getOptionLabelUsing(fn ($value): ?string => User::query()->whereKey($value)->value('name')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['causer_id'] ?? null),
                        fn (Builder $q) => $q->where('causer_type', (new User)->getMorphClass())->where('causer_id', (int) $data['causer_id']),
                    ))
                    ->indicateUsing(fn (array $data): array => filled($data['causer_id'] ?? null)
                        ? ['کاربر: '.(string) User::query()->whereKey($data['causer_id'])->value('name')]
                        : []),
                SelectFilter::make('log_name')
                    ->label('نوع')
                    ->options(ActivityLabels::TYPES),
                Filter::make('date_range')
                    ->label('بازه تاریخ')
                    ->schema([
                        DatePicker::make('from')->label('از تاریخ')->jalali(),
                        DatePicker::make('until')->label('تا تاریخ')->jalali(),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $from = filled($data['from'] ?? null) ? Carbon::parse((string) $data['from'])->startOfDay() : null;
                        $until = filled($data['until'] ?? null) ? Carbon::parse((string) $data['until'])->endOfDay() : null;

                        return $query
                            ->when($from, fn (Builder $q) => $q->where('created_at', '>=', $from))
                            ->when($until, fn (Builder $q) => $q->where('created_at', '<=', $until));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if (filled($data['from'] ?? null)) {
                            $indicators[] = 'از '.PersianFormat::date(Carbon::parse((string) $data['from']));
                        }
                        if (filled($data['until'] ?? null)) {
                            $indicators[] = 'تا '.PersianFormat::date(Carbon::parse((string) $data['until']));
                        }

                        return $indicators;
                    }),
            ])
            ->recordActions([self::revertTextReplacementAction()])
            ->emptyStateHeading('هنوز فعالیتی ثبت نشده');
    }

    /** همان برگرداندن صفحه‌ی «جایگزینی متن»؛ فقط روی ردیف «اجرا شد» و تا وقتی چیزی برای برگرداندن مانده */
    private static function revertTextReplacementAction(): Action
    {
        $run = fn (Activity $record): bool => $record->event === 'text_replaced' && $record->subject_type === (new TextReplacementRun)->getMorphClass();

        return Action::make('revertTextReplacement')
            ->label('برگرداندن این جایگزینی')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->visible(function (Activity $record) use ($run): bool {
                $user = Filament::auth()->user();
                if (! $user instanceof User || ! $user->hasRole('super_admin') || ! $run($record)) {
                    return false;
                }

                $record->loadMissing('subject');

                return $record->subject instanceof TextReplacementRun && $record->subject->canBeReverted();
            })
            ->requiresConfirmation()
            ->modalDescription('همه‌ی فیلدهایی که این اجرا عوض کرد به متن قبلی برمی‌گردند؛ فیلدی که بعداً دستی ویرایش شده دست نمی‌خورد.')
            ->action(function (Activity $record) use ($run): void {
                $user = Filament::auth()->user();
                $record->loadMissing('subject');
                $target = $run($record) && $record->subject instanceof TextReplacementRun ? $record->subject : null;
                abort_unless($user instanceof User && $user->hasRole('super_admin') && $target !== null, 403);
                if (! $target->canBeReverted()) {
                    Notification::make()->warning()->title('این جایگزینی دیگر قابل برگشت نیست.')->send();

                    return;
                }

                try {
                    $result = app(TextReplaceService::class)->revert($target, $user);
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('جایگزینی برگردانده شد')->body($result['reverted'].' فیلد برگشت.')->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListActivityLogs::route('/'),
        ];
    }
}
