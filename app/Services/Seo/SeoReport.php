<?php

namespace App\Services\Seo;

/** گزارش کامل تحلیل سئو: امتیاز ۰ تا ۱۰۰، برچسب متنی و فهرست معیارها */
final readonly class SeoReport
{
    public const LABEL_WEAK = 'ضعیف';

    public const LABEL_AVERAGE = 'متوسط';

    public const LABEL_GOOD = 'خوب';

    /** @param  list<SeoCheck>  $checks */
    public function __construct(
        public int $score,
        public array $checks,
    ) {}

    /** برچسب متنی امتیاز (رنگ به‌تنهایی معنا نمی‌دهد) */
    public function label(): string
    {
        return match (true) {
            $this->score >= SeoAnalyzer::GOOD_FROM => self::LABEL_GOOD,
            $this->score >= SeoAnalyzer::AVERAGE_FROM => self::LABEL_AVERAGE,
            default => self::LABEL_WEAK,
        };
    }

    /** رنگ نوار: قرمز، نارنجی، سبز */
    public function color(): string
    {
        return match ($this->label()) {
            self::LABEL_GOOD => '#16a34a',
            self::LABEL_AVERAGE => '#d97706',
            default => '#dc2626',
        };
    }

    /**
     * کلید معیارهای رد‌شده (برای ذخیره در seo_issues و فیلتر بهینه‌ساز).
     *
     * @return list<string>
     */
    public function failedKeys(): array
    {
        return array_values(array_map(
            fn (SeoCheck $check): string => $check->key,
            array_filter($this->checks, fn (SeoCheck $check): bool => ! $check->passed),
        ));
    }
}
