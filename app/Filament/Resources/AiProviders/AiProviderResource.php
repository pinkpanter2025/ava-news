<?php

namespace App\Filament\Resources\AiProviders;

use App\Filament\Pages\AiSettings;
use App\Filament\Resources\AiProviders\Pages\ManageAiProviders;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Services\Ai\AiReadiness;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\Ai\Service\AiServiceException;
use App\Support\Net\UnsafeUrlException;
use App\Support\Net\UrlGuard;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * ارائه‌دهنده‌های سفارشی هوش مصنوعی سازگار با OpenAI (فقط مدیر کل).
 *
 * آدرس پایه فقط https و فقط IP عمومی است (همان محافظ SSRF فید RSS: UrlGuard) و روی سرویس هوش مصنوعی هم دوباره سنجیده می‌شود.
 * کلید API هرگز در دیتابیس سایت نیست؛ فقط با «ثبت کلید» به سرویس (رمزنگاری‌شده) می‌رود و اینجا فقط «تنظیم شده» دیده می‌شود.
 */
class AiProviderResource extends Resource
{
    protected static ?string $model = AiProvider::class;

    protected static ?string $slug = 'ai-providers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'ارائه‌دهنده‌های سفارشی هوش مصنوعی';

    protected static ?string $modelLabel = 'ارائه‌دهنده‌ی سفارشی';

    protected static ?string $pluralModelLabel = 'ارائه‌دهنده‌های سفارشی';

    /** هدرهایی که مدیر نمی‌تواند بگذارد (ساختار درخواست و احراز هویت را سرویس خودش می‌سازد) */
    public const BLOCKED_HEADERS = ['host', 'content-length', 'content-type', 'accept', 'transfer-encoding', 'connection', 'cookie', 'proxy-authorization', 'te', 'upgrade', 'expect'];

    public const MAX_EXTRA_HEADERS = 10;

    public static function canViewAny(): bool
    {
        return AiSettings::canAccess();
    }

    public static function canCreate(): bool
    {
        return AiSettings::canAccess();
    }

    public static function canEdit(Model $record): bool
    {
        return AiSettings::canAccess();
    }

