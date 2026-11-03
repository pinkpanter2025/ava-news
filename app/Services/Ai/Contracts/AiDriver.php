<?php

namespace App\Services\Ai\Contracts;

use App\Models\AiProvider;
use App\Services\Ai\AiException;
use App\Services\Ai\AiResult;

/**
 * قرارداد یک درایور ارائه‌دهنده‌ی هوش مصنوعی.
 *
 * افزودن ارائه‌دهنده‌ی جدید فقط ساخت یک کلاس در app/Services/Ai/Drivers است؛ AiDriverRegistry آن را خودکار پیدا می‌کند
 * و در فرم ارائه‌دهنده‌ها نشان می‌دهد. درایور فقط «یک پرسش و یک پاسخ» را می‌شناسد؛ منطق بازنویسی و ترجمه جدا است.
 */
interface AiDriver
{
    /** شناسه‌ی ثابت درایور (مقدار ستون driver)؛ حروف کوچک انگلیسی */
    public function key(): string;

    /** نام نمایشی در فرم */
    public function label(): string;

    /** مدل پیشنهادی هنگام ساخت ارائه‌دهنده */
    public function defaultModel(): string;

    /**
     * یک درخواست گفتگو.
     *
     * @throws AiException پیام فارسی و بدون کلید API
     */
    public function chat(AiProvider $provider, string $system, string $user, int $maxTokens = 1024): AiResult;
}
