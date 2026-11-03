<?php

namespace App\Services\Seo;

/** نتیجه‌ی یک معیار سئو: قبول یا رد، وزن در امتیاز، متن وضعیت و راهنمای اصلاح */
final readonly class SeoCheck
{
    public function __construct(
        public string $key,
        public bool $passed,
        public int $weight,
        public string $message,
        public string $advice,
    ) {}
}
