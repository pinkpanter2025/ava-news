<?php

namespace App\Filament\Resources\RssItems;

use App\Enums\RssItemStatus;
use App\Filament\Resources\RssItems\Pages\ListRssItems;
use App\Models\RssFeed;
use App\Models\RssItem;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * خبرهای خام دریافتی از RSS؛ فقط مشاهده (سردبیر و مدیر کل).
 * متن و عنوان از بیرون می‌آید: همه‌جا escape می‌شود و متن در مودال فقط به‌صورت متن ساده و کوتاه نشان داده می‌شود.
 */
class RssItemResource extends Resource
{
    protected static ?string $model = RssItem::class;

    protected static ?string $slug = 'rss-items';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'خبرهای خام RSS';

    protected static ?string $modelLabel = 'خبر خام';

    protected static ?string $pluralModelLabel = 'خبرهای خام RSS';

    /** سقف نویسه‌ی متن خام در مودال */
    private const BODY_PREVIEW_LENGTH = 3000;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('original_title')->label('عنوان اصلی'),
            TextEntry::make('feed_title')
                ->label('فید')
                ->state(fn (RssItem $record): string => $record->feed->title),
            // آدرس بیرونی فقط متن است (لینک زنده نیست) تا ناخواسته به آدرس مخرب نرود
            TextEntry::make('original_url')->label('آدرس اصلی')->placeholder('—')->extraAttributes(['dir' => 'ltr']),
            TextEntry::make('original_body')
                ->label('متن خام')
                ->placeholder('—')
                ->formatStateUsing(fn (?string $state): string => Str::limit(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $state)))), self::BODY_PREVIEW_LENGTH))
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // متن خام سنگین در فهرست خوانده نمی‌شود
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->select(['id', 'rss_feed_id', 'original_title', 'original_url', 'status', 'created_at'])
                ->with('feed:id,title'))
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('original_title')->label('عنوان')->limit(70)->wrap()->searchable(),
                TextColumn::make('feed.title')->label('فید')->placeholder('—'),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (RssItemStatus $state): string => $state->label())
                    ->color(fn (RssItemStatus $state): string => $state->color()),
                TextColumn::make('created_at')
                    ->label('زمان دریافت')
                    ->state(fn (RssItem $record): string => PersianFormat::dateTime($record->created_at)),
            ])
            ->filters([
                SelectFilter::make('rss_feed_id')
                    ->label('فید')
                    ->options(fn (): array => RssFeed::query()->orderBy('title')->pluck('title', 'id')->all()),
                SelectFilter::make('status')
                    ->label('وضعیت')
                    ->options(fn (): array => collect(RssItemStatus::cases())->mapWithKeys(fn (RssItemStatus $status): array => [$status->value => $status->label()])->all()),
            ])
            ->recordActions([
                ViewAction::make()->label('مشاهده')->modalHeading('خبر خام'),
            ])
            ->emptyStateHeading('هنوز خبری از RSS دریافت نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRssItems::route('/'),
        ];
    }
}