    public static function canDelete(Model $record): bool
    {
        return AiSettings::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('نام')->required()->maxLength(100),
            TextInput::make('base_url')
                ->label('آدرس پایه API (base URL)')
                ->helperText('فقط https و آدرس عمومی؛ مثال: https://api.example.com/v1 (بدون /chat/completions). آدرس داخل شبکه و ریدایرکت به آن پذیرفته نمی‌شود.')
                ->required()
                ->maxLength(500)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->rules([fn (): Closure => self::safeBaseUrlRule()]),
            Select::make('auth_type')->label('نوع احراز هویت')->options(['bearer' => 'Bearer (هدر Authorization)', 'header' => 'هدر دلخواه'])->default('bearer')->required()->native(false)->live(),
            TextInput::make('auth_header')
                ->label('نام هدر کلید')
                ->helperText('مثلاً x-api-key؛ کلید در همین هدر فرستاده می‌شود.')
                ->maxLength(60)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->required(fn (Get $get): bool => $get('auth_type') === 'header')
                ->visible(fn (Get $get): bool => $get('auth_type') === 'header')
                ->rules([fn (): Closure => self::headerNameRule()]),
            KeyValue::make('extra_headers')
                ->label('هدرهای اضافه (اختیاری)')
                ->helperText('حداکثر '.self::MAX_EXTRA_HEADERS.' هدر. مقدارها رمزنگاری‌شده ذخیره می‌شوند.')
                ->keyLabel('نام هدر')
                ->valueLabel('مقدار')
                ->rules([fn (): Closure => self::extraHeadersRule()]),
            Textarea::make('thinking_on')
                ->label('قالب پارامتر thinking روشن (JSON، اختیاری)')
                ->helperText('پارامترهایی که وقتی thinking یک مدل «روشن» است به بدنه‌ی درخواست اضافه می‌شود. خالی = '.AiProvider::DEFAULT_THINKING_ON)
                ->rows(3)->maxLength(2000)->extraInputAttributes(['dir' => 'ltr'])
                ->rules([fn (): Closure => self::thinkingTemplateRule()]),
            Textarea::make('thinking_off')
                ->label('قالب پارامتر thinking خاموش (JSON، اختیاری)')
                ->helperText('وقتی thinking یک مدل «خاموش» است. خالی = '.AiProvider::DEFAULT_THINKING_OFF)
                ->rows(3)->maxLength(2000)->extraInputAttributes(['dir' => 'ltr'])
                ->rules([fn (): Closure => self::thinkingTemplateRule()]),
            TextInput::make('timeout')->label('زمان انتظار (ثانیه)')->numeric()->integer()->required()->default(90)->minValue(5)->maxValue(300),
            Toggle::make('is_active')->label('فعال')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginated([25, 50])
            ->columns([
                TextColumn::make('name')->label('نام')->searchable(),
                TextColumn::make('slug')->label('شناسه')->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('base_url')->label('آدرس پایه')->limit(50)->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('auth_type')->label('احراز هویت')->state(fn (AiProvider $record): string => $record->auth_type === 'header' ? 'هدر '.$record->auth_header : 'Bearer'),
                TextColumn::make('is_active')->label('وضعیت')->badge()
                    ->state(fn (AiProvider $record): string => $record->is_active ? 'فعال' : 'غیرفعال')
                    ->color(fn (string $state): string => $state === 'فعال' ? 'success' : 'gray'),
            ])
            ->recordActions([
                // کلید فقط یک‌بار وارد می‌شود و مستقیم به سرویس می‌رود (در سایت ذخیره یا لاگ نمی‌شود)
                Action::make('setKey')
                    ->label('ثبت کلید')
                    ->icon(Heroicon::OutlinedKey)
                    ->modalHeading(fn (AiProvider $record): string => 'کلید API «'.$record->name.'»')
                    ->modalDescription('کلید با اتصال امضاشده به سرویس هوش مصنوعی می‌رود و آنجا رمزنگاری می‌شود؛ بعد از ثبت دیگر نمایش داده نمی‌شود.')
                    ->schema([TextInput::make('api_key')->label('کلید API')->password()->revealable()->required()->minLength(8)->maxLength(400)->extraInputAttributes(['autocomplete' => 'off', 'dir' => 'ltr'])])
                    ->action(fn (AiProvider $record, array $data) => self::saveKey($record, (string) ($data['api_key'] ?? ''))),
                Action::make('deleteKey')
                    ->label('حذف کلید')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->action(fn (AiProvider $record) => self::deleteKey($record)),
                EditAction::make()->modalHeading('ویرایش ارائه‌دهنده'),
                DeleteAction::make()
                    ->modalDescription('ارائه‌دهنده، مدل‌هایش و کلید ثبت‌شده‌اش روی سرویس حذف می‌شود.')
                    ->before(fn (AiProvider $record) => self::deleteKey($record, quiet: true))
                    ->after(fn (AiProvider $record) => AiModel::query()->where('provider', $record->slug)->delete()),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->label('ارائه‌دهنده‌ی سفارشی جدید')
                    ->modalHeading('ارائه‌دهنده‌ی سفارشی (سازگار با OpenAI)')
                    ->mutateDataUsing(function (array $data): array {
                        abort_unless(AiSettings::canAccess(), 403);
                        // شناسه یک‌بار ساخته می‌شود و عوض نمی‌شود (کلید روی سرویس به همین نام است)
                        $data['slug'] = AiProvider::SLUG_PREFIX.Str::lower(Str::random(8));

                        return $data;
                    }),
            ])
            ->emptyStateHeading('هنوز ارائه‌دهنده‌ی سفارشی ساخته نشده');
    }

