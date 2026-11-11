<?php

namespace App\Models;

use App\Services\SettingService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * یک مدل ارائه‌دهنده (آماده یا سفارشی): برچسب فارسی، قیمت هر یک میلیون توکن (برای سقف هزینه)، thinking و پیش‌فرض بودن.
 *
 * @property int $id
 * @property string $provider
 * @property string $model
 * @property string|null $label
 * @property numeric-string $price_in
 * @property numeric-string $price_out
 * @property bool $supports_thinking
 * @property bool $thinking_enabled
 * @property bool $is_default
 * @property bool $is_active
 */
#[Fillable(['provider', 'model', 'label', 'price_in', 'price_out', 'supports_thinking', 'thinking_enabled', 'is_default', 'is_active'])]
class AiModel extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'supports_thinking' => 'boolean',
            'thinking_enabled' => 'boolean',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** مدل پیش‌فرض هر ارائه‌دهنده یکی است؛ با پیش‌فرض شدن این مدل، بقیه‌ی همان ارائه‌دهنده برداشته می‌شوند */
    protected static function booted(): void
    {
        static::saved(function (AiModel $model): void {
            // قیمتِ ویرایش‌شده در فهرست مدل‌ها باید اثر کند؛ ورودی قدیمی همین مدل در ai_prices (تنظیم) آن را پنهان نکند
            $settings = app(SettingService::class);
            $prices = $settings->get('ai_prices');
            if (is_array($prices) && array_key_exists($model->model, $prices) && $model->wasChanged(['price_in', 'price_out'])) {
                unset($prices[$model->model]);
                $settings->set('ai_prices', $prices);
            }

            if ($model->is_default) {
                static::query()->where('provider', $model->provider)->whereKeyNot($model->getKey())->where('is_default', true)->update(['is_default' => false]);
            }
        });
    }
}
