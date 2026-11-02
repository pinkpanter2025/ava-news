<?php

namespace App\Filament\Widgets;

use App\Enums\CommentStatus;
use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Models\Comment;
use App\Services\Dashboard\DashboardStats;
use App\Support\PersianFormat;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * ۵ نظر آخر منتظر تأیید.
 * خبرنگار نظرها را نمی‌بیند (بدون دسترسی comments.view)؛ این ویجت برایش اصلاً رندر نمی‌شود.
 */
class PendingCommentsTableWidget extends TableWidget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 5;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return static::audience()->canSeeComments;
    }

    public function table(Table $table): Table
    {
        $ids = app(DashboardStats::class)->pendingCommentIds();

        return $table
            ->heading('آخرین نظرهای منتظر تأیید')
            ->query(fn (): Builder => Comment::query()
                ->select(['id', 'news_id', 'user_id', 'guest_name', 'body', 'status', 'created_at'])
                ->with([
                    'user:id,name',
                    // خبر حذف‌شده (نرم) هم باید عنوانش دیده شود تا نظر یتیم نشود
                    'news' => fn (Relation $query) => $query->withTrashed()->select(['id', 'title']),
                ])
                ->whereIn('id', $ids)
                ->where('status', CommentStatus::Pending)
                ->latest()
                ->latest('id'))
            ->columns([
                TextColumn::make('body')->label('متن نظر')->limit(80),
                TextColumn::make('news')
                    ->label('خبر')
                    ->state(fn (Comment $record): ?string => $record->news?->getTranslation('title', 'fa'))
                    ->limit(50)
                    ->placeholder('—'),
                TextColumn::make('commenter')
                    ->label('نویسنده نظر')
                    ->state(fn (Comment $record): string => $record->user_id === null ? ($record->guest_name ?: 'مهمان') : $record->user->name),
                TextColumn::make('created_at')
                    ->label('تاریخ')
                    ->state(fn (Comment $record): string => PersianFormat::dateTime($record->created_at)),
            ])
            ->paginated(false)
            ->emptyStateHeading('داده‌ای ثبت نشده');
    }
}
