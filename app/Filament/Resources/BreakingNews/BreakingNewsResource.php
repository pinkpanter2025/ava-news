<?php

namespace App\Filament\Resources\BreakingNews;

use App\Enums\NewsStatus;
use App\Filament\Resources\BreakingNews\Pages\ListBreakingNews;
use App\Models\News;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\AdminActionException;
use App\Services\News\BreakingNewsService;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * مدیریت خبرهای فوری فعال (فقط دبیر به بالا).
 * چرا Resource روی همان مدل خبر: فقط فهرست «فوری و منقضی‌نشده» با دو دکمه‌ی تمدید و پایان لازم است،
 * و منطق در BreakingNewsService است تا هر تغییر با save() تکی (تاریخچه، لاگ، کش) انجام شود.
 */
class BreakingNewsResource extends Resource
{
    protected static ?string $model = News::class;

    protected static ?string $slug = 'breaking-news';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'خبرهای فوری';

    protected static ?string $modelLabel = 'خبر فوری';

    protected static ?string $pluralModelLabel = 'خبرهای فوری';

    /** ستون‌های سبک فهرست؛ متن خبر خوانده نمی‌شود */
    private const LIST_COLUMNS = ['id', 'title', 'status', 'is_breaking', 'breaking_until', 'published_at', 'deleted_at'];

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

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->scopes(['breakingUnexpired'])->select(self::LIST_COLUMNS);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('breaking_until')
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('title')
                    ->label('تیتر')
                    ->state(fn (News $record): string => $record->getTranslation('title', 'fa'))
                    ->limit(70)
                    ->wrap(),
                TextColumn::make('status')
                    ->label('وضعیت خبر')
                    ->badge()
                    ->formatStateUsing(fn (NewsStatus $state): string => $state->label())
                    ->color(fn (NewsStatus $state): string => $state->color()),
                TextColumn::make('remaining')
                    ->label('زمان باقی‌مانده')
                    ->state(fn (News $record): string => $record->breaking_until === null ? '—' : PersianFormat::remaining($record->breaking_until)),
                TextColumn::make('breaking_until')
                    ->label('پایان فوری')
                    ->state(fn (News $record): string => PersianFormat::dateTime($record->breaking_until))
                    ->sortable(),
            ])
            ->recordActions([
                self::extendAction(),
                self::endAction(),
            ])
            ->emptyStateHeading('خبر فوری فعالی وجود ندارد');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBreakingNews::route('/'),
        ];
    }

    /** تمدید به اندازه ساعت تنظیم‌شده (از مهلت فعلی یا اکنون، هر کدام دیرتر) */
    private static function extendAction(): Action
    {
        return Action::make('extend')
            ->label(fn (): string => 'تمدید '.PersianFormat::number(app(BreakingNewsService::class)->hours()).' ساعت')
            ->icon(Heroicon::OutlinedClock)
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading('تمدید خبر فوری؟')
            ->modalDescription(fn (): string => 'مهلت فوری بودن '.PersianFormat::number(app(BreakingNewsService::class)->hours()).' ساعت به مهلت فعلی اضافه می‌شود.')
            ->action(fn (News $record) => self::run(
                fn (BreakingNewsService $service, User $actor) => $service->extend($record, $actor),
                'خبر فوری تمدید شد',
            ));
    }

    /** پایان فوری: خبر فوری بودنش را از دست می‌دهد (خبر حذف یا پنهان نمی‌شود) */
    private static function endAction(): Action
    {
        return Action::make('end')
            ->label('پایان فوری')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('پایان فوری بودن خبر؟')
            ->modalDescription('خبر از بخش خبرهای فوری سایت خارج می‌شود؛ خود خبر پنهان یا حذف نمی‌شود.')
            ->action(fn (News $record) => self::run(
                fn (BreakingNewsService $service, User $actor) => $service->end($record, $actor),
                'فوری بودن خبر پایان یافت',
            ));
    }

    /**
     * اجرای عملیات سرویس و اعلان نتیجه.
     *
     * @param  \Closure(BreakingNewsService, User): mixed  $operation
     */
    private static function run(\Closure $operation, string $successTitle): void
    {
        $actor = Filament::auth()->user();

        try {
            abort_unless($actor instanceof User, 403);

            $operation(app(BreakingNewsService::class), $actor);
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('انجام نشد')->body($exception->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($successTitle)->send();
    }
}
