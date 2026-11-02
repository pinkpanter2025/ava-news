<?php

namespace App\Filament\Resources\Comments;

use App\Enums\CommentStatus;
use App\Filament\Resources\Comments\Pages\ListComments;
use App\Models\Comment;
use App\Models\News;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Comments\CommentService;
use App\Services\Comments\PendingCommentsCounter;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * مدیریت نظرها: تأیید، رد، پاسخ رسمی «آوا نیوز» و حذف نرم (دسترسی‌ها با CommentPolicy).
 * نام، ایمیل و آی‌پی نویسنده فقط اینجا (پنل) دیده می‌شود؛ مدل آن‌ها را از JSON عمومی پنهان کرده است.
 */
class CommentResource extends Resource
{
    protected static ?string $model = Comment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 8;

    protected static ?string $modelLabel = 'نظر';

    protected static ?string $pluralModelLabel = 'نظرها';

    protected static ?string $navigationLabel = 'نظرها';

    /** سقف نتیجه جستجوی خبر در فیلتر */
    private const NEWS_SEARCH_LIMIT = 30;

    public static function canCreate(): bool
    {
        return false;
    }

    /** تعداد نظرهای منتظر تأیید (کش کوتاه؛ با هر تغییر نظر پاک می‌شود) */
    public static function getNavigationBadge(): ?string
    {
        $count = PendingCommentsCounter::count();

        return $count > 0 ? PersianFormat::number($count) : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                // همه رابطه‌ها یک‌جا خوانده می‌شوند (بدون N+1)؛ خبر حذف‌نرم‌شده هم عنوانش دیده می‌شود
                ->with(['user:id,name', 'newsWithTrashed:id,title']))
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('body')
                    ->label('متن نظر')
                    ->limit(90)
                    ->tooltip(fn (Comment $record): string => $record->body)
                    ->searchable(),
                TextColumn::make('author')
                    ->label('نویسنده')
                    ->state(fn (Comment $record): string => $record->displayName())
                    ->description(fn (Comment $record): ?string => self::authorDetails($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $inner) use ($search): void {
                        // % و _ در متن جستجو نباید به‌عنوان الگو تعبیر شوند
                        $term = '%'.addcslashes($search, '%_\\').'%';
                        $inner->where('guest_name', 'like', $term)->orWhere('guest_email', 'like', $term);
                    })),
                TextColumn::make('news')
                    ->label('خبر')
                    ->state(fn (Comment $record): ?string => $record->newsWithTrashed?->getTranslation('title', 'fa'))
                    ->limit(40)
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (Comment $record): string => self::statusLabel($record))
                    ->color(fn (Comment $record): string => match (true) {
                        $record->trashed() => 'gray',
                        $record->status === CommentStatus::Approved => 'success',
                        $record->status === CommentStatus::Rejected => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('created_at')
                    ->label('تاریخ')
                    ->state(fn (Comment $record): string => PersianFormat::dateTime($record->created_at))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('وضعیت')
                    ->options(self::statusOptions()),
                self::newsFilter(),
                TrashedFilter::make()->label('حذف‌شده‌ها')->visible(fn (): bool => self::userCan('deleteAny')),
            ])
            ->recordActions([
                self::approveAction(),
                self::rejectAction(),
                self::replyAction(),
                DeleteAction::make()->modalDescription('نظر حذف نرم می‌شود و در صورت لزوم قابل بازگردانی است.'),
                RestoreAction::make()->visible(fn (Comment $record): bool => $record->trashed() && self::userCan('deleteAny')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    self::bulkModerateAction('bulkApprove', 'تأیید انتخاب‌شده‌ها', CommentStatus::Approved, Heroicon::OutlinedCheckCircle, 'success'),
                    self::bulkModerateAction('bulkReject', 'رد انتخاب‌شده‌ها', CommentStatus::Rejected, Heroicon::OutlinedXCircle, 'danger'),
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('هنوز نظری ثبت نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListComments::route('/'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return 'نظر';
    }

    private static function statusLabel(Comment $record): string
    {
        if ($record->trashed()) {
            return 'حذف‌شده';
        }

        $label = self::statusOptions()[$record->status->value];

        return $record->is_staff_reply ? 'پاسخ رسمی ('.$label.')' : $label;
    }

    /**
     * @return array<string, string>
     */
    private static function statusOptions(): array
    {
        return [
            CommentStatus::Pending->value => 'منتظر تأیید',
            CommentStatus::Approved->value => 'تأییدشده',
            CommentStatus::Rejected->value => 'ردشده',
        ];
    }

    /** ایمیل و آی‌پی مهمان زیر نامش؛ فقط در پنل. پاسخ رسمی ایمیل و آی‌پی ندارد */
    private static function authorDetails(Comment $record): ?string
    {
        if ($record->is_staff_reply) {
            return 'پاسخ به نظر شماره '.PersianFormat::number((int) $record->parent_id);
        }

        $parts = array_filter([$record->guest_email, $record->ip], fn (?string $value): bool => $value !== null && $value !== '');

        return $parts === [] ? null : implode(' | ', $parts);
    }

    private static function newsFilter(): SelectFilter
    {
        return SelectFilter::make('news_id')
            ->label('خبر')
            ->searchable()
            ->options([])
            ->getSearchResultsUsing(function (string $search): array {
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
            })
            ->getOptionLabelUsing(fn (mixed $value): ?string => News::query()->withTrashed()->whereKey($value)->first(['id', 'title'])?->getTranslation('title', 'fa'));
    }

    private static function approveAction(): Action
    {
        return Action::make('approve')
            ->label('تأیید')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Comment $record): bool => ! $record->trashed() && $record->status !== CommentStatus::Approved && self::userCan('approve', $record))
            ->action(fn (Comment $record) => self::moderate($record, CommentStatus::Approved));
    }

    private static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('رد')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Comment $record): bool => ! $record->trashed() && $record->status !== CommentStatus::Rejected && self::userCan('approve', $record))
            ->action(fn (Comment $record) => self::moderate($record, CommentStatus::Rejected));
    }

    private static function moderate(Comment $record, CommentStatus $status): void
    {
        try {
            $service = app(CommentService::class);
            $status === CommentStatus::Approved ? $service->approve($record, self::actor()) : $service->reject($record, self::actor());

            Notification::make()->success()->title($status === CommentStatus::Approved ? 'نظر تأیید شد' : 'نظر رد شد')->send();
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('انجام نشد')->body($exception->getMessage())->send();
        }
    }

    /**
     * پاسخ رسمی «آوا نیوز» (دبیر به بالا): نظر تازه‌ی تأییدشده زیر همین نظر. فقط به نظر تأییدشده‌ی سطح اول.
     */
    private static function replyAction(): Action
    {
        return Action::make('reply')
            ->label('پاسخ آوا نیوز')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('primary')
            ->modalHeading('پاسخ رسمی «آوا نیوز»')
            ->modalDescription('پاسخ فوراً تأیید و با نام «پاسخ آوا نیوز» نمایش داده می‌شود (نام شما دیده نمی‌شود).')
            ->modalSubmitActionLabel('ثبت پاسخ')
            ->schema([
                Textarea::make('body')
                    ->label('متن پاسخ')
                    ->required()
                    ->rows(5)
                    ->maxLength(Comment::MAX_BODY_LENGTH),
            ])
            ->visible(fn (Comment $record): bool => self::userCan('reply', $record))
            ->action(function (Comment $record, array $data, Action $action): void {
                try {
                    app(CommentService::class)->reply($record, (string) ($data['body'] ?? ''), self::actor());

                    Notification::make()->success()->title('پاسخ ثبت شد')->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('ثبت نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    /** تأیید/رد گروهی؛ هر نظر جدا با save() ذخیره می‌شود (observer هر کدام اجرا می‌شود) */
    private static function bulkModerateAction(string $name, string $label, CommentStatus $status, Heroicon $icon, string $color): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->requiresConfirmation()
            ->visible(fn (): bool => self::userCan('approveAny'))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records) use ($status): void {
                abort_unless(self::userCan('approveAny'), 403);

                /** @var Collection<int, Comment> $records */
                $result = app(CommentService::class)->moderateMany($records, $status, self::actor());

                $notification = Notification::make()
                    ->title(PersianFormat::number($result['changed']).' نظر '.($status === CommentStatus::Approved ? 'تأیید' : 'رد').' شد')
                    ->color($result['failed'] === 0 ? 'success' : 'warning');

                if ($result['failed'] > 0) {
                    $notification->body(PersianFormat::number($result['failed']).' نظر قابل تغییر نبود.');
                }

                $notification->send();
            });
    }

    /** بررسی دسترسی کاربر فعلی پنل با Policy (با رکورد، یا بدون رکورد برای دسترسی‌های کلی مثل deleteAny) */
    private static function userCan(string $ability, ?Comment $record = null): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return $record === null ? $user->can($ability, Comment::class) : $user->can($ability, $record);
    }

    private static function actor(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
