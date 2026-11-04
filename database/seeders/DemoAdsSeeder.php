<?php

namespace Database\Seeders;

use App\Enums\AdSlotType;
use App\Models\AdSlot;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * تبلیغ آزمایشی فعال برای هر جایگاه: تصویر SVG ساده در اندازه‌ی جایگاه، و یک تبلیغ کدی (HTML و JS) برای تست iframe امن.
 *
 * فقط در توسعه. تبلیغ آزمایشی با پوشه‌ی ads/demo یا نشانه‌ی data-demo-ad قابل تشخیص و پاک‌شدنی است.
 * جایگاهی که مدیر خودش تبلیغ واقعی گذاشته (تصویر یا کدی غیر از نمونه) دست نمی‌خورد.
 */
class DemoAdsSeeder extends Seeder
{
    public const IMAGE_DIR = 'ads/demo';

    public const CODE_MARKER = 'data-demo-ad';

    /** جایگاهی که تبلیغ کدی می‌گیرد */
    private const CODE_SLOT = 'home_sidebar';

    public function run(): void
    {
        if (! DemoNewsSeeder::isAllowed()) {
            return;
        }

        foreach (AdSlot::query()->orderBy('id')->get() as $slot) {
            if ($this->hasRealAd($slot)) {
                continue;
            }

            [$width, $height] = array_map('intval', explode('x', (string) $slot->size)) + [300, 250];
            $label = 'تبلیغ آزمایشی — '.$slot->title;

            if ($slot->key === self::CODE_SLOT) {
                $slot->type = AdSlotType::Code;
                $slot->code = $this->code($label, $width, $height);
                $slot->image = null;
            } else {
                $path = self::IMAGE_DIR.'/'.$slot->key.'.svg';
                Storage::disk('public')->put($path, $this->svg($label, $slot->key, $width, $height));
                $slot->type = AdSlotType::Image;
                $slot->image = $path;
                $slot->code = null;
            }

            $slot->url = '#';
            $slot->starts_at = null;
            $slot->ends_at = null;
            $slot->is_active = true;
            $slot->save();
        }

        $this->command?->info('تبلیغ آزمایشی ساخته شد.');
    }

    /** آیا مدیر تبلیغ واقعی (غیر از نمونه) در این جایگاه گذاشته است؟ */
    private function hasRealAd(AdSlot $slot): bool
    {
        if ($slot->image !== null && $slot->image !== '' && ! str_starts_with($slot->image, self::IMAGE_DIR.'/')) {
            return true;
        }

        return $slot->code !== null && $slot->code !== '' && ! str_contains($slot->code, self::CODE_MARKER);
    }

    /** تصویر SVG هم‌اندازه‌ی جایگاه (SVG داخل img اجرا نمی‌شود، پس امن است) */
    private function svg(string $label, string $key, int $width, int $height): string
    {
        // اندازه‌ی متن طوری که برچسب در عرض جایگاه جا شود (حدود ۰٫۶ عرض هر نویسه)
        $size = max(11, min(28, intdiv($height, 4), (int) ($width * 0.9 / max(1, mb_strlen($label) * 0.6))));

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$width.'" height="'.$height.'" viewBox="0 0 '.$width.' '.$height.'">'
            .'<rect width="100%" height="100%" fill="#13213f"/><rect y="'.($height - 6).'" width="100%" height="6" fill="#f27420"/>'
            .'<text x="50%" y="46%" text-anchor="middle" dominant-baseline="middle" font-family="Vazirmatn, Tahoma, sans-serif" font-size="'.$size.'" font-weight="700" fill="#ffffff">'.e($label).'</text>'
            .'<text x="50%" y="74%" text-anchor="middle" font-family="Tahoma, sans-serif" font-size="'.max(11, intdiv($size, 2)).'" fill="#c5ccdb">'.e($key.' '.$width.'x'.$height).'</text></svg>';
    }

    /** تبلیغ کدی ساده: HTML و کمی JS (ساعت زنده) که فقط داخل iframe sandbox اجرا می‌شود */
    private function code(string $label, int $width, int $height): string
    {
        return '<div '.self::CODE_MARKER.' style="box-sizing:border-box;width:'.$width.'px;max-width:100%;height:'.$height.'px;background:#f27420;color:#13213f;'
            .'font:700 16px Tahoma,sans-serif;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;text-align:center" dir="rtl">'
            .'<a href="#" style="color:#13213f">'.e($label).'</a><span id="demo-ad-clock" style="font-weight:400"></span></div>'
            .'<script>(function(){var el=document.getElementById("demo-ad-clock");function t(){el.textContent="JS: "+new Date().toLocaleTimeString("fa-IR")}t();setInterval(t,1000)})()</script>';
    }
}
