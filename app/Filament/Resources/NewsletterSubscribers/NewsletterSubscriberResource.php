<?php

namespace App\Filament\Resources\NewsletterSubscribers;

use App\Filament\Resources\NewsletterSubscribers\Pages\ListNewsletterSubscribers;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Newsletter\DailyDigest;
use App\Services\Newsletter\NewsletterExporter;
use App\Services\Newsletter\NewsletterSender;
use App\Services\Newsletter\NewsletterService;
use App\Support\EmailSwitch;
use App\Support\PersianFormat;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * مشترکین خبرنامه (دبیر به بالا؛ دسترسی‌ها با NewsletterSubscriberPolicy).
 * ارسال خبرنامه در این فاز ساخته نشده است. خروجی CSV/اکسل داده شخصی است: دسترسی جدا (newsletter.export) و لاگ فعالیت دارد.
 */
class NewsletterSubscriberResource extends Resource
{
    protected static ?string $model = NewsletterSubscriber::class;

    protected static ?string $slug = 'newsletter-subscribers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxStack;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'مشترک';

    protected static ?string $pluralModelLabel = 'خبرنامه';

    protected static ?string $navigationLabel = 'خبرنامه';

    /** مقدارهای فیلتر وضعیت */
    private const STATUS_CONFIRMED = 'confirmed';

    private const STATUS_UNSUBSCRIBED = 'unsubscribed';

    private const STATUS_ACTIVE = 'active';

    private const STATUS_UNCONFIRMED = 'unconfirmed';

    public static function canCreate(): bool
    {
        return self::userCan('create');
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('email')
                ->label('ایمیل')
                ->required()
                ->trim()
                ->email()
                ->maxLength(254)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->rules([
                    fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (is_string($value) && NewsletterSubscriber::query()->where('email', NewsletterService::normalizeEmail($value))->exists()) {
                            $fail(NewsletterService::duplicateMessage());
                        }
                    },
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('email')
                    ->label('ایمیل')
                    ->searchable(),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (NewsletterSubscriber $record): string => $record->statusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        'فعال' => 'success',
                        'لغو شده' => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('confirmed_at')
                    ->label('تاریخ تأیید')
                    ->state(fn (NewsletterSubscriber $record): string => PersianFormat::dateTime($record->confirmed_at))
                    ->sortable(),
                TextColumn::make('unsubscribed_at')
                    ->label('تاریخ لغو')
                    ->state(fn (NewsletterSubscriber $record): string => PersianFormat::dateTime($record->unsubscribed_at))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('تاریخ ثبت')
                    ->state(fn (NewsletterSubscriber $record): string => PersianFormat::dateTime($record->created_at))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('وضعیت')
                    ->options([
                        self::STATUS_ACTIVE => 'فعال (تأییدشده و لغو نشده)',
                        self::STATUS_CONFIRMED => 'تأییدشده',
                        self::STATUS_UNSUBSCRIBED => 'لغوشده',
                        self::STATUS_UNCONFIRMED => 'تأیید نشده',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        self::STATUS_ACTIVE => $query->whereNotNull('confirmed_at')->whereNull('unsubscribed_at'),
                        self::STATUS_CONFIRMED => $query->whereNotNull('confirmed_at'),
                        self::STATUS_UNSUBSCRIBED => $query->whereNotNull('unsubscribed_at'),
                        self::STATUS_UNCONFIRMED => $query->whereNull('confirmed_at'),
                        default => $query,
                    }),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('افزودن مشترک')
                    ->modalHeading('افزودن دستی مشترک')
                    ->modalDescription('ایمیل واردشده تأییدشده فرض می‌شود.')
                    ->using(function (array $data, CreateAction $action): Model {
                        try {
                            return app(NewsletterService::class)->add((string) ($data['email'] ?? ''), self::actor());
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return new NewsletterSubscriber;
                        }
                    })
                    ->successNotificationTitle('مشترک اضافه شد'),
                self::sendAction(),
                self::digestPreviewAction(),
                self::exportAction(NewsletterExporter::FORMAT_CSV, 'خروجی CSV'),
                self::exportAction(NewsletterExporter::FORMAT_XLSX, 'خروجی اکسل'),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->modalHeading('حذف مشترک')
                    ->modalDescription('مشترک برای همیشه از فهرست حذف می‌شود (جدول حذف نرم ندارد). برای قطع ارسال، لغو اشتراک ملایم‌تر است.')
                    ->using(function (Model $record, DeleteAction $action): bool {
                        try {
                            abort_unless($record instanceof NewsletterSubscriber, 404);

                            app(NewsletterService::class)->delete($record, self::actor());
                        } catch (AdminActionException $exception) {
                            $action->failureNotificationTitle($exception->getMessage());

                            return false;
                        }

                        return true;
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalDescription('مشترکین انتخاب‌شده برای همیشه حذف می‌شوند.'),
                ]),
            ])
            ->emptyStateHeading('هنوز مشترکی ثبت نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListNewsletterSubscribers::route('/'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof NewsletterSubscriber ? $record->email : 'مشترک';
    }

