<?php

namespace App\Filament\Support;

use App\Models\Tag;
use App\Services\Ai\Pipeline\SeoSuggester;
use App\Services\News\TagService;
use App\Support\Slug;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * دکمه‌ی «پیشنهاد سئو» کنار نوار سئوی فرم خبر (دستی و خودکار).
 *
 * هوش مصنوعی فقط پیشنهاد می‌دهد: خبرنگار در پنجره هر مورد را جدا تیک می‌زند و فقط تیک‌خورده‌ها در فرم گذاشته می‌شود؛
 * خود خبر تا «ذخیره» دست نمی‌خورد. هر پیشنهاد هزینه‌ی واقعی دارد، پس سقف روزانه و محدودیت تعداد دارد.
 */
final class SeoSuggestionAction
{
    /** سقف درخواست پیشنهاد هر کاربر در دقیقه (جلوگیری از خرج ناخواسته با کلیک پشت‌سرهم) */
    private const PER_MINUTE = 6;

    private const LABELS = [
        'seo_title' => 'عنوان سئو',
        'seo_description' => 'توضیح سئو',
        'focus_keyword' => 'کلمه کلیدی اصلی',
        'slug' => 'نامک',
        'tags' => 'برچسب‌ها (به برچسب‌های فعلی اضافه می‌شود)',
        'image_alt' => 'متن جایگزین تصویر',
    ];

    /**
     * @param  Closure(Get): array<string, mixed>  $readState  state فرم برای ساخت ورودی پیشنهاد (تیتر، لید، متن، برچسب‌ها)
     * @param  Closure(Get): bool  $canEditAlt  آیا کاربر اجازه‌ی تغییر alt تصویر مشترک را دارد
     */
    public static function make(string $locale, Closure $readState, Closure $canEditAlt): Action
    {
        return Action::make('suggestSeo_'.$locale)
            ->label('پیشنهاد سئو با هوش مصنوعی')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('gray')
            ->modalHeading('پیشنهادهای سئو')
            ->modalDescription('هر مورد را که می‌خواهید در فرم گذاشته شود تیک بزنید. هیچ‌چیز بدون تأیید شما جایگزین نمی‌شود.')
            ->modalSubmitActionLabel('گذاشتن موارد تیک‌خورده در فرم')
            ->mountUsing(function (Schema $schema, Get $get) use ($locale, $readState, $canEditAlt): void {
                $suggestion = self::fetch($locale, $readState($get));
                $current = self::current($get, $locale);
                // تیتر و متن از state فرم می‌آید؛ نامک و alt فقط وقتی پیشنهاد می‌شوند که مجاز به تغییرشان باشد
                if (! $canEditAlt($get)) {
                    $suggestion['image_alt'] = '';
                }
                if ($locale !== 'fa') {
                    // برچسب‌ها مشترک و نام فارسی‌اند؛ پیشنهاد انگلیسی به آن‌ها اضافه نمی‌شود
                    $suggestion['tags'] = [];
                }

                $schema->fill(['suggestion' => $suggestion, 'accept' => self::filledKeys($suggestion), 'current' => $current]);
            })
            ->schema(fn (): array => [
                Hidden::make('suggestion'),
                Hidden::make('current'),
                CheckboxList::make('accept')
                    ->label('موارد پیشنهادی')
                    ->options(fn (Get $get): array => self::options((array) $get('suggestion')))
                    ->descriptions(fn (Get $get): array => self::descriptions((array) $get('suggestion'), (array) $get('current')))
                    ->bulkToggleable(),
            ])
            ->action(function (array $data, Set $set, Get $get) use ($locale, $canEditAlt): void {
                self::apply($data, $locale, $set, $get, $canEditAlt($get));
            });
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{seo_title: string, seo_description: string, focus_keyword: string, slug: string, tags: list<string>, image_alt: string}
     */
    private static function fetch(string $locale, array $state): array
    {
        $user = Filament::auth()->user();
        $key = 'seo-suggest:'.($user?->getAuthIdentifier() ?? 'guest');

        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            self::fail('درخواست‌ها زیاد بود؛ یک دقیقه بعد دوباره امتحان کنید.');
        }
        RateLimiter::hit($key, 60);

        try {
            return app(SeoSuggester::class)->suggest([
                'title' => (string) ($state['title'] ?? ''),
                'lead' => (string) ($state['lead'] ?? ''),
                'body' => (string) ($state['body'] ?? ''),
                'tags' => array_values(array_filter((array) ($state['tag_names'] ?? []), 'is_string')),
            ], $locale);
        } catch (RuntimeException $exception) {
            self::fail($exception->getMessage());
        }
    }

