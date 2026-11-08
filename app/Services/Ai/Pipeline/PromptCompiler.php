<?php

namespace App\Services\Ai\Pipeline;

use App\Models\Category;
use App\Services\Ai\AiPrompts;
use App\Services\SettingService;
use App\Support\PersianFormat;

/**
 * ساخت «دستور» نهایی که همراه هر خبر به سرویس هوش مصنوعی می‌رود: قوانین تحریریه + دستور هر مرحله
 * (بازنویسی، تیتر و لید، دسته و برچسب، سئو، ترجمه) با جایگزینی متغیرهای مجاز.
 *
 * چرا فقط متغیرهای فهرست‌شده جایگزین می‌شوند: هر {چیز دیگری} در متن مدیر همان‌طور می‌ماند و چیزی اجرا یا افشا نمی‌شود.
 * متن خبر خام جداگانه هم به سرویس می‌رود؛ پس فقط اگر مدیر {body} را در دستور بگذارد توکن بیشتری خرج می‌شود.
 */
class PromptCompiler
{
    /** سقف طول کل دستور (نویسه)؛ سرویس هم همین سقف را می‌گذارد */
    public const MAX_LENGTH = 16000;

    private const BODY_LIMIT = 3000;

    public function __construct(
        private readonly AiPrompts $prompts,
        private readonly SettingService $settings,
    ) {}

    /**
     * @param  array{title?: string, body?: string, lead?: string}  $source
     * @param  array<string, string>|null  $overrides  دستورهای ذخیره‌نشده‌ی فرم (برای «آزمایش»)؛ کلیدها: نوع prompt و AiPrompts::RULES_KEY
     */
    public function compile(array $source, ?array $overrides = null): string
    {
        $vars = $this->variables($source);
        $rules = trim((string) ($overrides[AiPrompts::RULES_KEY] ?? $this->prompts->rules()));
        $sections = [];

        if ($rules !== '') {
            $sections[] = "[قوانین تحریریه]\n".$this->render($rules, $vars);
        }

        foreach (AiPrompts::TYPES as $type) {
            $text = trim((string) ($overrides[$type] ?? $this->prompts->get($type)));
            if ($text !== '') {
                $sections[] = '['.AiPrompts::label($type)."]\n".$this->render($text, $vars);
            }
        }

        return mb_substr(implode("\n\n", $sections), 0, self::MAX_LENGTH);
    }

    /**
     * دستور فقط یک مرحله (مثلاً «سئو») به‌همراه قوانین تحریریه؛ برای کارهایی که کل خط تولید را اجرا نمی‌کنند.
     *
     * @param  array{title?: string, body?: string, lead?: string}  $source
     */
    public function compileStage(string $type, array $source): string
    {
        $vars = $this->variables($source);
        $rules = $this->prompts->rules();
        $sections = [];

        if ($rules !== '') {
            $sections[] = "[قوانین تحریریه]\n".$this->render($rules, $vars);
        }

        $sections[] = '['.AiPrompts::label($type)."]\n".$this->render($this->prompts->get($type), $vars);

        return mb_substr(implode("\n\n", $sections), 0, self::MAX_LENGTH);
    }

    /**
     * جایگزینی فقط متغیرهای مجاز.
     *
     * @param  array<string, string>  $vars
     */
    public function render(string $template, array $vars): string
    {
        return strtr($template, $vars);
    }

    /**
     * @param  array{title?: string, body?: string, lead?: string}  $source
     * @return array<string, string>
     */
    public function variables(array $source): array
    {
        $names = Category::query()->publiclyVisible()->orderBy('sort_order')->get(['id', 'name'])
            ->map(fn (Category $category): string => (string) $category->getTranslation('name', 'fa', false))
            ->filter()
            ->implode('، ');

        $siteName = $this->settings->get('site_name');

        return [
            '{title}' => (string) ($source['title'] ?? ''),
            '{body}' => mb_substr((string) ($source['body'] ?? ''), 0, self::BODY_LIMIT),
            '{lead}' => (string) ($source['lead'] ?? ''),
            '{categories}' => $names,
            '{site_name}' => is_array($siteName) ? (string) ($siteName['fa'] ?? '') : (string) $siteName,
            '{date}' => PersianFormat::date(now(), 'j F Y'),
        ];
    }
}
