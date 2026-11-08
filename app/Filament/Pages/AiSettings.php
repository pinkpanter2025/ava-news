<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\Ai\AiPrompts;
use App\Services\Ai\Pipeline\AiCostCalculator;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\Ai\Service\AiServiceException;
use App\Services\SettingService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\RateLimiter;
use UnitEnum;

/**
 * تنظیمات هوش مصنوعی (فقط مدیر کل): سقف هزینه‌ی روزانه و دستورالعمل‌های بازنویسی، ترجمه و سئو.
 * مقدارها با SettingService ذخیره می‌شوند (نه update گروهی) تا کش پاک شود. این کلیدها در PublicSettings نیستند،
 * پس هرگز به سایت عمومی نمی‌روند.
 *
 * @property-read Schema $form
 */
class AiSettings extends Page
{
    /** کلید تنظیم سقف هزینه‌ی روزانه (دلار) */
    public const BUDGET_KEY = 'ai_daily_budget_usd';

    /** نام لاگ فعالیت تنظیمات هوش مصنوعی */
    public const LOG_NAME = 'ai';

    /** کلیدهای ارائه‌دهنده و مدل فعال سرویس هوش مصنوعی */
    public const PROVIDER_KEY = 'ai_service_provider';

    public const MODEL_KEY = 'ai_service_model';

    /** سقف مجاز برای سقف هزینه، جلوگیری از اشتباه تایپی */
    public const MAX_BUDGET = 1000;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'تنظیمات هوش مصنوعی';

    protected static ?string $title = 'تنظیمات هوش مصنوعی';

