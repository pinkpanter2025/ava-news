<?php

namespace App\Filament\Resources\Slider;

use App\Enums\NewsStatus;
use App\Filament\Resources\Slider\Pages\ManageSliderItems;
use App\Models\News;
use App\Models\SliderItem;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use App\Services\Slider\SliderService;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * مدیریت اسلایدر صفحه اصلی (فقط دبیر به بالا؛ دسترسی‌ها با SliderItemPolicy).
 * افزودن فقط از خبرهای منتشرشده‌ی دارای تصویر اصلی است و در SliderService سمت سرور هم اجبار می‌شود.
 * اسلاید منقضی حذف نمی‌شود؛ فقط با برچسب «منقضی» نشان داده می‌شود و در سایت دیده نمی‌شود.
 */
class SliderItemResource extends Resource
{
    protected static ?string $model = SliderItem::class;

    protected static ?string $slug = 'slider';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 5;

    protected static ?string $modelLabel = 'اسلاید';

    protected static ?string $pluralModelLabel = 'اسلایدر';

    protected static ?string $navigationLabel = 'اسلایدر';

    /** سقف نتیجه جستجوی خبر برای افزودن */
    private const SEARCH_LIMIT = 20;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('news_id')
                ->label('خبر')
                ->helperText('فقط خبرهای منتشرشده‌ی دارای تصویر اصلی که هنوز در اسلایدر نیستند. با تایپ بخشی از تیتر جستجو کنید.')
                ->required()
                ->searchable()
                ->getSearchResultsUsing(fn (string $search): array => self::searchEligibleNews($search))
                ->getOptionLabelUsing(fn (mixed $value): ?string => News::withTrashed()->find((int) $value, ['id', 'title'])?->getTranslation('title', 'fa'))
                // خبر یک اسلاید موجود عوض نمی‌شود؛ برای خبر دیگر اسلاید تازه بسازید
                ->disabled(fn (?SliderItem $record): bool => $record?->exists === true)
                ->dehydrated(fn (?SliderItem $record): bool => $record?->exists !== true),
            DateTimePicker::make('active_until')
                ->label('پایان نمایش (اختیاری)')
                ->helperText('خالی یعنی بدون پایان. بعد از این زمان اسلاید خودکار از سایت خارج می‌شود (حذف نمی‌شود).')
                ->jalali()
                ->seconds(false)
                ->minDate(now()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                // خبر حذف‌شده هم برای نمایش برچسب «خبر منتشر نیست» لازم است؛ فقط ستون‌های سبک خوانده می‌شود
                'newsWithTrashed' => fn ($news) => $news
                    ->select(['id', 'title', 'status', 'published_at', 'featured_media_id', 'deleted_at'])
                    ->with('featuredMedia:id,path,disk,sizes'),
            ]))
            ->defaultSort('sort_order')
            ->reorderable('sort_order', fn (): bool => self::userCan('reorder'))
            // Filament ترتیب را با یک کوئری گروهی می‌نویسد (بدون رویداد مدل)، پس کش اسلایدر صریحاً پاک می‌شود
            ->afterReordering(fn () => app(SiteCache::class)->forgetSlider())
            ->paginated([25, 50])
            ->defaultPaginationPageOption(25)
            ->columns([
                ImageColumn::make('thumb')
                    ->label('تصویر')
                    ->state(fn (SliderItem $record): ?string => $record->newsWithTrashed?->featuredMedia?->pathForSize('thumb'))
                    ->disk('public')
                    ->imageHeight(44),
                TextColumn::make('title')
                    ->label('تیتر خبر')
                    ->state(fn (SliderItem $record): string => $record->newsWithTrashed?->getTranslation('title', 'fa') ?? '—')
                    // تیتر در جدول خبر است، پس جستجو با whereHas روی رابطه (شامل خبر حذف‌شده) انجام می‌شود
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                        'newsWithTrashed',
                        fn (Builder $news) => self::whereTitleLike($news, $search),
                    ))
                    ->limit(70)
                    ->wrap(),
                TextColumn::make('state')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (SliderItem $record): string => self::stateLabel($record))
                    ->color(fn (string $state): string => match ($state) {
                        'فعال' => 'success',
                        'منقضی' => 'gray',
                        default => 'warning',
                    }),
                TextColumn::make('active_until')
                    ->label('پایان نمایش')
                    ->state(fn (SliderItem $record): string => $record->active_until === null ? 'بدون پایان' : PersianFormat::dateTime($record->active_until)),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading('ویرایش پایان نمایش')
                    ->using(function (Model $record, array $data, EditAction $action): Model {
                        try {
                            abort_unless($record instanceof SliderItem, 404);

                            return app(SliderService::class)->updateEndDate($record, self::parseDate($data['active_until'] ?? null));
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return $record;
                        }
                    }),
                DeleteAction::make()
                    ->modalDescription('فقط از اسلایدر برداشته می‌شود؛ خبر حذف نمی‌شود.'),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->label('افزودن به اسلایدر')
                    ->modalHeading('افزودن خبر به اسلایدر')
                    ->using(function (array $data, CreateAction $action): Model {
                        try {
                            $item = app(SliderService::class)->add((int) ($data['news_id'] ?? 0), self::parseDate($data['active_until'] ?? null));
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('افزوده نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return new SliderItem;
                        }

                        // بیشتر از سقف خطا نیست؛ فقط هشدار (سایت به تعداد مجاز نمایش می‌دهد)
                        $warning = app(SliderService::class)->overLimitWarning();
                        if ($warning !== null) {
                            Notification::make()->warning()->title('هشدار')->body($warning)->persistent()->send();
                        }

                        return $item;
                    })
                    ->successNotificationTitle('خبر به اسلایدر افزوده شد'),
                DeleteBulkAction::make(),
            ])
            ->emptyStateHeading('اسلایدر خالی است');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSliderItems::route('/'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof SliderItem ? ($record->newsWithTrashed?->getTranslation('title', 'fa') ?? 'اسلاید') : 'اسلاید';
    }

    /**
     * نتیجه جستجوی خبرهای قابل افزودن (شناسه => تیتر).
     *
     * @return array<int, string>
     */
    private static function searchEligibleNews(string $search): array
    {
        return self::whereTitleLike(app(SliderService::class)->eligibleNews(), $search)
            ->orderByDesc('published_at')
            ->limit(self::SEARCH_LIMIT)
            ->get(['id', 'title'])
            ->mapWithKeys(fn (News $news): array => [(int) $news->getKey() => $news->getTranslation('title', 'fa')])
            ->all();
    }

    /**
     * شرط جستجوی تیتر فارسی یا انگلیسی خبر؛ نویسه‌های خاص LIKE خنثی می‌شوند و طول عبارت محدود است.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    private static function whereTitleLike(Builder $query, string $search): Builder
    {
        $term = '%'.addcslashes(mb_substr(trim($search), 0, 80), '%_\\').'%';

        return $query->where(fn (Builder $inner) => $inner
            ->whereRaw("json_unquote(json_extract(`title`, '$.fa')) collate utf8mb4_unicode_ci like ?", [$term])
            ->orWhereRaw("json_unquote(json_extract(`title`, '$.en')) collate utf8mb4_unicode_ci like ?", [$term]));
    }

    private static function stateLabel(SliderItem $item): string
    {
        if ($item->isExpired()) {
            return 'منقضی';
        }

        $news = $item->newsWithTrashed;
        $isLive = $news !== null
            && ! $news->trashed()
            && $news->status === NewsStatus::Published
            && $news->published_at !== null
            && ! $news->published_at->isFuture()
            && $news->featured_media_id !== null;

        return $isLive ? 'فعال' : 'خبر منتشر نیست';
    }

    private static function parseDate(mixed $value): ?Carbon
    {
        return filled($value) ? Carbon::parse((string) $value) : null;
    }

    private static function userCan(string $ability): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability, SliderItem::class);
    }
}
