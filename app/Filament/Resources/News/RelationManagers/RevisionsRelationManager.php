<?php

namespace App\Filament\Resources\News\RelationManagers;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Models\Revision;
use App\Models\User;
use App\Support\Admin\RevisionPresenter;
use App\Support\PersianFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** تاریخچه نسخه‌های خبر در صفحه ویرایش (فقط‌خواندنی) */
class RevisionsRelationManager extends RelationManager
{
    protected static string $relationship = 'revisions';

    protected static ?string $title = 'تاریخچه نسخه‌ها';

    /** تاریخچه فقط خوانده می‌شود؛ هیچ نسخه‌ای دستی ساخته یا حذف نمی‌شود */
    public function isReadOnly(): bool
    {
        return true;
    }

    /** هر کس خبر را می‌بیند (خبرنگار: فقط خبر خودش) تاریخچه‌اش را هم می‌بیند */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Filament::auth()->user();

        return $ownerRecord instanceof News && $user instanceof User && $user->can('view', $ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user:id,name'))
            ->defaultSort('id', 'desc')
            ->paginated([10, 25])
            ->columns([
                TextColumn::make('created_at')
                    ->label('تاریخ')
                    ->state(fn (Revision $record): string => PersianFormat::dateTime($record->created_at)),
                TextColumn::make('user.name')
                    ->label('کاربر')
                    ->placeholder('سیستم'),
                TextColumn::make('status')
                    ->label('وضعیت در این نسخه')
                    ->badge()
                    ->state(fn (Revision $record): ?string => NewsStatus::tryFrom((string) ($record->data['status'] ?? ''))?->label())
                    ->color(fn (Revision $record): string => NewsStatus::tryFrom((string) ($record->data['status'] ?? ''))?->color() ?? 'gray'),
                TextColumn::make('changes')
                    ->label('تغییرات')
                    ->state(fn (Revision $record): string => RevisionPresenter::changeSummary($record))
                    ->wrap(),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('مشاهده')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(fn (Revision $record): string => 'نسخه '.PersianFormat::dateTime($record->created_at))
                    ->modalContent(fn (Revision $record): View => view('filament.admin.news.revision', [
                        'rows' => RevisionPresenter::rows($record),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('بستن')
                    ->modalWidth('5xl'),
            ]);
    }
}
