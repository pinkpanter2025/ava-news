<?php

namespace App\Filament\Resources\Media;

use App\Filament\Resources\Media\Pages\ManageMedia;
use App\Models\Media;
use App\Models\News;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\AdminActionException;
use App\Services\Media\MediaLibrary;
use App\Services\Media\MediaUsageSync;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * کتابخانه رسانه (شبکه تصاویر کوچک).
 * خبرنگار فقط رسانه‌های خودش را می‌بیند (scope Media::visibleTo در کوئری + MediaPolicy)؛ دبیر به بالا همه را.
 * حذف رسانه فقط رکورد را برمی‌دارد و فایل هرگز از storage پاک نمی‌شود؛ تصویر در حال استفاده اصلاً حذف نمی‌شود.
 */
class MediaResource extends Resource
{
    protected static ?string $model = Media::class;

    protected static ?string $slug = 'media';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 7;

    protected static ?string $modelLabel = 'تصویر';

    protected static ?string $pluralModelLabel = 'رسانه‌ها';

    protected static ?string $navigationLabel = 'رسانه‌ها';

    /** سقف خبرهای فهرست‌شده در پنجره «استفاده در خبرها» */
    private const USAGE_LIMIT = 20;

    /**
     * رسانه‌های قابل دیدن کاربر فعلی. چرا در کوئری: فهرست، جستجو، عملیات گروهی و باز کردن مستقیم، همه از همین می‌گذرند.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = Filament::auth()->user();

        return $user instanceof User ? $query->scopes(['visibleTo' => [$user]]) : $query->whereRaw('1 = 0');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('alt.fa')
                ->label('متن جایگزین (فارسی)')
                ->maxLength(255),
            TextInput::make('alt.en')
                ->label('متن جایگزین (انگلیسی)')
                ->maxLength(255)
                ->extraInputAttributes(['dir' => 'ltr']),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                // ستون‌های سبک + شمارش خبرهای استفاده‌کننده و آپلودکننده، همه یک‌جا (بدون N+1)
                ->select(['media.id', 'media.path', 'media.disk', 'media.mime', 'media.size', 'media.width', 'media.height', 'media.alt', 'media.sizes', 'media.uploaded_by', 'media.created_at'])
                // تصویر اصلی (ستون خبر) و تصویر داخل متن (جدول media_news) هر دو با شمارش؛ بدون N+1
                ->withCount([
                    'featuredInNews',
                    'usedInNews as body_in_news_count' => fn ($news) => $news->whereIn('media_news.usage', [MediaUsageSync::USAGE_BODY, MediaUsageSync::USAGE_BOTH]),
                ])
                ->with('uploader:id,name'))
            ->defaultSort('id', 'desc')
            ->paginated([12, 24, 48])
            ->defaultPaginationPageOption(24)
            ->contentGrid(['default' => 2, 'md' => 3, 'xl' => 5])
            ->columns([
                Stack::make([
                    ImageColumn::make('thumb')
                        ->state(fn (Media $record): string => $record->pathForSize('thumb'))
                        ->disk('public')
                        ->imageHeight(140)
                        ->extraImgAttributes(['class' => 'w-full rounded object-cover']),
                    TextColumn::make('alt')
                        ->state(fn (Media $record): string => $record->getTranslation('alt', 'fa', false) ?: 'بدون متن جایگزین')
                        ->limit(40)
                        ->weight('medium')
                        // جستجو در متن جایگزین (فارسی/انگلیسی)، نام فایل و تیتر خبرهایی که این تصویر را دارند
                        ->searchable(query: fn (Builder $query, string $search): Builder => self::applySearch($query, $search)),
                    TextColumn::make('uploader.name')
                        ->placeholder('نامشخص')
                        ->prefix('آپلود: ')
                        ->color('gray')
                        ->size('xs'),
                    TextColumn::make('usage')
                        ->state(fn (Media $record): string => self::usageSummary($record))
                        ->badge()
                        ->color(fn (Media $record): string => self::usageSummary($record) === 'بلااستفاده' ? 'gray' : 'success'),
                ])->space(2),
            ])
            ->filters([
                SelectFilter::make('mime')
                    ->label('نوع فایل')
                    ->options(['image/webp' => 'WebP', 'image/jpeg' => 'JPEG', 'image/png' => 'PNG']),
                SelectFilter::make('uploaded_by')
                    ->label('آپلودکننده')
                    ->relationship('uploader', 'name')
                    ->searchable()
                    ->preload()
                    // خبرنگار فقط رسانه خودش را می‌بیند؛ فیلتر آپلودکننده برایش بی‌معناست
                    ->visible(fn (): bool => self::managesAll()),
            ])
            ->recordActions([
                Action::make('usage')
                    ->label('استفاده در خبرها')
                    ->icon(Heroicon::OutlinedNewspaper)
                    ->color('gray')
                    ->modalHeading('خبرهایی که این تصویر را دارند')
                    ->modalContent(fn (Media $record): HtmlString => self::usageList($record))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('بستن'),
                EditAction::make()
                    ->label('ویرایش متن جایگزین')
                    ->modalHeading('ویرایش متن جایگزین')
                    ->mutateRecordDataUsing(function (array $data, Media $record): array {
                        // attributesToArray فقط ترجمه زبان فعلی را می‌دهد؛ فرم هر دو زبان را لازم دارد
                        $data['alt'] = $record->getTranslations('alt');

                        return $data;
                    })
                    ->using(function (Model $record, array $data, EditAction $action): Model {
                        try {
                            abort_unless($record instanceof Media, 404);

                            return app(MediaLibrary::class)->updateAlt($record, (array) ($data['alt'] ?? []), self::actor());
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return $record;
                        }
                    }),
                DeleteAction::make()
                    ->modalDescription('فقط رکورد از کتابخانه برداشته می‌شود و فایل روی سرور باقی می‌ماند. تصویر در حال استفاده حذف نمی‌شود.')
                    ->using(function (Model $record, DeleteAction $action): bool {
                        try {
                            abort_unless($record instanceof Media, 404);

                            app(MediaLibrary::class)->delete($record, self::actor());
                        } catch (AdminActionException $exception) {
                            // پیام روشن دلیل (در حال استفاده) به‌جای پیام کلی «حذف نشد»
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
            ->emptyStateHeading('هنوز تصویری آپلود نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageMedia::route('/'),
        ];
    }

    /** آپلود از دکمه بالای صفحه (چندتایی) است، نه فرم ساخت استاندارد */
    public static function canCreate(): bool
    {
        return false;
    }

