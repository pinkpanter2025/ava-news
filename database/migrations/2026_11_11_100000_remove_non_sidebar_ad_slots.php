<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * قانون نهایی: تبلیغ فقط در ستون کناری. جایگاه‌های غیرکناری (home_top و mobile_home) حذف می‌شوند.
 *
 * اگر در جایگاه تبلیغ واقعی (غیر از نمونه‌ی آزمایشی) باشد، حذف نمی‌شود و فقط غیرفعال می‌شود تا مدیر تصمیم بگیرد.
 */
return new class extends Migration
{
    private const REMOVED = ['home_top', 'mobile_home'];

    public function up(): void
    {
        foreach (self::REMOVED as $key) {
            $slot = DB::table('ad_slots')->where('key', $key)->first();
            if ($slot === null) {
                continue;
            }

            $image = (string) $slot->image;
            $code = (string) $slot->code;
            $demoImage = str_starts_with($image, 'ads/demo/');
            $real = ($image !== '' && ! $demoImage) || ($code !== '' && ! str_contains($code, 'data-demo-ad'));

            if ($real) {
                DB::table('ad_slots')->where('id', $slot->id)->update(['is_active' => false, 'updated_at' => now()]);

                continue;
            }

            if ($demoImage) {
                Storage::disk('public')->delete($image);
            }
            DB::table('ad_slots')->where('id', $slot->id)->delete();
        }
    }

    public function down(): void
    {
        // حذف جایگاه برگشت‌پذیر نیست (جایگاه خالی بوده یا تبلیغ آزمایشی داشته)
    }
};
