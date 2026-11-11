<?php

namespace App\Filament\Resources\News\Actions;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\News\BulkResult;
use App\Services\News\NewsWorkflow;
use App\Services\News\NewsWorkflowException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * دکمه‌های تغییر وضعیت خبر؛ یک تعریف مشترک برای ردیف جدول، صفحه ویرایش و صف تأیید.
 * هیچ منطق وضعیتی اینجا نیست: همه چیز به NewsWorkflow سپرده می‌شود تا قوانین (مثل تصویر اصلی) دور زده نشود.
 */
final class NewsWorkflowActions
{
    /** سقف تعداد خطاهای فهرست‌شده در پیام عملیات گروهی */
    private const MAX_LISTED_FAILURES = 8;

    public static function submit(): Action
    {
        return Action::make('submit')
            ->label('ارسال برای بررسی')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading('ارسال خبر برای بررسی؟')
            ->modalDescription('بعد از ارسال، تا زمان تصمیم دبیر نمی‌توانید خبر را ویرایش کنید.')
            ->visible(fn (News $record): bool => self::can('submit', $record) && in_array($record->status, [NewsStatus::Draft, NewsStatus::Rejected], true))
            ->action(fn (News $record, mixed $livewire) => self::run(
                $livewire,
                $record,
                fn (News $fresh, User $actor) => app(NewsWorkflow::class)->submit($fresh, $actor),
                'خبر برای بررسی ارسال شد',
            ));
    }

    public static function publish(): Action
    {
        return Action::make('publish')
            ->label('انتشار')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('انتشار خبر؟')
            // قفل «متن خام منبع»: دکمه برای همه (حتی مدیر کل) غیرفعال و دلیلش نوشته می‌شود
            ->disabled(fn (News $record): bool => $record->is_raw_source)
            ->tooltip(fn (News $record): ?string => $record->is_raw_source ? 'این خبر متن خام منبع است و باید بازنویسی شود' : null)
            ->visible(fn (News $record): bool => self::can('publish', $record) && $record->status !== NewsStatus::Published)
            ->action(fn (News $record, mixed $livewire) => self::run(
                $livewire,
                $record,
                fn (News $fresh, User $actor) => app(NewsWorkflow::class)->publish($fresh, $actor),
                'خبر منتشر شد',
            ));
    }

    public static function schedule(): Action
    {
        return Action::make('schedule')
            ->label('زمان‌بندی انتشار')
            ->icon(Heroicon::OutlinedClock)
            ->color('info')
            ->modalHeading('زمان‌بندی انتشار')
            ->disabled(fn (News $record): bool => $record->is_raw_source)
            ->tooltip(fn (News $record): ?string => $record->is_raw_source ? 'این خبر متن خام منبع است و باید بازنویسی شود' : null)
            ->schema([
                DateTimePicker::make('published_at')
                    ->label('تاریخ و ساعت انتشار')
                    ->jalali()
                    ->seconds(false)
                    ->required()
                    ->minDate(now()),
            ])
            ->visible(fn (News $record): bool => self::can('publish', $record) && $record->status !== NewsStatus::Published)
            ->action(fn (News $record, array $data, mixed $livewire) => self::run(
                $livewire,
                $record,
                fn (News $fresh, User $actor) => app(NewsWorkflow::class)->schedule($fresh, $actor, Carbon::parse((string) $data['published_at'])),
                'انتشار خبر زمان‌بندی شد',
            ));
    }

    public static function reject(): Action
    {
        return Action::make('reject')
            ->label('رد خبر')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalHeading('رد خبر')
            ->schema([self::reasonField()])
            ->visible(fn (News $record): bool => self::can('reject', $record) && $record->status !== NewsStatus::Rejected)
            ->action(fn (News $record, array $data, mixed $livewire) => self::run(
                $livewire,
                $record,
                fn (News $fresh, User $actor) => app(NewsWorkflow::class)->reject($fresh, $actor, (string) $data['reason']),
                'خبر رد شد',
            ));
    }

