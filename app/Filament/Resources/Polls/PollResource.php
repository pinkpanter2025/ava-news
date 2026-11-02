<?php

namespace App\Filament\Resources\Polls;

use App\Filament\Resources\Polls\Pages\CreatePoll;
use App\Filament\Resources\Polls\Pages\EditPoll;
use App\Filament\Resources\Polls\Pages\ListPolls;
use App\Models\News;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Polls\PollResults;
use App\Services\Polls\PollService;
use App\Services\Support\LocalizedFields;
use App\Support\PersianFormat;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use UnitEnum;

/**
 * مدیریت نظرسنجی‌ها (دبیر به بالا؛ دسترسی‌ها با PollPolicy).
 *
 * قفل رأی: گزینه یا نظرسنجی دارای رأی حذف نمی‌شود (فرم، دکمه‌ها، عملیات گروهی و لایه مدل). نظرسنجی دارای رأی فقط غیرفعال می‌شود.
 * نتایج از شمارش رأی‌های ثبت‌شده (poll_votes) می‌آید، نه شمارنده‌ی کش؛ ببینید PollResults.
 */
class PollResource extends Resource
{
    protected static ?string $model = Poll::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 9;

    protected static ?string $modelLabel = 'نظرسنجی';

    protected static ?string $pluralModelLabel = 'نظرسنجی‌ها';

    protected static ?string $navigationLabel = 'نظرسنجی';

    /** حداقل و حداکثر تعداد گزینه */
    public const MIN_OPTIONS = 2;

    public const MAX_OPTIONS = 10;

