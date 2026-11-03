<?php

namespace App\Filament\Resources\ContactMessages;

use App\Filament\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Resources\ContactMessages\Pages\ViewContactMessage;
use App\Models\ContactMessage;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Contact\ContactMessageService;
use App\Services\Contact\UnreadContactMessagesCounter;
use App\Support\EmailSwitch;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * پیام‌های فرم تماس: فهرست، مشاهده (باز کردن پیام را خوانده می‌کند)، پاسخ ایمیلی و علامت‌گذاری.
 * ایمیل مخاطب فقط در پنل دیده می‌شود (مدل آن را از JSON پنهان کرده). حذف فقط مدیر کل است (جدول حذف نرم ندارد).
 * متن پیام در نمایش escape می‌شود؛ هیچ HTML خام از مخاطب رندر نمی‌شود.
 */
class ContactMessageResource extends Resource
{
    protected static ?string $model = ContactMessage::class;

    protected static ?string $slug = 'contact-messages';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'پیام تماس';

    protected static ?string $pluralModelLabel = 'پیام‌های تماس';

    protected static ?string $navigationLabel = 'پیام‌های تماس';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /** تعداد پیام‌های خوانده‌نشده (کش کوتاه؛ با هر تغییر پیام پاک می‌شود) */
    public static function getNavigationBadge(): ?string
    {
        $count = UnreadContactMessagesCounter::count();

        return $count > 0 ? PersianFormat::number($count) : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    /** مشاهده‌ی پیام؛ همه متن‌ها با TextEntry (escape‌شده) نمایش داده می‌شوند */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('پیام')
                ->columns(2)
                ->schema([
                    TextEntry::make('name')->label('نام'),
                    TextEntry::make('email')->label('ایمیل')->copyable(),
                    TextEntry::make('subject')->label('موضوع')->columnSpanFull(),
                    TextEntry::make('created_at')
                        ->label('تاریخ ارسال')
                        ->state(fn (ContactMessage $record): string => PersianFormat::dateTime($record->created_at)),
                    TextEntry::make('body')->label('متن پیام')->columnSpanFull()->extraAttributes(['style' => 'white-space: pre-line']),
                ]),
            Section::make('پاسخ')
                ->visible(fn (ContactMessage $record): bool => $record->isReplied())
                ->schema([
                    TextEntry::make('replied_at')
                        ->label('زمان پاسخ')
                        ->state(fn (ContactMessage $record): string => PersianFormat::dateTime($record->replied_at)),
                    TextEntry::make('replied_by_name')
                        ->label('پاسخ‌دهنده')
                        ->state(fn (ContactMessage $record): string => $record->replied_by === null ? '—' : $record->repliedBy->name),
                    TextEntry::make('reply_body')->label('متن پاسخ')->columnSpanFull()->extraAttributes(['style' => 'white-space: pre-line']),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // خوانده‌نشده‌ها اول (ایندکس is_read)، بعد جدیدترین
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('is_read')->orderByDesc('created_at')->orderByDesc('id'))
            ->paginated([25, 50, 100])
            ->recordUrl(fn (ContactMessage $record): string => static::getUrl('view', ['record' => $record]))
            ->columns([
                IconColumn::make('is_read')
                    ->label('خوانده')
                    ->boolean(),
                TextColumn::make('name')
                    ->label('نام')
                    ->searchable()
                    ->weight(fn (ContactMessage $record): ?string => $record->is_read ? null : 'bold'),
                TextColumn::make('subject')
                    ->label('موضوع')
                    ->limit(50)
                    ->searchable(),
                TextColumn::make('email')
                    ->label('ایمیل')
                    ->searchable(),
                TextColumn::make('reply_state')
                    ->label('پاسخ')
                    ->badge()
                    ->state(fn (ContactMessage $record): string => $record->isReplied() ? 'پاسخ داده شد' : 'بدون پاسخ')
                    ->color(fn (string $state): string => $state === 'پاسخ داده شد' ? 'success' : 'gray'),
                TextColumn::make('created_at')
                    ->label('تاریخ')
                    ->state(fn (ContactMessage $record): string => PersianFormat::dateTime($record->created_at))
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_read')
                    ->label('خوانده‌شده')
                    ->trueLabel('خوانده‌شده')
                    ->falseLabel('خوانده‌نشده'),
                TernaryFilter::make('replied')
                    ->label('پاسخ‌داده‌شده')
                    ->trueLabel('پاسخ داده شده')
                    ->falseLabel('بدون پاسخ')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('replied_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('replied_at'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->recordActions([
                ViewAction::make()->label('مشاهده'),
                self::toggleReadAction(),
                self::replyAction(),
                self::recordReplyAction(),
                DeleteAction::make()
                    ->modalDescription('این پیام برای همیشه حذف می‌شود و قابل بازگردانی نیست.'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('هنوز پیامی دریافت نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContactMessages::route('/'),
            'view' => ViewContactMessage::route('/{record}'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof ContactMessage ? $record->subject : 'پیام تماس';
    }

    /** علامت‌گذاری خوانده/نخوانده با save() مدل (observer شمارنده را تازه می‌کند) */
    public static function toggleReadAction(): Action
    {
        return Action::make('toggleRead')
            ->label(fn (ContactMessage $record): string => $record->is_read ? 'علامت نخوانده' : 'علامت خوانده')
            ->icon(fn (ContactMessage $record) => $record->is_read ? Heroicon::OutlinedEnvelope : Heroicon::OutlinedEnvelopeOpen)
            ->color('gray')
            ->visible(fn (ContactMessage $record): bool => self::userCan('update', $record))
            ->action(function (ContactMessage $record): void {
                abort_unless(self::userCan('update', $record), 403);

                $service = app(ContactMessageService::class);
                $record->is_read ? $service->markUnread($record) : $service->markRead($record);
            });
    }

    /**
     * پاسخ ایمیلی (دبیر به بالا): ایمیل در صف می‌رود و «پاسخ داده شد» ثبت می‌شود.
     * موضوع ایمیل «Re: ...» است و از سرور ساخته می‌شود، نه از ورودی کاربر.
     */
    public static function replyAction(): Action
    {
        return Action::make('reply')
            ->label('پاسخ با ایمیل')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('primary')
            ->disabled(fn (): bool => ! EmailSwitch::enabled())
            ->tooltip(fn (): ?string => EmailSwitch::enabled() ? null : EmailSwitch::DISABLED_MESSAGE)
            ->modalHeading('پاسخ با ایمیل')
            ->modalDescription(fn (ContactMessage $record): string => 'ایمیل به '.$record->email.' ارسال می‌شود.')
            ->modalSubmitActionLabel('ارسال پاسخ')
            ->schema([
                Textarea::make('body')
                    ->label('متن پاسخ')
                    ->required()
                    ->rows(7)
                    ->maxLength(ContactMessageService::MAX_REPLY_LENGTH),
            ])
            ->visible(fn (ContactMessage $record): bool => self::userCan('reply', $record))
            ->action(function (ContactMessage $record, array $data, Action $action): void {
                try {
                    app(ContactMessageService::class)->reply($record, (string) ($data['body'] ?? ''), self::actor());

                    Notification::make()->success()->title('پاسخ در صف ارسال قرار گرفت')->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('ارسال نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    /**
     * ثبت پاسخ متنی بدون ایمیل (دبیر به بالا): برای وقتی که با تلفن یا راه دیگری جواب داده شده
     * یا سرویس ایمیل خاموش است. «پاسخ داده شد» و متن پاسخ ذخیره می‌شود ولی هیچ ایمیلی نمی‌رود.
     */
    public static function recordReplyAction(): Action
    {
        return Action::make('recordReply')
            ->label('ثبت پاسخ (بدون ایمیل)')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalHeading('ثبت پاسخ متنی')
            ->modalDescription('فقط ذخیره می‌شود و برای مخاطب ایمیلی ارسال نمی‌شود.')
            ->modalSubmitActionLabel('ثبت پاسخ')
            ->schema([
                Textarea::make('body')
                    ->label('متن پاسخ')
                    ->required()
                    ->rows(7)
                    ->maxLength(ContactMessageService::MAX_REPLY_LENGTH),
            ])
            ->visible(fn (ContactMessage $record): bool => self::userCan('reply', $record))
            ->action(function (ContactMessage $record, array $data, Action $action): void {
                try {
                    app(ContactMessageService::class)->recordReply($record, (string) ($data['body'] ?? ''), self::actor());

                    Notification::make()->success()->title('پاسخ ثبت شد')->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('ثبت نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    private static function userCan(string $ability, ?ContactMessage $record = null): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return $record === null ? $user->can($ability, ContactMessage::class) : $user->can($ability, $record);
    }

    private static function actor(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
