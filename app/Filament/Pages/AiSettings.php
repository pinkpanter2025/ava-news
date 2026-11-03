<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Observers\AiProviderObserver;
use App\Services\Ai\AiPrompts;
use App\Services\SettingService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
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

    public function mount(): void
    {
        $settings = app(SettingService::class);
        $prompts = app(AiPrompts::class);

        $this->form->fill([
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
                TextInput::make('budget')
                    ->label('سقف هزینه‌ی روزانه (دلار)')
                    ->helperText('وقتی هزینه‌ی امروز به این سقف برسد، کارهای هوش مصنوعی متوقف می‌شوند (اجرای خط تولید در فاز ۵).')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(self::MAX_BUDGET)
                    ->step(0.01)
                    ->extraInputAttributes(['dir' => 'ltr']),
                ...array_map(fn (string $type): Textarea => $this->promptField($type), AiPrompts::TYPES),
            ])
            ->statePath('data');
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

        /** @var array{budget: numeric-string|int|float, prompt_rewrite: string, prompt_translate: string, prompt_seo: string} $state */
        $state = $this->form->getState();
        $settings = app(SettingService::class);

        $settings->set(self::BUDGET_KEY, round((float) $state['budget'], 2));
        foreach (AiPrompts::TYPES as $type) {
            $settings->set(AiPrompts::settingKey($type), trim($state['prompt_'.$type]));
        }

        // متن prompt در لاگ نمی‌آید؛ فقط اینکه تنظیمات عوض شد
        activity(AiProviderObserver::LOG_NAME)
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
