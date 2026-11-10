<?php

namespace App\Filament\Pages;

use App\Models\TextReplacementRun;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\TextReplace\ReplaceCatalog;
use App\Services\TextReplace\TextReplaceService;
use App\Support\PersianFormat;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * ابزار «جایگزینی متن» (گروه ابزارها، فقط مدیر کل).
 *
 * مرحله ۱ پیش‌نمایش: شمار کل و فهرست موارد با تکه‌ای از متن قبل و بعد، به تفکیک بخش؛ هر مورد را می‌توان از تیک درآورد.
 * مرحله ۲ اجرا: فقط بعد از تأیید، در صف و با نوار پیشرفت. هر اجرا در فهرست پایین صفحه و لاگ فعالیت قابل برگرداندن است.
 * ورودی‌ها بعد از پیش‌نمایش قفل نیستند؛ اگر عوض شوند، پیش‌نمایش پاک می‌شود تا چیزی که دیده نشده اجرا نشود.
 */
class TextReplacement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'جایگزینی متن';

    protected static ?string $title = 'جایگزینی متن';

    protected static ?string $slug = 'text-replacement';

    protected string $view = 'filament.admin.pages.text-replacement';

    public string $find = '';

    public string $replace = '';

    public bool $wholeWord = false;

    public bool $caseSensitive = false;

    public bool $slugs = false;

    /** @var list<string> */
    public array $scopes = ['news'];

    /**
     * نتیجه‌ی پیش‌نمایش؛ Locked تا مرورگر نتواند فهرست کلیدها را دستکاری کند.
     *
     * @var array{items: list<array<string, mixed>>, total_items: int, total_occurrences: int, truncated: bool}|null
     */
    #[Locked]
    public ?array $preview = null;

    /** @var list<string> کلید موارد تیک‌خورده در پیش‌نمایش */
    public array $selected = [];

    #[Locked]
    public ?int $activeRunId = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasRole('super_admin');
    }

    public function mount(): void
    {
        $this->activeRunId = TextReplacementRun::query()
            ->whereIn('status', [TextReplacementRun::STATUS_PENDING, TextReplacementRun::STATUS_RUNNING])
            ->latest('id')->value('id');
    }

    /** هر تغییر ورودی، پیش‌نمایش قبلی را باطل می‌کند */
    public function updated(string $property): void
    {
        if (in_array($property, ['find', 'replace', 'wholeWord', 'caseSensitive', 'slugs'], true) || str_starts_with($property, 'scopes')) {
            $this->preview = null;
            $this->selected = [];
        }
    }

    public function runPreview(): void
    {
        abort_unless(self::canAccess(), 403);

        try {
            $this->preview = app(TextReplaceService::class)->preview($this->find, $this->replace, $this->options());
        } catch (AdminActionException $exception) {
            $this->preview = null;
            Notification::make()->warning()->title($exception->getMessage())->send();

            return;
        }

        $this->selected = array_column($this->preview['items'], 'key');

        if ($this->preview['total_items'] === 0) {
            Notification::make()->info()->title('موردی پیدا نشد')->send();
        }
    }

    public function execute(): void
    {
        abort_unless(self::canAccess(), 403);

        if ($this->preview === null || $this->preview['total_items'] === 0) {
            Notification::make()->warning()->title('اول پیش‌نمایش بگیرید')->send();

            return;
        }

        $shown = array_column($this->preview['items'], 'key');
        $excluded = array_values(array_diff($shown, $this->selected));

        if ($excluded === $shown && ! $this->preview['truncated']) {
            Notification::make()->warning()->title('هیچ موردی انتخاب نشده است')->send();

            return;
        }

        /** @var User $user */
        $user = Filament::auth()->user();

        try {
            $run = app(TextReplaceService::class)->start($this->find, $this->replace, $this->options(), $excluded, $user);
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        $this->activeRunId = $run->id;
        $this->preview = null;
        $this->selected = [];
        Notification::make()->success()->title('جایگزینی در صف قرار گرفت')->body('پیشرفت را همین‌جا ببینید.')->send();
    }

    public function revert(int $runId): void
    {
        abort_unless(self::canAccess(), 403);

        $run = TextReplacementRun::query()->findOrFail($runId);
        /** @var User $user */
        $user = Filament::auth()->user();

        try {
            $result = app(TextReplaceService::class)->revert($run, $user);
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        Notification::make()->success()->title('جایگزینی برگردانده شد')
            ->body($result['reverted'].' فیلد برگشت'.($result['skipped'] > 0 ? '؛ '.$result['skipped'].' فیلد چون بعداً ویرایش شده بود دست نخورد.' : '.'))
            ->send();
    }

    public function activeRun(): ?TextReplacementRun
    {
        $run = $this->activeRunId !== null ? TextReplacementRun::query()->find($this->activeRunId) : null;

        // اجرا تمام شد: یک اعلان و پایان polling
        if ($run !== null && ! $run->isActive()) {
            $this->activeRunId = null;
            $run->status === TextReplacementRun::STATUS_DONE
                ? Notification::make()->success()->title('جایگزینی انجام شد')->body($run->changed.' فیلد و '.$run->occurrences.' مورد عوض شد.')->send()
                : Notification::make()->danger()->title('جایگزینی کامل نشد')->body((string) $run->error)->send();
        }

        return $run;
    }

    /** @return Collection<int, TextReplacementRun> */
    public function history(): Collection
    {
        return TextReplacementRun::query()->with('user')->latest('id')->limit(10)->get();
    }

    /** @return array<string, list<array<string, mixed>>> بخش ← موارد */
    public function groupedItems(): array
    {
        $groups = [];
        foreach ($this->preview['items'] ?? [] as $item) {
            $groups[ReplaceCatalog::SCOPES[$item['scope']] ?? $item['scope']][] = $item;
        }

        return $groups;
    }

    public function selectAll(bool $on): void
    {
        $this->selected = $on ? array_column($this->preview['items'] ?? [], 'key') : [];
    }

    /** @return array<string, string> */
    public function scopeOptions(): array
    {
        return ReplaceCatalog::SCOPES;
    }

    public function formatTime(?CarbonInterface $time): string
    {
        return PersianFormat::dateTime($time);
    }

    /** @return array{whole_word: bool, case_sensitive: bool, scopes: list<string>, slugs: bool} */
    private function options(): array
    {
        return ['whole_word' => $this->wholeWord, 'case_sensitive' => $this->caseSensitive, 'scopes' => $this->scopes, 'slugs' => $this->slugs];
    }
}