    public static function getPages(): array
    {
        return ['index' => ManageAiProviders::route('/')];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof AiProvider ? $record->name : 'ارائه‌دهنده‌ی سفارشی';
    }

    /** آدرس پایه: https و IP عمومی (UrlGuard) */
    public static function safeBaseUrlRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $url = trim((string) $value);

            if (! str_starts_with(strtolower($url), 'https://') || str_contains($url, '?') || str_contains($url, '#') || str_contains($url, '@')) {
                $fail('آدرس پایه باید با https:// شروع شود و پارامتر، # یا نام کاربری نداشته باشد.');

                return;
            }

            try {
                UrlGuard::assertPublicHttpUrl($url);
            } catch (UnsafeUrlException $exception) {
                $fail($exception->getMessage());
            }
        };
    }

    /** قالب thinking: شیء JSON معتبر، کوچک، بدون کلیدهای ساختاری درخواست (model، messages، …) */
    public static function thinkingTemplateRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            if (json_decode($value, true) === null && json_last_error() !== JSON_ERROR_NONE) {
                $fail('این مقدار JSON معتبر نیست.');

                return;
            }

            if (AiProvider::parseThinkingTemplate($value) === null) {
                $fail('باید یک شیء JSON ناتهی باشد (حداکثر ۲۰ کلید، ۲۰۰۰ نویسه، عمق ۴) و کلیدهایی مثل model، messages، max_tokens نداشته باشد.');
            }
        };
    }

    public static function headerNameRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! self::validHeaderName($value)) {
                $fail('نام هدر نامعتبر یا ممنوع است (حرف انگلیسی، عدد و - ؛ بدون Host، Content-Type و مانند آن).');
            }
        };
    }

    public static function extraHeadersRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $headers = is_array($value) ? $value : [];

            if (count($headers) > self::MAX_EXTRA_HEADERS) {
                $fail('حداکثر '.self::MAX_EXTRA_HEADERS.' هدر اضافه مجاز است.');

                return;
            }

            foreach ($headers as $name => $headerValue) {
                if (! self::validHeaderName((string) $name) || ! is_string($headerValue) || preg_match('/[\r\n\0]/', $headerValue) === 1 || strlen($headerValue) > 500) {
                    $fail('هدر «'.$name.'» نامعتبر یا ممنوع است.');

                    return;
                }
            }
        };
    }

    private static function validHeaderName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9-]{1,60}$/', $name) === 1 && ! in_array(strtolower($name), self::BLOCKED_HEADERS, true);
    }

    private static function saveKey(AiProvider $provider, #[\SensitiveParameter] string $apiKey): void
    {
        abort_unless(AiSettings::canAccess(), 403);

        try {
            app(AiServiceClient::class)->saveKey($provider->slug, $apiKey);
        } catch (AiServiceException $exception) {
            Notification::make()->danger()->title('کلید ثبت نشد')->body($exception->getMessage())->send();

            return;
        }

        AiReadiness::forget();
        activity('ai')->causedBy(Filament::auth()->user())->event('key_saved')->withProperties(['provider' => $provider->slug])->log('ثبت کلید ارائه‌دهنده‌ی سفارشی هوش مصنوعی');
        Notification::make()->success()->title('کلید روی سرویس ثبت شد')->send();
    }

    private static function deleteKey(AiProvider $provider, bool $quiet = false): void
    {
        abort_unless(AiSettings::canAccess(), 403);

        try {
            app(AiServiceClient::class)->deleteKey($provider->slug);
        } catch (AiServiceException $exception) {
            $quiet || Notification::make()->danger()->title('کلید حذف نشد')->body($exception->getMessage())->send();

            return;
        }

        AiReadiness::forget();
        $quiet || Notification::make()->success()->title('کلید از سرویس حذف شد')->send();
    }
}
