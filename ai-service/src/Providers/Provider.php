<?php

declare(strict_types=1);

namespace AvaAi\Providers;

/** رابط ارائه‌دهنده‌ی هوش مصنوعی؛ هر ارائه‌دهنده فقط یک متد دارد تا تعویضشان ساده باشد */
interface Provider
{
    /** نام ارائه‌دهنده (fake، deepseek، gemini، claude) */
    public function name(): string;

    /** آیا کلید/تنظیم لازم برای استفاده موجود است؟ (fake همیشه true) */
    public function isConfigured(): bool;

    /**
     * @return array{text: string, tokens_in: int, tokens_out: int}
     *
     * @throws ProviderException پیام خطا بدون کلید API
     */
    public function complete(string $system, string $user, string $model, int $maxTokens): array;
}