    protected static ?string $slug = 'ai-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** فقط مدیر کل؛ بررسی روی کلاس صفحه تا آدرس مستقیم هم ۴۰۳ بدهد */
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasRole('super_admin') && $user->can('ai.manage');
    }

    /**
     * وضعیت کلید هر ارائه‌دهنده روی سرویس (فقط تنظیم‌شده، منبع و ۴ رقم آخر؛ خود کلید هرگز به سایت برنمی‌گردد).
     *
     * @var array<string, array{configured: bool, source: string|null, last4: string|null}>
     */
    public array $keyStatuses = [];

    /** آیا سرویس کلید رمزنگاری دارد (بدون آن ذخیره‌ی کلید از پنل ممکن نیست)؟ */
    public bool $keyEncryption = true;

    /** پیام خطای خواندن وضعیت (مثلاً سرویس در دسترس نیست) */
    public ?string $keyError = null;

    /** ارائه‌دهنده‌هایی که کلید API می‌گیرند (fake کلید ندارد) */
    public const KEY_PROVIDERS = ['deepseek', 'gemini', 'claude'];

    public function mount(): void
    {
        $this->refreshKeyStatuses();
        $settings = app(SettingService::class);
        $prompts = app(AiPrompts::class);

        $provider = self::activeProvider();

        $this->form->fill([
            'provider' => $provider,
            'model' => self::activeModel($provider),
            'price_in' => app(AiCostCalculator::class)->priceOf(self::activeModel($provider))['in'],
            'price_out' => app(AiCostCalculator::class)->priceOf(self::activeModel($provider))['out'],
            'budget' => $settings->get(self::BUDGET_KEY, 1),
            'prompt_rewrite' => $prompts->get(AiPrompts::REWRITE),
            'prompt_translate' => $prompts->get(AiPrompts::TRANSLATE),
            'prompt_seo' => $prompts->get(AiPrompts::SEO),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('provider')
                    ->label('ارائه‌دهنده')
                    ->helperText('کلید هر ارائه‌دهنده فقط روی سرویس هوش مصنوعی (سرور جدا) است، نه در سایت. «آزمایشی» بدون هزینه و با متن ثابت است.')
                    ->options(self::providerOptions())
                    ->required()
                    ->live()
                    ->native(false)
                    ->afterStateUpdated(function (Set $set, ?string $state): void {
                        $model = self::models((string) $state)[0] ?? null;
                        $set('model', $model);
                        self::fillPrices($set, $model);
                    }),
                Select::make('model')
                    ->label('مدل')
                    ->options(fn (Get $get): array => array_combine(self::models((string) $get('provider')), self::models((string) $get('provider'))) ?: [])
                    ->required()
                    ->live()
                    ->native(false)
                    ->afterStateUpdated(fn (Set $set, ?string $state) => self::fillPrices($set, $state)),
                TextInput::make('price_in')
                    ->label('قیمت هر یک میلیون توکن ورودی (دلار)')
                    ->helperText('قیمت واقعی مدل را از ارائه‌دهنده بگیرید؛ هزینه‌ی هر کار با همین قیمت حساب می‌شود.')
                    ->required()->numeric()->minValue(0)->maxValue(1000)->step(0.0001)
                    ->extraInputAttributes(['dir' => 'ltr']),
                TextInput::make('price_out')
                    ->label('قیمت هر یک میلیون توکن خروجی (دلار)')
                    ->required()->numeric()->minValue(0)->maxValue(1000)->step(0.0001)
                    ->extraInputAttributes(['dir' => 'ltr']),
                TextInput::make('budget')
                    ->label('سقف هزینه‌ی روزانه (دلار)')
                    ->helperText('وقتی هزینه‌ی امروز به این سقف برسد، کارهای هوش مصنوعی متوقف می‌شوند (اجرای خط تولید در فاز ۵).')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(self::MAX_BUDGET)
                    ->step(0.01)
                    ->extraInputAttributes(['dir' => 'ltr']),
                $this->keysSection(),
                ...array_map(fn (string $type): Textarea => $this->promptField($type), AiPrompts::TYPES),
            ])
            ->statePath('data');
    }

    /** وضعیت کلیدها را از سرویس می‌خواند؛ خطا (قطع سرویس) صفحه را خراب نمی‌کند */
    public function refreshKeyStatuses(): void
    {
        try {
            $keys = app(AiServiceClient::class)->keys();
            $this->keyStatuses = $keys['providers'];
            $this->keyEncryption = $keys['encryption'];
            $this->keyError = null;
        } catch (AiServiceException $exception) {
            $this->keyStatuses = [];
            $this->keyError = $exception->getMessage();
        }
    }

    /** بخش «کلید ارائه‌دهنده‌ها»: وضعیت، ثبت/تغییر، حذف و تست اتصال برای هر ارائه‌دهنده */
    private function keysSection(): Section
    {
        $groups = [];

        foreach (self::KEY_PROVIDERS as $provider) {
            $groups[] = Text::make(fn (): string => (self::providerOptions()[$provider] ?? $provider).': '.$this->keyStatusText($provider))
                ->weight('bold');
            $groups[] = Actions::make([
                Action::make('setKey_'.$provider)
                    ->label('ثبت یا تغییر کلید')
                    ->icon(Heroicon::OutlinedKey)
                    ->modalHeading('کلید API '.(self::providerOptions()[$provider] ?? $provider))
                    ->modalDescription('کلید فقط با درخواست امضاشده به سرویس هوش مصنوعی فرستاده و همان‌جا رمزنگاری می‌شود؛ در سایت ذخیره یا لاگ نمی‌شود.')
                    ->modalSubmitActionLabel('ثبت کلید')
                    ->schema([
                        TextInput::make('api_key')->label('کلید API')->password()->required()->minLength(8)->maxLength(400)
                            ->autocomplete('off')->rule('regex:/^\S+$/')->extraInputAttributes(['dir' => 'ltr']),
                    ])
                    ->action(fn (array $data) => $this->saveKey($provider, (string) ($data['api_key'] ?? ''))),
                Action::make('deleteKey_'.$provider)
                    ->label('حذف کلید')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('کلید ثبت‌شده از پنل روی سرویس پاک می‌شود. اگر کلید env هم باشد همان به‌کار می‌رود.')
                    ->visible(fn (): bool => ($this->keyStatuses[$provider]['source'] ?? null) === 'panel')
                    ->action(fn () => $this->deleteKey($provider)),
                Action::make('testKey_'.$provider)
                    ->label('تست اتصال')
                    ->icon(Heroicon::OutlinedSignal)
                    ->color('gray')
                    ->visible(fn (): bool => (bool) ($this->keyStatuses[$provider]['configured'] ?? false))
                    ->action(fn () => $this->testKey($provider)),
            ])->key('keys_'.$provider);
        }

        return Section::make('کلید ارائه‌دهنده‌ها')
            ->description('فقط وضعیت و ۴ رقم آخر نشان داده می‌شود. کلید واردشده هیچ‌وقت در سایت اصلی ذخیره یا لاگ نمی‌شود.')
            ->schema([
                Text::make(fn (): string => $this->keyError ?? 'روی سرویس KEY_ENCRYPTION_SECRET تنظیم نشده؛ ثبت کلید از پنل ممکن نیست (کلید env کار می‌کند).')
                    ->visible(fn (): bool => $this->keyError !== null || ! $this->keyEncryption)
                    ->color('danger'),
                ...$groups,
            ]);
    }

    private function keyStatusText(string $provider): string
    {
        $status = $this->keyStatuses[$provider] ?? null;

        if ($status === null) {
            return $this->keyError !== null ? 'نامشخص' : 'تنظیم نشده';
        }

        if (! $status['configured']) {
            return 'تنظیم نشده';
        }

        return 'تنظیم شده (••••'.$status['last4'].')'.($status['source'] === 'env' ? ' — از env سرویس' : '');
    }

    /** ثبت کلید روی سرویس؛ هیچ بخشی از کلید در لاگ یا پیام نمی‌آید */
    private function saveKey(string $provider, string $apiKey): void
    {
        abort_unless(self::canAccess() && in_array($provider, self::KEY_PROVIDERS, true), 403);

        try {
            app(AiServiceClient::class)->saveKey($provider, $apiKey);
        } catch (AiServiceException $exception) {
            Notification::make()->danger()->title('کلید ثبت نشد')->body($exception->getMessage())->send();

            return;
        }

        activity(self::LOG_NAME)->causedBy(Filament::auth()->user())->event('key_saved')->withProperties(['provider' => $provider])->log('ثبت کلید ارائه‌دهنده‌ی هوش مصنوعی');
        Notification::make()->success()->title('کلید روی سرویس ثبت شد')->send();
        $this->refreshKeyStatuses();
    }

    private function deleteKey(string $provider): void
    {
        abort_unless(self::canAccess() && in_array($provider, self::KEY_PROVIDERS, true), 403);

        try {
            app(AiServiceClient::class)->deleteKey($provider);
        } catch (AiServiceException $exception) {
            Notification::make()->danger()->title('کلید حذف نشد')->body($exception->getMessage())->send();

            return;
        }

        activity(self::LOG_NAME)->causedBy(Filament::auth()->user())->event('key_deleted')->withProperties(['provider' => $provider])->log('حذف کلید ارائه‌دهنده‌ی هوش مصنوعی');
        Notification::make()->success()->title('کلید از سرویس حذف شد')->send();
        $this->refreshKeyStatuses();
    }

    /** تست اتصال یک ارائه‌دهنده با اولین مدلش؛ هر تست پول واقعی خرج می‌کند، پس سقف ۶ تست در دقیقه برای هر کاربر */
    private function testKey(string $provider): void
    {
        abort_unless(self::canAccess() && in_array($provider, self::KEY_PROVIDERS, true), 403);

        $limiter = 'ai-key-test:'.Filament::auth()->id();
        if (RateLimiter::tooManyAttempts($limiter, 6)) {
            Notification::make()->warning()->title('تعداد تست‌ها زیاد است؛ یک دقیقه بعد دوباره امتحان کنید')->send();

            return;
        }
        RateLimiter::hit($limiter, 60);

        try {
            $result = app(AiServiceClient::class)->testKey($provider, self::models($provider)[0] ?? '');
        } catch (AiServiceException $exception) {
            Notification::make()->danger()->title('اتصال برقرار نشد')->body($exception->getMessage())->send();

            return;
        }

        $result['ok']
            ? Notification::make()->success()->title('اتصال به '.(self::providerOptions()[$provider] ?? $provider).' برقرار است')->send()
            : Notification::make()->danger()->title('تست ناموفق بود')->body((string) $result['error'])->send();
    }

    /** دکمه‌ی «تست اتصال» بالای صفحه: ping امضاشده به سرویس و وضعیت کلید ارائه‌دهنده‌ی انتخاب‌شده */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('testConnection')
                ->label('تست اتصال به سرویس')
                ->icon(Heroicon::OutlinedSignal)
                ->action(function (): void {
                    abort_unless(self::canAccess(), 403);

                    try {
                        $ping = app(AiServiceClient::class)->ping();
                    } catch (AiServiceException $exception) {
                        Notification::make()->danger()->title('اتصال برقرار نشد')->body($exception->getMessage())->send();

                        return;
                    }

                    $provider = self::activeProvider();

                    if (($ping['providers'][$provider] ?? null) === true) {
                        Notification::make()->success()->title('اتصال برقرار است')->body('ارائه‌دهنده‌ی «'.(self::providerOptions()[$provider] ?? $provider).'» روی سرویس آماده است.')->send();
                    } else {
                        Notification::make()->warning()->title('سرویس در دسترس است ولی ارائه‌دهنده آماده نیست')->body('کلید ارائه‌دهنده‌ی انتخاب‌شده روی سرویس تنظیم نشده یا مجاز نیست.')->send();
                    }
                }),
        ];
    }

    /** قیمت ثبت‌شده‌ی یک مدل را در فرم می‌گذارد (با تعویض مدل) */
    private static function fillPrices(Set $set, ?string $model): void
    {
        $price = app(AiCostCalculator::class)->priceOf((string) $model);
        $set('price_in', $price['in']);
        $set('price_out', $price['out']);
    }

    /** @return array<string, string> */
    public static function providerOptions(): array
    {
        return ['fake' => 'آزمایشی (fake)', 'deepseek' => 'DeepSeek', 'gemini' => 'Gemini', 'claude' => 'Claude'];
    }

    /** @return list<string> */
    public static function models(string $provider): array
    {
        return array_values(array_map('strval', (array) config('automation.ai.models.'.$provider, [])));
    }

    public static function activeProvider(): string
    {
        $value = app(SettingService::class)->get(self::PROVIDER_KEY, config('automation.ai.default_provider', 'fake'));

        return is_string($value) && array_key_exists($value, self::providerOptions()) ? $value : 'fake';
    }

    public static function activeModel(string $provider): string
    {
        $value = app(SettingService::class)->get(self::MODEL_KEY);
        $models = self::models($provider);

        return is_string($value) && in_array($value, $models, true) ? $value : ($models[0] ?? '');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->formContent()]);
    }

    #[Unexposed]
    public function formContent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')->label('ذخیره')->submit('save')->keyBindings(['mod+s']),
                ])->key('form-actions'),
            ]);
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        /** @var array{provider: string, model: string, price_in: numeric-string|int|float, price_out: numeric-string|int|float, budget: numeric-string|int|float, prompt_rewrite: string, prompt_translate: string, prompt_seo: string} $state */
        $state = $this->form->getState();
        $settings = app(SettingService::class);

        // فقط ارائه‌دهنده و مدل فهرست مجاز پذیرفته می‌شود
        abort_unless(in_array($state['model'], self::models($state['provider']), true), 422);
        $settings->set(self::PROVIDER_KEY, $state['provider']);
        $settings->set(self::MODEL_KEY, $state['model']);

        // قیمت مدل انتخاب‌شده در نقشه‌ی ai_prices (قیمت سایر مدل‌ها دست‌نخورده می‌ماند)
        $prices = $settings->get('ai_prices');
        $prices = is_array($prices) ? $prices : [];
        $prices[$state['model']] = ['in' => round((float) $state['price_in'], 4), 'out' => round((float) $state['price_out'], 4)];
        $settings->set('ai_prices', $prices);

        $settings->set(self::BUDGET_KEY, round((float) $state['budget'], 2));
        foreach (AiPrompts::TYPES as $type) {
            $settings->set(AiPrompts::settingKey($type), trim($state['prompt_'.$type]));
        }

        // متن prompt در لاگ نمی‌آید؛ فقط اینکه تنظیمات عوض شد
        activity(self::LOG_NAME)
            ->causedBy(Filament::auth()->user())
            ->event('settings_updated')
            ->log('ذخیره تنظیمات هوش مصنوعی');

        Notification::make()->success()->title('تنظیمات ذخیره شد')->send();
    }

    private function promptField(string $type): Textarea
    {
        return Textarea::make('prompt_'.$type)
            ->label(AiPrompts::label($type))
            ->required()
            ->minLength(20)
            ->maxLength(AiPrompts::MAX_LENGTH)
            ->rows(10)
            ->hintAction(
                Action::make('reset_'.$type)
                    ->label('بازگردانی پیش‌فرض')
                    ->requiresConfirmation()
                    ->action(fn (Set $set) => $set('prompt_'.$type, AiPrompts::default($type))),
            );
    }
}
