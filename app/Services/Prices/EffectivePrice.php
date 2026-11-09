<?php

namespace App\Services\Prices;

use App\Enums\PriceRecordSource;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\PriceSource;
use App\Services\SettingService;
use Illuminate\Support\Collection;

/**
 * قیمتی که برای هر قلم نمایش داده می‌شود (سایت و پنل).
 *
 * اولویت با قیمت «خودکار» است. قیمت «دستی» فقط وقتی نشان داده می‌شود که:
 * - قلم منبع خودکار فعالی دارد ولی آخرین قیمت خودکارش کهنه است (قدیمی‌تر از «مدت تازگی»، پیش‌فرض ۳۰ دقیقه) یا
 * - یکی از منبع‌های فعال قلم الان خطا (یا هشدار تغییر نامعقول) دارد.
 * قلمی که منبع خودکار فعال ندارد همان قیمت دستی (آخرین ثبت) را نشان می‌دهد.
 * اگر در حالت کهنه/خطا قیمت دستی هم نباشد، آخرین قیمت خودکار (هرچند کهنه) بهتر از «بدون قیمت» است.
 */
class EffectivePrice
{
    public const STALE_KEY = 'price_auto_stale_minutes';

    public const DEFAULT_STALE_MINUTES = 30;

    public const MIN_STALE_MINUTES = 5;

    public const MAX_STALE_MINUTES = 1440;

    /** @var array<int, array{history: PriceHistory, mode: 'auto'|'manual', fallback: bool}>|null نتیجه‌ی همه‌ی اقلام برای همین درخواست */
    private ?array $all = null;

    public function __construct(private readonly SettingService $settings) {}

    /**
     * قیمت نمایشی یک قلم، با حساب یک‌باره‌ی همه‌ی اقلام در هر درخواست (برای جدول پنل، بدون N+1).
     * سرویس scoped ثبت شده است تا بین درخواست‌ها حافظه نماند.
     *
     * @return array{history: PriceHistory, mode: 'auto'|'manual', fallback: bool}|null
     */
    public function forItem(int $itemId): ?array
    {
        $this->all ??= $this->resolve(array_map('intval', PriceItem::query()->pluck('id')->all()));

        return $this->all[$itemId] ?? null;
    }

    /** مدت تازگی قیمت خودکار (دقیقه) از تنظیمات سایت */
    public function staleMinutes(): int
    {
        $value = (int) $this->settings->get(self::STALE_KEY, self::DEFAULT_STALE_MINUTES);

        return max(self::MIN_STALE_MINUTES, min(self::MAX_STALE_MINUTES, $value > 0 ? $value : self::DEFAULT_STALE_MINUTES));
    }

    /**
     * قیمت نمایشی چند قلم با ۳ کوئری (بدون N+1).
     *
     * @param  array<int, int>  $itemIds
     * @return array<int, array{history: PriceHistory, mode: 'auto'|'manual', fallback: bool}>
     */
    public function resolve(array $itemIds): array
    {
        $itemIds = array_values($itemIds);
        if ($itemIds === []) {
            return [];
        }

        $auto = $this->latestBySource($itemIds, PriceRecordSource::Source);
        $manual = $this->latestBySource($itemIds, PriceRecordSource::Manual);
        $sources = PriceSource::query()->where('is_active', true)->whereIn('price_item_id', $itemIds)->get(['id', 'price_item_id', 'last_error'])->groupBy('price_item_id');
        $freshAfter = now()->subMinutes($this->staleMinutes());

        $result = [];
        foreach ($itemIds as $id) {
            $itemSources = $sources->get($id, collect());
            $hasSource = $itemSources->isNotEmpty();
            $hasError = $itemSources->contains(fn (PriceSource $source): bool => trim((string) $source->last_error) !== '');
            $latestAuto = $auto->get($id);
            $latestManual = $manual->get($id);

            if ($hasSource && $latestAuto !== null && ! $hasError && $latestAuto->recorded_at->gt($freshAfter)) {
                $result[$id] = ['history' => $latestAuto, 'mode' => 'auto', 'fallback' => false];

                continue;
            }

            if ($latestManual !== null && $latestAuto !== null && ! $hasSource) {
                // منبع غیرفعال شده: تازه‌ترین ثبت (هر نوع) معتبر است
                $newest = $latestAuto->recorded_at->gt($latestManual->recorded_at) ? $latestAuto : $latestManual;
                $result[$id] = ['history' => $newest, 'mode' => $newest === $latestAuto ? 'auto' : 'manual', 'fallback' => false];

                continue;
            }

            if ($latestManual !== null) {
                $result[$id] = ['history' => $latestManual, 'mode' => 'manual', 'fallback' => $hasSource];
            } elseif ($latestAuto !== null) {
                $result[$id] = ['history' => $latestAuto, 'mode' => 'auto', 'fallback' => false];
            }
        }

        return $result;
    }

    /**
     * @param  list<int>  $itemIds
     * @return Collection<int, PriceHistory>
     */
    private function latestBySource(array $itemIds, PriceRecordSource $source): Collection
    {
        return PriceHistory::query()
            ->whereIn('id', PriceHistory::query()
                ->selectRaw('max(id)')
                ->whereIn('price_item_id', $itemIds)
                ->where('source', $source->value)
                ->groupBy('price_item_id'))
            ->get()
            ->keyBy('price_item_id');
    }
}