    /**
     * پیش‌نمایش خلاصه‌ی روزانه‌ی امروز دقیقاً با قالب ایمیل؛ چیزی ارسال نمی‌شود.
     * داخل iframe با sandbox کامل (بدون اسکریپت) نمایش داده می‌شود تا استایل ایمیل پنل را خراب نکند.
     */
    private static function digestPreviewAction(): Action
    {
        return Action::make('digestPreview')
            ->label('پیش‌نمایش خلاصه روزانه')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->visible(fn (): bool => self::userCan('send'))
            ->modalHeading('پیش‌نمایش خلاصه‌ی روزانه‌ی امروز')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('بستن')
            ->modalContent(fn (): HtmlString => new HtmlString(app(DailyDigest::class)->previewHtml(now())));
    }

    /**
     * ارسال خبرنامه به همه مشترکین فعال (در صف).
     * وقتی سرویس ایمیل خاموش است دکمه غیرفعال می‌ماند و دلیلش را نشان می‌دهد؛ سمت سرور هم NewsletterSender رد می‌کند.
     */
    private static function sendAction(): Action
    {
        return Action::make('sendNewsletter')
            ->label('ارسال خبرنامه')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('primary')
            ->visible(fn (): bool => self::userCan('send'))
            ->disabled(fn (): bool => ! EmailSwitch::enabled())
            ->tooltip(fn (): ?string => EmailSwitch::enabled() ? null : EmailSwitch::DISABLED_MESSAGE)
            ->modalHeading('ارسال خبرنامه')
            ->modalDescription('خبرنامه برای همه مشترکین فعال (تأییدشده و لغونکرده) در صف ارسال قرار می‌گیرد. لینک لغو عضویت خودکار در ایمیل است.')
            ->modalSubmitActionLabel('ارسال')
            ->schema([
                TextInput::make('subject')
                    ->label('موضوع')
                    ->required()
                    ->maxLength(NewsletterSender::MAX_SUBJECT_LENGTH),
                Textarea::make('body')
                    ->label('متن')
                    ->required()
                    ->rows(10)
                    ->maxLength(NewsletterSender::MAX_BODY_LENGTH),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    $count = app(NewsletterSender::class)->send((string) ($data['subject'] ?? ''), (string) ($data['body'] ?? ''), self::actor());

                    Notification::make()->success()->title('خبرنامه در صف ارسال قرار گرفت')
                        ->body('تعداد گیرندگان: '.PersianFormat::number($count))->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('ارسال نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    /**
     * خروجی همان چیزی که با فیلتر و جستجوی فعلی در جدول است (استریم و chunk در NewsletterExporter).
     * دسترسی newsletter.export جدا از دیدن فهرست است؛ هر خروجی در لاگ فعالیت ثبت می‌شود.
     */
    private static function exportAction(string $format, string $label): Action
    {
        return Action::make('export'.ucfirst($format))
            ->label($label)
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->visible(fn (): bool => self::userCan('export'))
            ->action(function (HasTable $livewire) use ($format) {
                abort_unless(self::userCan('export'), 403);

                return app(NewsletterExporter::class)->download($livewire->getTableQueryForExport(), $format, self::actor());
            });
    }

    private static function userCan(string $ability): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability, NewsletterSubscriber::class);
    }

    private static function actor(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