    /** انتشار گروهی (دبیر به بالا) */
    public static function bulkPublish(): BulkAction
    {
        return BulkAction::make('bulkPublish')
            ->label('انتشار انتخاب‌شده‌ها')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('خبرهای بدون تصویر اصلی منتشر نمی‌شوند و در گزارش پایانی می‌آیند.')
            ->visible(fn (): bool => self::managesAll())
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                $actor = self::actor();
                $result = app(NewsWorkflow::class)->publishMany(self::freshModels($records), $actor);

                self::notifyBulk($result, 'منتشر شد');
            });
    }

    /** رد گروهی با یک دلیل مشترک (دلیل اجباری است) */
    public static function bulkReject(): BulkAction
    {
        return BulkAction::make('bulkReject')
            ->label('رد انتخاب‌شده‌ها')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalHeading('رد گروهی خبرها')
            ->schema([self::reasonField()])
            ->visible(fn (): bool => self::managesAll())
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data): void {
                $actor = self::actor();
                $result = app(NewsWorkflow::class)->rejectMany(self::freshModels($records), $actor, (string) $data['reason']);

                self::notifyBulk($result, 'رد شد');
            });
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')
            ->label('دلیل رد')
            ->helperText('خبرنگار این دلیل را در فهرست و صفحه ویرایش خبرش می‌بیند.')
            ->required()
            ->rows(4)
            ->maxLength(NewsWorkflow::REJECT_REASON_MAX_LENGTH);
    }

    /**
     * اجرای یک تغییر وضعیت روی خبر تازه‌خوانده‌شده و اعلان نتیجه.
     * چرا خبر دوباره از دیتابیس خوانده می‌شود: ردیف جدول فقط ستون‌های سبک را دارد (بدون متن) و
     * ذخیره‌ی مدل ناقص نسخه تاریخچه خالی می‌ساخت.
     *
     * @param  \Closure(News, User): mixed  $operation
     */
    private static function run(mixed $livewire, News $record, \Closure $operation, string $successTitle): void
    {
        try {
            $actor = self::actor();

            // در صفحه ویرایش، تغییرات ذخیره‌نشده فرم اول ذخیره می‌شود تا با تغییر وضعیت از دست نرود
            if ($livewire instanceof EditRecord && self::can('update', $record)) {
                $livewire->save(shouldRedirect: false, shouldSendSavedNotification: false);
            }

            $operation(News::query()->whereKey($record->getKey())->firstOrFail(), $actor);
        } catch (NewsWorkflowException $exception) {
            Notification::make()->danger()->title('انجام نشد')->body($exception->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($successTitle)->send();

        if ($livewire instanceof EditRecord) {
            // فرم با وضعیت و تاریخ تازه دوباره بارگذاری می‌شود
            $livewire->redirect($livewire::getResource()::getUrl('edit', ['record' => $record]), navigate: true);
        }
    }

    /**
     * ردیف‌های انتخاب‌شده با تمام ستون‌ها دوباره خوانده می‌شوند (یک کوئری).
     *
     * @param  Collection<int, mixed>  $records
     * @return Collection<int, News>
     */
    private static function freshModels(Collection $records): Collection
    {
        return News::query()->whereKey($records->map(fn (mixed $record) => $record instanceof News ? $record->getKey() : null)->filter()->all())->get();
    }

    private static function notifyBulk(BulkResult $result, string $verb): void
    {
        $succeeded = count($result->succeeded);
        $failed = count($result->failed);

        $notification = Notification::make()
            ->title($succeeded.' خبر '.$verb.($failed > 0 ? ' و '.$failed.' خبر نه' : ''))
            ->color($failed === 0 ? 'success' : ($succeeded === 0 ? 'danger' : 'warning'));

        if ($failed > 0) {
            $lines = [];
            foreach (array_slice($result->failed, 0, self::MAX_LISTED_FAILURES) as $failure) {
                $title = Str::limit($failure['news']->getTranslation('title', 'fa'), 50);
                $lines[] = e($title).': '.e($failure['reason']);
            }
            if ($failed > self::MAX_LISTED_FAILURES) {
                $lines[] = 'و '.($failed - self::MAX_LISTED_FAILURES).' مورد دیگر';
            }

            $notification->body(new HtmlString(implode('<br>', $lines)));
        }

        $notification->send();
    }

    private static function can(string $ability, News $news): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability, $news);
    }

    private static function managesAll(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && NewsPolicy::managesAll($user);
    }

    private static function actor(): User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            throw NewsWorkflowException::forbidden();
        }

        return $user;
    }
}
