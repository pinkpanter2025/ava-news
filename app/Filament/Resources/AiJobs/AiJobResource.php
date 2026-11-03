<?php

namespace App\Filament\Resources\AiJobs;

use App\Enums\AiJobStatus;
use App\Enums\AiJobType;
use App\Filament\Resources\AiJobs\Pages\ListAiJobs;
use App\Models\AiJob;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * فهرست کارهای هوش مصنوعی با هزینه و خطا؛ فقط مشاهده و فقط مدیر کل (AiJobPolicy).
 * متن خطا از ارائه‌دهنده می‌آید: TextColumn آن را escape می‌کند.
 */
class AiJobResource extends Resource
{
    protected static ?string $model = AiJob::class;

    protected static ?string $slug = 'ai-jobs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'کارهای هوش مصنوعی';

    protected static ?string $modelLabel = 'کار هوش مصنوعی';

    protected static ?string $pluralModelLabel = 'کارهای هوش مصنوعی';

    public static function canCreate(): bool
    {
        return false;
    }

    // فقط مشاهده. چرا صریح در Resource: Gate::before مدیر کل را برای هر ability مجاز می‌کند و policy آن را نمی‌بندد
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

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('id')->label('شناسه')->state(fn (AiJob $record): string => PersianFormat::number($record->id)),
                TextColumn::make('type')->label('نوع')->badge()->formatStateUsing(fn (AiJobType $state): string => $state->label()),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (AiJobStatus $state): string => $state->label())
                    ->color(fn (AiJobStatus $state): string => $state->color()),
                TextColumn::make('cost')
                    ->label('هزینه (دلار)')
                    ->state(fn (AiJob $record): string => '$'.number_format((float) $record->cost, 6)),
                TextColumn::make('tokens')
                    ->label('توکن (ورودی / خروجی)')
                    ->state(fn (AiJob $record): string => PersianFormat::number($record->tokens_in).' / '.PersianFormat::number($record->tokens_out)),
                TextColumn::make('error')->label('خطا')->limit(70)->placeholder('—')->color('danger'),
                TextColumn::make('created_at')
                    ->label('زمان')
                    ->state(fn (AiJob $record): string => PersianFormat::dateTime($record->created_at)),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('وضعیت')
                    ->options(fn (): array => collect(AiJobStatus::cases())->mapWithKeys(fn (AiJobStatus $status): array => [$status->value => $status->label()])->all()),
                SelectFilter::make('type')
                    ->label('نوع')
                    ->options(fn (): array => collect(AiJobType::cases())->mapWithKeys(fn (AiJobType $type): array => [$type->value => $type->label()])->all()),
            ])
            ->emptyStateHeading('هنوز کاری اجرا نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAiJobs::route('/'),
        ];
    }
}