    /** آیا کاربر فعلی اجازه آپلود دارد؟ (دکمه آپلود صفحه) */
    public static function canUpload(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('create', Media::class);
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof Media ? basename($record->path) : 'تصویر';
    }

    /**
     * جستجو در alt (هر دو زبان)، نام فایل و تیتر خبرِ دارای این تصویر.
     * % و _ در متن جستجو به‌عنوان الگو تعبیر نمی‌شوند.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    private static function applySearch(Builder $query, string $search): Builder
    {
        $term = '%'.addcslashes($search, '%_\\').'%';

        return $query->where(fn (Builder $inner) => $inner
            ->whereRaw("json_unquote(json_extract(`media`.`alt`, '$.fa')) collate utf8mb4_unicode_ci like ?", [$term])
            ->orWhereRaw("json_unquote(json_extract(`media`.`alt`, '$.en')) collate utf8mb4_unicode_ci like ?", [$term])
            ->orWhere('media.path', 'like', $term)
            ->orWhereHas('usedInNews', fn (Builder $news) => $news
                ->where(fn (Builder $title) => $title
                    ->whereRaw("json_unquote(json_extract(`title`, '$.fa')) collate utf8mb4_unicode_ci like ?", [$term])
                    ->orWhereRaw("json_unquote(json_extract(`title`, '$.en')) collate utf8mb4_unicode_ci like ?", [$term]))));
    }

    /** خلاصه‌ی استفاده برای نشان کارت: «تصویر اصلی n خبر»، «داخل متن m خبر» یا «بلااستفاده» */
    private static function usageSummary(Media $record): string
    {
        $featured = (int) $record->getAttribute('featured_in_news_count');
        $inBody = (int) $record->getAttribute('body_in_news_count');

        $parts = [];
        if ($featured > 0) {
            $parts[] = 'تصویر اصلی '.PersianFormat::number($featured).' خبر';
        }
        if ($inBody > 0) {
            $parts[] = 'داخل متن '.PersianFormat::number($inBody).' خبر';
        }

        return $parts === [] ? 'بلااستفاده' : implode('، ', $parts);
    }