    /** پیام فارسی نشان می‌دهد و پنجره را باز نمی‌کند (Halt در mountUsing جلوی باز شدن را می‌گیرد) */
    private static function fail(string $message): never
    {
        Notification::make()->danger()->title('پیشنهاد سئو انجام نشد')->body($message)->send();
        throw new Halt;
    }

    /**
     * مقدار فعلی فیلدها برای مقایسه در پنجره.
     *
     * @return array<string, string>
     */
    private static function current(Get $get, string $locale): array
    {
        $text = fn (string $field): string => is_string($get("{$field}.{$locale}")) ? (string) $get("{$field}.{$locale}") : '';

        return [
            'seo_title' => $text('seo_title'),
            'seo_description' => $text('seo_description'),
            'focus_keyword' => $text('focus_keyword'),
            'slug' => $text('slug'),
            'image_alt' => $text('featured_alt'),
        ];
    }

    /**
     * @param  array<string, mixed>  $suggestion
     * @return list<string>
     */
    private static function filledKeys(array $suggestion): array
    {
        return array_values(array_filter(array_keys(self::LABELS), fn (string $key): bool => filled($suggestion[$key] ?? null)));
    }

    /**
     * @param  array<string, mixed>  $suggestion
     * @return array<string, string>
     */
    private static function options(array $suggestion): array
    {
        $options = [];
        foreach (self::filledKeys($suggestion) as $key) {
            $value = $suggestion[$key];
            $options[$key] = self::LABELS[$key].': '.(is_array($value) ? implode('، ', $value) : (string) $value);
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $suggestion
     * @param  array<string, mixed>  $current
     * @return array<string, string>
     */
    private static function descriptions(array $suggestion, array $current): array
    {
        $descriptions = [];
        foreach (self::filledKeys($suggestion) as $key) {
            if ($key !== 'tags') {
                $descriptions[$key] = filled($current[$key] ?? null) ? 'مقدار فعلی: '.$current[$key] : 'مقدار فعلی: خالی';
            }
        }

        return $descriptions;
    }

    /**
     * فقط موارد تیک‌خورده در فرم گذاشته می‌شوند.
     *
     * @param  array<string, mixed>  $data
     */
    private static function apply(array $data, string $locale, Set $set, Get $get, bool $canEditAlt): void
    {
        $suggestion = (array) ($data['suggestion'] ?? []);
        $accepted = array_values(array_intersect((array) ($data['accept'] ?? []), array_keys(self::LABELS)));

        foreach ($accepted as $key) {
            $value = $suggestion[$key] ?? null;
            match ($key) {
                'seo_title', 'seo_description', 'focus_keyword' => $set("{$key}.{$locale}", (string) $value),
                'slug' => $set("slug.{$locale}", $locale === 'fa' ? Slug::persian((string) $value) : Slug::english((string) $value)),
                'image_alt' => $canEditAlt ? $set("featured_alt.{$locale}", (string) $value) : null,
                'tags' => $set('tags', self::mergeTags((array) $get('tags'), (array) $value)),
                default => null,
            };
        }

        Notification::make()->success()->title($accepted === [] ? 'هیچ موردی تیک نخورده بود؛ فرم تغییری نکرد' : 'موارد انتخاب‌شده در فرم گذاشته شد (با «ذخیره» ثبت می‌شود)')->send();
    }

    /**
     * برچسب‌های پیشنهادی را (با ساخت برچسب تازه در صورت نبودن) به شناسه‌های فعلی اضافه می‌کند.
     *
     * @param  array<int, mixed>  $currentIds
     * @param  array<int, mixed>  $names
     * @return list<int>
     */
    private static function mergeTags(array $currentIds, array $names): array
    {
        $ids = array_map('intval', $currentIds);

        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }

            $tag = Tag::query()->where('name->fa', $name)->first() ?? app(TagService::class)->create(['name' => ['fa' => $name]]);
            $ids[] = (int) $tag->getKey();
        }

        return array_values(array_unique($ids));
    }
}
