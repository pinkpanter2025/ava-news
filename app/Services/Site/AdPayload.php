<?php

namespace App\Services\Site;

use App\Enums\AdSlotType;
use App\Models\AdSlot;
use Illuminate\Support\Facades\Storage;

/**
 * تبدیل یک جایگاه تبلیغ به داده‌ی سبک برای سایت عمومی (تصویری یا کدی).
 *
 * چرا یک جا: خانه، خبر و دسته هر سه یک شکل تبلیغ می‌گیرند.
 * امنیت تبلیغ کدی: کد هرگز مستقیم در صفحه تزریق نمی‌شود؛ فقط به‌صورت srcdoc برای یک iframe با sandbox
 * (بدون allow-same-origin) می‌رود تا به کوکی، حافظه و DOM سایت دسترسی نداشته باشد.
 */
class AdPayload
{
    /** مجوزهای sandbox تبلیغ کدی: اجرای اسکریپت و باز شدن لینک؛ عمداً بدون allow-same-origin */
    public const IFRAME_SANDBOX = 'allow-scripts allow-popups';

    /**
     * @return array{type: string, title: string, width: int, height: int, image?: string, url?: string|null, srcdoc?: string}|null
     */
    public function fromSlot(AdSlot $slot): ?array
    {
        [$width, $height] = array_map('intval', explode('x', (string) $slot->size)) + [0, 0];
        $base = ['title' => $slot->title, 'width' => $width, 'height' => $height];

        if ($slot->type === AdSlotType::Code) {
            $code = trim((string) $slot->code);

            return $code === '' ? null : ['type' => 'code', 'srcdoc' => $this->document($code)] + $base;
        }

        if ($slot->image === null || $slot->image === '') {
            return null;
        }

        return ['type' => 'image', 'image' => Storage::disk('public')->url($slot->image), 'url' => $slot->url] + $base;
    }

    /** سند کامل iframe؛ لینک‌ها در پنجره‌ی جدید باز می‌شوند و حاشیه‌ی پیش‌فرض صفحه حذف می‌شود */
    private function document(string $code): string
    {
        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<base target="_blank"><style>html,body{margin:0;padding:0;overflow:hidden}</style></head><body>'.$code.'</body></html>';
    }
}
