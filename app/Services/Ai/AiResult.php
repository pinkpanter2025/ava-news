<?php

namespace App\Services\Ai;

/** نتیجه‌ی یک درخواست هوش مصنوعی: متن و تعداد توکن‌های ورودی و خروجی (برای محاسبه‌ی هزینه) */
final readonly class AiResult
{
    public function __construct(
        public string $text,
        public int $tokensIn,
        public int $tokensOut,
    ) {}
}