    /**
     * فهرست خبرهای استفاده‌کننده (تصویر اصلی یا داخل متن؛ فقط تیتر و وضعیت، با سقف تا صفحه سنگین نشود).
     * تصویر اصلی از ستون خود خبر و تصویر داخل متن از جدول media_news خوانده می‌شود.
     */
    public static function usageList(Media $media): HtmlString
    {
        $items = News::query()
            ->withTrashed()
            ->where(fn (Builder $query) => $query
                ->where('featured_media_id', $media->getKey())
                ->orWhereIn('id', DB::table('media_news')->where('media_id', $media->getKey())->select('news_id')))
            ->orderByDesc('id')
            ->limit(self::USAGE_LIMIT + 1)
            ->get(['id', 'title', 'status', 'featured_media_id', 'deleted_at']);

        if ($items->isEmpty()) {
            return new HtmlString('<p>این تصویر تصویر اصلی یا بخشی از متن هیچ خبری نیست.</p>');
        }

        $bodyNewsIds = DB::table('media_news')
            ->where('media_id', $media->getKey())
            ->whereIn('usage', [MediaUsageSync::USAGE_BODY, MediaUsageSync::USAGE_BOTH])
            ->pluck('news_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $lines = $items->take(self::USAGE_LIMIT)->map(function (News $news) use ($media, $bodyNewsIds): string {
            $kinds = array_filter([
                $news->featured_media_id === $media->getKey() ? 'تصویر اصلی' : null,
                in_array($news->getKey(), $bodyNewsIds, true) ? 'داخل متن' : null,
            ]);

            return '<li>'.e($news->getTranslation('title', 'fa'))
                .' <span class="text-sm opacity-70">('.e($news->trashed() ? 'حذف‌شده' : $news->status->label()).' - '.e(implode('، ', $kinds)).')</span></li>';
        });

        $more = $items->count() > self::USAGE_LIMIT ? '<p>و خبرهای دیگر...</p>' : '';

        return new HtmlString('<ul class="list-disc ps-5 space-y-1">'.$lines->implode('').'</ul>'.$more);
    }

    /** حذف گروهی با گزارش دلیل هر تصویر ردشده */
    private static function bulkDeleteAction(): BulkAction
    {
        return BulkAction::make('delete')
            ->label('حذف انتخاب‌شده‌ها')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('فقط رکورد برداشته می‌شود و فایل‌ها روی سرور می‌مانند. تصویر در حال استفاده حذف نمی‌شود و دلیلش گزارش می‌شود.')
            ->visible(fn (): bool => self::userCan('deleteAny'))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                abort_unless(self::userCan('deleteAny'), 403);

                /** @var Collection<int, Media> $records */
                $result = app(MediaLibrary::class)->deleteMany($records, self::actor());

                $failed = count($result['failed']);
                $notification = Notification::make()
                    ->title(PersianFormat::number($result['deleted']).' تصویر حذف شد'.($failed > 0 ? ' و '.PersianFormat::number($failed).' تصویر حذف نشد' : ''))
                    ->color($failed === 0 ? 'success' : ($result['deleted'] === 0 ? 'danger' : 'warning'));

                if ($failed > 0) {
                    $notification->body(implode("\n", array_map(
                        fn (array $failure): string => $failure['name'].': '.$failure['reason'],
                        array_slice($result['failed'], 0, 8),
                    )));
                }

                $notification->send();
            });
    }

    private static function managesAll(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && NewsPolicy::managesAll($user);
    }

    private static function userCan(string $ability): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability, Media::class);
    }

    private static function actor(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
