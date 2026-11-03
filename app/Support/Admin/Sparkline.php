<?php

namespace App\Support\Admin;

/** نقطه‌های polyline یک نمودار کوچک روند (SVG ساده، بدون جاوااسکریپت) */
final class Sparkline
{
    /**
     * @param  list<int>  $series
     */
    public static function points(array $series, int $width = 100, int $height = 28): string
    {
        $count = count($series);
        if ($count < 2) {
            return '';
        }

        $max = max($series);
        $min = min($series);
        $range = max(1, $max - $min);
        $points = [];

        foreach ($series as $index => $value) {
            $x = round($index / ($count - 1) * $width, 1);
            // حاشیه‌ی ۲ پیکسل تا خط از کادر بیرون نزند
            $y = round($height - 2 - (($value - $min) / $range) * ($height - 4), 1);
            $points[] = $x.','.$y;
        }

        return implode(' ', $points);
    }
}
