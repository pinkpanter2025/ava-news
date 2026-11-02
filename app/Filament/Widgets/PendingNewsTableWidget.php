<?php

namespace App\Filament\Widgets;

use App\Enums\NewsStatus;
use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Models\News;
use App\Services\Dashboard\DashboardStats;
use App\Support\PersianFormat;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** ۵ خبر آخر منتظر تأیید (خبرنگار فقط خبرهای خودش را می‌بیند) */
class PendingNewsTableWidget extends TableWidget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 4;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return static::audience()->userId !== null;
    }

    public function table(Table $table): Table
    {
        $audience = static::audience();
        $ids = app(DashboardStats::class)->pendingNewsIds($audience);

        return $table
            ->heading('آخرین خبرهای منتظر تأیید')
            // شناسه‌ها از کش می‌آیند؛ شرط وضعیت/نویسنده دوباره اعمال می‌شود تا خبر تأییدشده یا متعلق به دیگری نمایش داده نشود
            ->query(fn (): Builder => News::query()
                ->select(['id', 'title', 'author_id', 'category_id', 'status', 'created_at'])
                ->with(['author:id,name', 'category:id,name'])
                ->whereIn('id', $ids)
                ->where('status', NewsStatus::Pending)
                ->when($audience->authorId() !== null, fn (Builder $query) => $query->where('author_id', $audience->authorId()))
                ->latest()
                ->latest('id'))
            ->columns([
                TextColumn::make('title')
                    ->label('عنوان')
                    ->state(fn (News $record): string => $record->getTranslation('title', 'fa'))
                    ->limit(60),
                TextColumn::make('author.name')->label('نویسنده')->placeholder('نامشخص'),
                TextColumn::make('category')
                    ->label('دسته')
                    ->state(fn (News $record): ?string => $record->category?->getTranslation('name', 'fa')),
                TextColumn::make('created_at')
                    ->label('تاریخ')
                    ->state(fn (News $record): string => PersianFormat::dateTime($record->created_at)),
            ])
            ->paginated(false)
            ->emptyStateHeading('داده‌ای ثبت نشده');
    }
}
