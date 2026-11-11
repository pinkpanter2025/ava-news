<?php

namespace App\Services\Ai;

use App\Models\AiModel;
use App\Models\AiProvider;
use Illuminate\Database\QueryException;

/**
 * فهرست ارائه‌دهنده‌ها و مدل‌ها: ارائه‌دهنده‌های آماده (fake، DeepSeek، Gemini، Claude) + سفارشی‌های مدیر،
 * و مدل‌های هر کدام از جدول ai_models. اگر جدول هنوز مدلی ندارد، همان فهرست config/automation.php برمی‌گردد.
 */
class AiCatalog
{
    /** @return array<string, string> */
    public static function builtinProviders(): array
    {
        return ['fake' => 'آزمایشی (fake)', 'deepseek' => 'DeepSeek', 'gemini' => 'Gemini', 'claude' => 'Claude'];
    }

    /** @return array<string, string> نام انتخابی (slug) ← عنوان؛ آماده‌ها و سفارشی‌های فعال */
    public static function providers(): array
    {
        $providers = self::builtinProviders();

        foreach (self::customProviders() as $custom) {
            $providers[$custom->slug] = $custom->name;
        }

        return $providers;
    }

    /** @return list<AiProvider> سفارشی‌های فعال */
    public static function customProviders(): array
    {
        try {
            return array_values(AiProvider::query()->where('is_active', true)->orderBy('id')->get()->all());
        } catch (QueryException) {
            // پیش از اجرای migration (مثلاً هنگام نصب): فقط ارائه‌دهنده‌های آماده
            return [];
        }
    }

    public static function isCustom(string $provider): bool
    {
        return str_starts_with($provider, AiProvider::SLUG_PREFIX);
    }

    /** @return list<string> نام مدل‌های فعال؛ پیش‌فرض اول */
    public static function models(string $provider): array
    {
        try {
            $names = AiModel::query()->where('provider', $provider)->where('is_active', true)->orderByDesc('is_default')->orderBy('id')->pluck('model')->map(fn ($name): string => (string) $name)->all();
        } catch (QueryException) {
            $names = [];
        }

        return $names !== [] ? array_values($names) : array_values(array_map('strval', (array) config('automation.ai.models.'.$provider, [])));
    }

    public static function find(string $provider, string $model): ?AiModel
    {
        try {
            return AiModel::query()->where('provider', $provider)->where('model', $model)->first();
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * تنظیم لازم برای اجرای ارائه‌دهنده‌ی سفارشی روی سرویس هوش مصنوعی (null برای ارائه‌دهنده‌ی آماده).
     * thinking: null یعنی مدل پشتیبانی نمی‌کند (چیزی فرستاده نمی‌شود)، true/false یعنی روشن/خاموش.
     *
     * @return array{base_url: string, auth_type: string, auth_header: string|null, extra_headers: array<string, string>, timeout: int, thinking: bool|null, thinking_params: array<string, mixed>|null}|null
     */
    public static function spec(string $provider, string $model = ''): ?array
    {
        if (! self::isCustom($provider)) {
            return null;
        }

        $custom = AiProvider::query()->where('slug', $provider)->first();
        if ($custom === null) {
            return null;
        }

        $entry = $model === '' ? null : self::find($provider, $model);
        $thinking = $entry !== null && $entry->supports_thinking ? $entry->thinking_enabled : null;

        return [
            'base_url' => $custom->base_url,
            'auth_type' => $custom->auth_type,
            'auth_header' => $custom->auth_header,
            'extra_headers' => (array) $custom->extra_headers,
            'timeout' => $custom->timeout,
            'thinking' => $thinking,
            // پارامترهایی که برای حالت thinking همین مدل به بدنه اضافه می‌شود (قالب ارائه‌دهنده یا پیش‌فرض)؛ null = چیزی اضافه نشود
            'thinking_params' => $thinking === null ? null : (AiProvider::parseThinkingTemplate($thinking ? $custom->thinking_on : $custom->thinking_off)
                ?? AiProvider::parseThinkingTemplate($thinking ? AiProvider::DEFAULT_THINKING_ON : AiProvider::DEFAULT_THINKING_OFF)),
        ];
    }
}