    /** سقف نتیجه جستجوی خبر */
    private const NEWS_SEARCH_LIMIT = 20;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('نظرسنجی')
                ->columns(2)
                ->schema([
                    TextInput::make('question.fa')
                        ->label('سؤال (فارسی)')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('question.en')
                        ->label('سؤال (انگلیسی)')
                        ->maxLength(255)
                        ->extraInputAttributes(['dir' => 'ltr']),
                    DateTimePicker::make('starts_at')
                        ->label('شروع')
                        ->jalali()
                        ->seconds(false),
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
                    Select::make('news_id')
                        ->label('اتصال به خبر (اختیاری)')
                        ->searchable()
                        ->options([])
                        ->getSearchResultsUsing(fn (string $search): array => self::searchNews($search))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => News::query()->withTrashed()->whereKey($value)->first(['id', 'title'])?->getTranslation('title', 'fa'))
                        ->rules([Rule::exists('news', 'id')]),
                    Toggle::make('is_active')
                        ->label('فعال')
                        ->default(true),
                ]),
            Section::make('گزینه‌ها')
                ->description('گزینه‌ی دارای رأی حذف نمی‌شود. ترتیب را با کشیدن و رها کردن عوض کنید.')
                ->schema([
                    Repeater::make('options')
                        ->hiddenLabel()
                        ->relationship('options')
                        ->orderColumn('sort_order')
                        ->reorderable()
                        ->minItems(self::MIN_OPTIONS)
                        ->maxItems(self::MAX_OPTIONS)
                        ->defaultItems(self::MIN_OPTIONS)
                        ->addActionLabel('افزودن گزینه')
                        ->itemLabel(fn (array $state): ?string => $state['title']['fa'] ?? null)
                        // attributesToArray فقط ترجمه زبان فعلی را می‌دهد؛ فرم هر دو زبان را لازم دارد
                        ->mutateRelationshipDataBeforeFillUsing(function (array $data, Repeater $component): array {
                            $record = $component->getCachedExistingRecords()->get('record-'.($data['id'] ?? ''));

                            if ($record instanceof PollOption) {
                                $data['title'] = $record->getTranslations('title');
                            }

                            return $data;
                        })
                        ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => ['title' => LocalizedFields::clean($data['title'] ?? [])] + $data)
                        ->mutateRelationshipDataBeforeSaveUsing(function (array $data, PollOption $record): array {
                            // زبان خالی‌شده باید از مدل هم برداشته شود (fill فقط ادغام می‌کند)
                            $titles = LocalizedFields::clean($data['title'] ?? []);
                            LocalizedFields::replace($record, 'title', $titles);
                            $data['title'] = $titles;

                            return $data;
                        })
                        ->deleteAction(fn (Action $action): Action => $action->before(function (Action $action, array $arguments, Repeater $component): void {
                            // دکمه‌ی حذف یک گزینه‌ی دارای رأی را متوقف می‌کند (قفل سمت سرور در EditPoll و observer هم هست)
                            $ids = PollService::optionIdsFromRepeaterState([(string) ($arguments['item'] ?? '') => true]);
                            $option = $ids === [] ? null : PollOption::query()->find($ids[0]);

                            if ($option instanceof PollOption && $option->hasVotes()) {
                                Notification::make()->danger()->title('حذف نشد')->body((string) $option->deletionBlockReason())->send();
                                $action->halt();
                            }
                        }))
                        ->schema([
                            TextInput::make('title.fa')
                                ->label('گزینه (فارسی)')
                                ->required()
                                ->maxLength(255),
                            TextInput::make('title.en')
                                ->label('گزینه (انگلیسی)')
                                ->maxLength(255)
                                ->extraInputAttributes(['dir' => 'ltr']),
                        ])
                        ->columns(2),
                ]),
            Section::make('نتایج')
                ->visible(fn (?Poll $record): bool => $record?->exists === true)
                ->schema([
                    Html::make(fn (?Poll $record): HtmlString => self::resultsHtml($record)),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                // شمارش گزینه‌ها و رأی‌ها و خبر متصل، همه یک‌جا (بدون N+1)
                ->withCount(['options', 'votes'])
                ->with('news:id,title'))
            ->defaultSort('id', 'desc')
            ->paginated([25, 50])
            ->columns([
                TextColumn::make('question')
                    ->label('سؤال')
                    ->state(fn (Poll $record): string => $record->getTranslation('question', 'fa'))
                    ->limit(60)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $inner) use ($search): void {
                        $term = '%'.addcslashes($search, '%_\\').'%';
                        $inner->whereRaw("json_unquote(json_extract(`question`, '$.fa')) collate utf8mb4_unicode_ci like ?", [$term])
                            ->orWhereRaw("json_unquote(json_extract(`question`, '$.en')) collate utf8mb4_unicode_ci like ?", [$term]);
                    })),
                TextColumn::make('state')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (Poll $record): string => self::stateLabel($record))
                    ->color(fn (string $state): string => match ($state) {
                        'فعال' => 'success',
                        'زمان‌بندی‌شده' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('options_count')
                    ->label('گزینه‌ها')
                    ->state(fn (Poll $record): string => PersianFormat::number((int) $record->getAttribute('options_count'))),
                TextColumn::make('votes_count')
                    ->label('آراء')
                    ->state(fn (Poll $record): string => PersianFormat::number((int) $record->getAttribute('votes_count')))
                    ->sortable(),
                TextColumn::make('news')
                    ->label('خبر متصل')
                    ->state(fn (Poll $record): ?string => $record->news?->getTranslation('title', 'fa'))
                    ->limit(35)
                    ->placeholder('—'),
                TextColumn::make('ends_at')
                    ->label('پایان')
                    ->state(fn (Poll $record): string => PersianFormat::dateTime($record->ends_at)),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('فعال'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->modalDescription('نظرسنجی دارای رأی حذف نمی‌شود؛ آن را غیرفعال کنید.')
                    ->using(function (Model $record, DeleteAction $action): bool {
                        try {
                            abort_unless($record instanceof Poll, 404);
                            app(PollService::class)->delete($record);
                        } catch (AdminActionException $exception) {
                            // پیام روشن دلیل (دارای رأی) به‌جای پیام کلی «حذف نشد»
                            $action->failureNotificationTitle($exception->getMessage());

                            return false;
                        }

                        return true;
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    self::bulkDeleteAction(),
                ]),
            ])
            ->emptyStateHeading('هنوز نظرسنجی‌ای ساخته نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPolls::route('/'),
            'create' => CreatePoll::route('/create'),
            'edit' => EditPoll::route('/{record}/edit'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof Poll ? $record->getTranslation('question', 'fa') : 'نظرسنجی';
    }

    private static function resultsHtml(?Poll $record): HtmlString
    {
        if (! $record instanceof Poll || ! $record->exists) {
            return new HtmlString('');
        }

        $results = PollResults::for($record);

        return new HtmlString(view('filament.admin.poll-results', [
            'total' => PersianFormat::number($results['total']),
            'options' => array_map(fn (array $row): array => [
                'title' => $row['title'],
                'votes' => PersianFormat::number($row['votes']),
                'percent' => PersianFormat::digits($row['percent']),
                'percent_raw' => $row['percent'],
            ], $results['options']),
        ])->render());
    }

    /** فعال / غیرفعال / زمان‌بندی‌شده (هنوز شروع نشده) / پایان‌یافته */
    private static function stateLabel(Poll $poll): string
    {
        if (! $poll->is_active) {
            return 'غیرفعال';
        }
        if ($poll->starts_at !== null && $poll->starts_at->isFuture()) {
            return 'زمان‌بندی‌شده';
        }
        if ($poll->ends_at !== null && $poll->ends_at->isPast()) {
            return 'پایان‌یافته';
        }

        return 'فعال';
    }

    /**
     * @return array<int, string>
     */
    private static function searchNews(string $search): array
    {
        $term = '%'.addcslashes($search, '%_\\').'%';

        return News::query()
            ->withTrashed()
            ->where(fn (Builder $query) => $query
                ->whereRaw("json_unquote(json_extract(`title`, '$.fa')) collate utf8mb4_unicode_ci like ?", [$term])
                ->orWhereRaw("json_unquote(json_extract(`title`, '$.en')) collate utf8mb4_unicode_ci like ?", [$term]))
            ->latest('id')
            ->limit(self::NEWS_SEARCH_LIMIT)
            ->get(['id', 'title'])
            ->mapWithKeys(fn (News $news): array => [$news->getKey() => $news->getTranslation('title', 'fa')])
            ->all();
    }

    /** حذف گروهی با گزارش دلیل هر نظرسنجی ردشده (دارای رأی بقیه را متوقف نمی‌کند) */
    private static function bulkDeleteAction(): BulkAction
    {
        return BulkAction::make('delete')
            ->label('حذف انتخاب‌شده‌ها')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('نظرسنجی دارای رأی حذف نمی‌شود و دلیلش گزارش می‌شود.')
            ->visible(fn (): bool => self::userCan('deleteAny'))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                abort_unless(self::userCan('deleteAny'), 403);

                $deleted = 0;
                $failures = [];

                /** @var Collection<int, Poll> $records */
                foreach ($records as $poll) {
                    try {
                        app(PollService::class)->delete($poll);
                        $deleted++;
                    } catch (AdminActionException $exception) {
                        $failures[] = $poll->getTranslation('question', 'fa').': '.$exception->getMessage();
                    }
                }

                $notification = Notification::make()
                    ->title(PersianFormat::number($deleted).' نظرسنجی حذف شد'.($failures !== [] ? ' و '.PersianFormat::number(count($failures)).' نظرسنجی حذف نشد' : ''))
                    ->color($failures === [] ? 'success' : ($deleted === 0 ? 'danger' : 'warning'));

                if ($failures !== []) {
                    $notification->body(implode("\n", array_slice($failures, 0, 8)));
                }

                $notification->send();
            });
    }

    private static function userCan(string $ability): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability, Poll::class);
    }
}
