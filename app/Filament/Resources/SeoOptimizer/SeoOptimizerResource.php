<?php

namespace App\Filament\Resources\SeoOptimizer;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\NewsResource;
use App\Filament\Resources\SeoOptimizer\Pages\ListSeoOptimizer;
use App\Models\News;
use App\Models\User;
use App\Services\Seo\SeoAnalyzer;
use App\Services\Seo\SeoReport;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * بهینه‌ساز سئو (دبیر به بالا): فهرست خبرهای منتشرشده با امتیاز و ایرادها.
 *
 * امتیاز و ایرادها از ستون‌های ذخیره‌شده (seo_score، seo_issues) خوانده می‌شوند که هنگام ذخیره‌ی خبر با SeoAnalyzer ساخته شده؛
 * پس فهرست هیچ تحلیل سنگینی روی متن خبر نمی‌کند. فقط مشاهده و لینک به ویرایش خبر.
 */
class SeoOptimizerResource extends Resource
{
    protected static ?string $model = News::class;

    protected static ?string $slug = 'seo-optimizer';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlassCircle;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 8;

    protected static ?string $navigationLabel = 'بهینه‌ساز سئو';

    protected static ?string $modelLabel = 'خبر';

    protected static ?string $pluralModelLabel = 'بهینه‌ساز سئو';

    /** ستون‌های سبک؛ متن خبر خوانده نمی‌شود */
    private const LIST_COLUMNS = ['id', 'title', 'status', 'published_at', 'seo_score', 'seo_issues', 'deleted_at'];

    private const SCORE_NONE = 'none';

    private const SCORE_WEAK = 'weak';

    private const SCORE_AVERAGE = 'average';

    private const SCORE_GOOD = 'good';

    /** فقط دارندگان seo.view؛ بررسی روی کلاس Resource تا آدرس مستقیم هم ۴۰۳ بدهد */
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('seo.view');
    }

    public static function canCreate(): bool
    {
        return false;
    }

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

    /** فقط خبرهای منتشرشده (حذف‌شده‌ها از scope پیش‌فرض بیرون‌اند) */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('status', NewsStatus::Published)->select(self::LIST_COLUMNS);
    }

    public static function table(Table $table): Table
    {
        return $table
            // بدترین امتیاز اول؛ خبر بدون امتیاز (NULL) در MySQL اول می‌آید و دبیر را به «محاسبه دوباره» می‌رساند
            ->defaultSort('seo_score')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('title')
                    ->label('تیتر')
                    ->state(fn (News $record): string => $record->getTranslation('title', 'fa'))
                    ->limit(70)
                    ->wrap(),
                TextColumn::make('seo_score')
                    ->label('امتیاز سئو')
                    ->badge()
                    ->sortable()
                    ->state(fn (News $record): string => $record->seo_score === null
                        ? 'محاسبه نشده'
                        : PersianFormat::number($record->seo_score).' — '.(new SeoReport($record->seo_score, []))->label())
                    ->color(fn (News $record): string => match (true) {
                        $record->seo_score === null => 'gray',
                        $record->seo_score >= SeoAnalyzer::GOOD_FROM => 'success',
                        $record->seo_score >= SeoAnalyzer::AVERAGE_FROM => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('issues')
                    ->label('ایرادها')
                    ->state(fn (News $record): string => self::issuesText($record))
                    ->wrap(),
                TextColumn::make('published_at')
                    ->label('تاریخ انتشار')
                    ->state(fn (News $record): string => PersianFormat::date($record->published_at))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('score')
                    ->label('امتیاز')
                    ->options([
                        self::SCORE_WEAK => 'ضعیف (کمتر از '.PersianFormat::number(SeoAnalyzer::AVERAGE_FROM).')',
                        self::SCORE_AVERAGE => 'متوسط ('.PersianFormat::number(SeoAnalyzer::AVERAGE_FROM).' تا '.PersianFormat::number(SeoAnalyzer::GOOD_FROM - 1).')',
                        self::SCORE_GOOD => 'خوب ('.PersianFormat::number(SeoAnalyzer::GOOD_FROM).' به بالا)',
                        self::SCORE_NONE => 'محاسبه نشده',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        self::SCORE_WEAK => $query->where('seo_score', '<', SeoAnalyzer::AVERAGE_FROM),
                        self::SCORE_AVERAGE => $query->whereBetween('seo_score', [SeoAnalyzer::AVERAGE_FROM, SeoAnalyzer::GOOD_FROM - 1]),
                        self::SCORE_GOOD => $query->where('seo_score', '>=', SeoAnalyzer::GOOD_FROM),
                        self::SCORE_NONE => $query->whereNull('seo_score'),
                        default => $query,
                    }),
                SelectFilter::make('issue')
                    ->label('نوع ایراد')
                    ->options(SeoAnalyzer::LABELS)
                    // کلید از فهرست سفید می‌آید؛ مقدار دستکاری‌شده ایراد جدیدی نمی‌سازد
                    ->query(fn (Builder $query, array $data): Builder => isset($data['value'], SeoAnalyzer::LABELS[$data['value']])
                        ? $query->whereJsonContains('seo_issues', $data['value'])
                        : $query),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label('ویرایش خبر')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->color('gray')
                    ->url(fn (News $record): string => NewsResource::getUrl('edit', ['record' => $record]))
                    ->visible(fn (News $record): bool => self::canEditNews($record)),
            ])
            ->emptyStateHeading('هنوز خبر منتشرشده‌ای نیست');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSeoOptimizer::route('/'),
        ];
    }

    /** نام فارسی ایرادهای ذخیره‌شده؛ کلید ناشناخته نادیده گرفته می‌شود */
    private static function issuesText(News $record): string
    {
        if ($record->seo_score === null) {
            return 'برای دیدن ایرادها، امتیازها را دوباره محاسبه کنید.';
        }

        $labels = [];
        foreach ($record->seo_issues ?? [] as $key) {
            if (isset(SeoAnalyzer::LABELS[$key])) {
                $labels[] = SeoAnalyzer::LABELS[$key];
            }
        }

        return $labels === [] ? 'بدون ایراد' : implode('، ', $labels);
    }

    private static function canEditNews(News $record): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('update', $record);
    }
}
