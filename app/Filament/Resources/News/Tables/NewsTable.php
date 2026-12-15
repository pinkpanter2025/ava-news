<?php

namespace App\Filament\Resources\News\Tables;

use App\Enums\NewsStatus;
use App\Enums\NewsType;
use App\Filament\Resources\News\Actions\NewsWorkflowActions;
use App\Filament\Resources\News\NewsResource;
use App\Models\ImportMapEntry;
use App\Models\News;
use App\Models\RssFeed;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\News\CategoryOptions;
use App\Support\NewsSource;
use App\Support\PersianFormat;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** فهرست اخبار پنل (مشترک بین فهرست اصلی و صف تأیید) */
class NewsTable
{
    /**
     * ستون‌های سبک فهرست؛ متن خبر (body) و فیلدهای سئو عمداً خوانده نمی‌شوند چون در هر ردیف حجیم‌اند.
     *
     * @var list<string>
     */
    public const LIST_COLUMNS = [
        'id', 'title', 'type', 'status', 'reject_reason', 'is_breaking', 'breaking_until', 'category_id', 'author_id',
        'featured_media_id', 'published_at', 'views_count', 'is_auto_generated', 'is_raw_source', 'rss_item_id', 'news_import_id', 'created_at', 'updated_at', 'deleted_at',
    ];

    /** تعداد ردیف پیش‌فرض هر صفحه */
    private const PAGE_SIZE = 25;

    public static function configure(Table $table): Table
    {
        return self::applyCommon($table)
            ->filters(self::filters())
            ->recordActions([
                EditAction::make()->iconButton()->tooltip('ویرایش خبر')
                    ->url(fn (News $record): string => NewsResource::getUrl('edit', ['record' => $record])),
                ActionGroup::make([
                    NewsWorkflowActions::submit(),
                    NewsWorkflowActions::publish(),
                    NewsWorkflowActions::schedule(),
                    NewsWorkflowActions::reject(),
                    DeleteAction::make(),
                    RestoreAction::make(),
                    ForceDeleteAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    NewsWorkflowActions::bulkPublish(),
                    NewsWorkflowActions::bulkReject(),
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * ستون‌ها، مرتب‌سازی، صفحه‌بندی و بارگذاری رابطه‌ها که صف تأیید هم استفاده می‌کند.
     * رابطه‌ها یک‌جا eager load می‌شوند تا هر ردیف کوئری جدا نزند (N+1).
     */
    public static function applyCommon(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->select(self::LIST_COLUMNS)
                // منبع خبر (دسته‌ی بکاپ، نام فید RSS): زیرکوئری‌های ایندکس‌دار، بدون N+1
                ->addSelect(NewsSource::selects())
                ->with(['category:id,name,parent_id', 'author:id,name', 'featuredMedia:id,path,disk,sizes']))
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(self::PAGE_SIZE)
            ->recordUrl(fn (News $record): ?string => self::canEditRecord($record) ? NewsResource::getUrl('edit', ['record' => $record]) : null)
            ->columns(self::listingColumns())
            ->emptyStateHeading('خبری یافت نشد');
    }

    /**
     * ستون‌های فرعی از ابتدا پنهان‌اند تا جدول در عرض صفحه جا شود؛ مدیر همچنان می‌تواند آن‌ها را از انتخاب ستون فعال کند.
     *
     * @return list<mixed>
     */
    private static function listingColumns(): array
    {
        $hiddenByDefault = ['raw_source', 'source', 'category', 'author.name', 'is_breaking', 'views_count', 'reject_reason'];
        $columns = self::columns();

        foreach ($columns as $column) {
            $name = $column->getName();

            if ($name === 'title') {
                // اطلاعات تکمیلی زیر تیتر می‌آید تا برای دیدن آن‌ها ستون پهن جدا لازم نباشد
                $column->limit(90)->description(function (News $record): string {
                    $details = [
                        $record->category?->getTranslation('name', 'fa'),
                        NewsSource::of($record) !== NewsSource::MANUAL ? NewsSource::label($record) : null,
                        $record->is_auto_generated ? 'تولید خودکار' : null,
                        $record->is_raw_source ? 'متن خام منبع – نیاز به بازنویسی' : null,
                        $record->status === NewsStatus::Rejected ? $record->reject_reason : null,
                    ];

                    return implode(' · ', array_filter($details));
                });
            }

            if (in_array($name, $hiddenByDefault, true)) {
                $column->toggleable(isToggledHiddenByDefault: true);
            }
        }

        return $columns;
    }

    /** @return list<mixed> */
    public static function columns(): array
    {
        return [
            ImageColumn::make('thumb')
                ->label('تصویر')
                ->state(fn (News $record): ?string => $record->featuredMedia?->pathForSize('thumb'))
                ->disk('public')
                ->imageHeight(44)
                ->defaultImageUrl(null),
            TextColumn::make('title')
                ->label('تیتر')
                ->state(fn (News $record): string => $record->getTranslation('title', 'fa'))
                ->limit(70)
                ->wrap()
                ->searchable(query: function (Builder $query, string $search): Builder {
                    // % و _ در متن جستجو نباید به‌عنوان الگو تعبیر شوند
                    $term = '%'.addcslashes($search, '%_\\').'%';

                    // مقدار json_unquote در MySQL به‌صورت پیش‌فرض باینری (حساس به بزرگی حروف) مقایسه می‌شود؛
                    // collate باعث می‌شود جستجوی انگلیسی به بزرگی و کوچکی حروف حساس نباشد
                    return $query->where(fn (Builder $inner) => $inner
                        ->whereRaw("json_unquote(json_extract(`title`, '$.fa')) collate utf8mb4_unicode_ci like ?", [$term])
                        ->orWhereRaw("json_unquote(json_extract(`title`, '$.en')) collate utf8mb4_unicode_ci like ?", [$term]));
                }),
            // نشان قرمز: خبر RSS که فقط متن اصلی منبع را دارد و تا بازنویسی قفل انتشار است
            TextColumn::make('raw_source')
                ->label('وضعیت متن')
                ->badge()
                ->color('danger')
                ->icon(Heroicon::OutlinedLockClosed)
                ->state(fn (News $record): ?string => $record->is_raw_source ? 'متن خام منبع – نیاز به بازنویسی' : null)
                ->placeholder('—'),
            TextColumn::make('source')
                ->label('منبع')
                ->badge()
                ->state(fn (News $record): ?string => NewsSource::of($record) === NewsSource::MANUAL ? null : NewsSource::label($record))
                ->color(fn (News $record): string => NewsSource::of($record) === NewsSource::RSS ? 'warning' : 'gray')
                ->placeholder('دستی'),
            TextColumn::make('category')
                ->label('دسته')
                ->state(fn (News $record): ?string => $record->category?->getTranslation('name', 'fa')),
            TextColumn::make('author.name')
                ->label('نویسنده')
                ->placeholder('نامشخص'),
            TextColumn::make('status')
                ->label('وضعیت')
                ->badge()
                ->formatStateUsing(fn (NewsStatus $state): string => $state->label())
                ->color(fn (NewsStatus $state): string => $state->color()),
            TextColumn::make('is_breaking')
                ->label('فوری')
                ->badge()
                ->color('danger')
                ->icon(fn (News $record) => $record->is_breaking ? Heroicon::Bolt : null)
                ->state(fn (News $record): ?string => $record->is_breaking ? 'فوری' : null)
                ->placeholder('—'),
            TextColumn::make('published_at')
                ->label('تاریخ')
                ->state(fn (News $record): string => PersianFormat::dateTime($record->published_at ?? $record->created_at))
                ->description(fn (News $record): string => $record->published_at !== null ? 'انتشار' : 'ایجاد')
                // خبر منتشرنشده با تاریخ ایجاد مرتب می‌شود تا ستون خالی نماند
                ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw('COALESCE(published_at, created_at) '.($direction === 'asc' ? 'asc' : 'desc'))),
            TextColumn::make('views_count')
                ->label('بازدید')
                ->state(fn (News $record): string => PersianFormat::number($record->views_count))
                ->sortable(),
            TextColumn::make('reject_reason')
                ->label('دلیل رد')
                // دلیل فقط برای خبر ردشده معنا دارد و خبرنگار همین‌جا آن را می‌بیند
                ->state(fn (News $record): ?string => $record->status === NewsStatus::Rejected ? $record->reject_reason : null)
                ->limit(60)
                ->tooltip(fn (News $record): ?string => $record->status === NewsStatus::Rejected ? $record->reject_reason : null)
                ->wrap()
                ->placeholder('—'),
        ];
    }

    /** @return list<BaseFilter> */
    public static function filters(): array
    {
        return [
            SelectFilter::make('status')
                ->label('وضعیت')
                ->options(NewsStatus::options()),
            SelectFilter::make('category_id')
                ->label('دسته')
                ->options(fn (): array => app(CategoryOptions::class)->forSelect())
                ->searchable(),
            SelectFilter::make('author_id')
                ->label('نویسنده')
                ->options(fn (): array => User::query()->role(self::staffRoles())->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                // خبرنگار فقط خبرهای خودش را می‌بیند؛ فیلتر نویسنده برایش بی‌معناست
                ->visible(fn (): bool => self::managesAll()),
            SelectFilter::make('type')
                ->label('نوع')
                ->options(NewsType::options()),
            TernaryFilter::make('is_breaking')
                ->label('خبر فوری')
                ->placeholder('همه')
                ->trueLabel('فقط فوری')
                ->falseLabel('غیر فوری'),
            Filter::make('raw_source')
                ->label('متن خام منبع – نیاز به بازنویسی')
                ->toggle()
                ->query(fn (Builder $query): Builder => $query->where('news.is_raw_source', true)),
            Filter::make('source')
                ->label('منبع خبر')
                ->schema([
                    Select::make('type')->label('منبع خبر')->options(NewsSource::options())->placeholder('همه')->live(),
                    Select::make('feed')->label('فید RSS')->options(fn (): array => RssFeed::query()->orderBy('title')->pluck('title', 'id')->all())->placeholder('همه‌ی فیدها')->searchable()
                        ->visible(fn (Get $get): bool => $get('type') === NewsSource::RSS),
                ])
                ->query(fn (Builder $query, array $data): Builder => NewsSource::filter($query, filled($data['type'] ?? null) ? (string) $data['type'] : null, filled($data['feed'] ?? null) ? (int) $data['feed'] : null))
                ->indicateUsing(function (array $data): array {
                    if (! filled($data['type'] ?? null)) {
                        return [];
                    }
                    $feed = filled($data['feed'] ?? null) ? RssFeed::query()->whereKey((int) $data['feed'])->value('title') : null;

                    return ['منبع: '.(NewsSource::options()[$data['type']] ?? '').($feed ? ' · '.$feed : '')];
                }),
            // لینک «کارهای من» در داشبورد: خبرهای منتشرنشده‌ای که هنوز تصویر اصلی ندارند
            Filter::make('imported')
                ->label('واردشده از بکاپ')
                ->toggle()
                ->query(fn (Builder $query): Builder => $query->whereIn('news.id', ImportMapEntry::query()->select('target_id')->where('entity', 'news'))),
            // خبر بدون عکس شاخص در هر وضعیتی، یا عکسی که رکوردش گم است یا حجم/ابعادش صفر است (خراب)
            Filter::make('image_problem')
                ->label('بدون عکس / عکس خراب')
                ->toggle()
                ->query(fn (Builder $query): Builder => $query->where(fn (Builder $inner) => $inner
                    ->whereNull('news.featured_media_id')
                    ->orWhereDoesntHave('featuredMedia', fn (Builder $media) => $media->where('size', '>', 0)->where('width', '>', 0)->where('height', '>', 0)))),
            Filter::make('needs_image')
                ->label('نیاز به آپلود تصویر')
                ->toggle()
                ->query(fn (Builder $query): Builder => $query
                    ->whereNull('featured_media_id')
                    ->whereIn('status', [NewsStatus::Draft, NewsStatus::Pending, NewsStatus::Scheduled, NewsStatus::Rejected])),
            TernaryFilter::make('is_featured')
                ->label('گزیده')
                ->placeholder('همه')
                ->trueLabel('فقط گزیده')
                ->falseLabel('غیر گزیده'),
            Filter::make('date_range')
                ->label('بازه تاریخ')
                ->schema([
                    DatePicker::make('from')->label('از تاریخ')->jalali(),
                    DatePicker::make('until')->label('تا تاریخ')->jalali(),
                ])
                ->query(function (Builder $query, array $data): Builder {
                    $from = filled($data['from'] ?? null) ? Carbon::parse((string) $data['from'])->startOfDay() : null;
                    $until = filled($data['until'] ?? null) ? Carbon::parse((string) $data['until'])->endOfDay() : null;

                    // تاریخ انتشار؛ خبر منتشرنشده با تاریخ ایجاد بررسی می‌شود (هر دو شرط از ایندکس/ستون ساده استفاده می‌کنند)
                    return $query->where(fn (Builder $inner) => $inner
                        ->where(fn (Builder $published) => $published
                            ->whereNotNull('published_at')
                            ->when($from, fn (Builder $q) => $q->where('published_at', '>=', $from))
                            ->when($until, fn (Builder $q) => $q->where('published_at', '<=', $until)))
                        ->orWhere(fn (Builder $unpublished) => $unpublished
                            ->whereNull('published_at')
                            ->when($from, fn (Builder $q) => $q->where('created_at', '>=', $from))
                            ->when($until, fn (Builder $q) => $q->where('created_at', '<=', $until))));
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
            TrashedFilter::make()
                ->label('سطل بازیافت')
                ->visible(fn (): bool => self::canSeeTrash()),
        ];
    }

    private static function canEditRecord(News $record): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('update', $record);
    }

    private static function managesAll(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && NewsPolicy::managesAll($user);
    }

    private static function canSeeTrash(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('news.restore');
    }

    /** @return list<string> */
    private static function staffRoles(): array
    {
        /** @var list<string> */
        return config('admin.staff_roles', []);
    }
}
