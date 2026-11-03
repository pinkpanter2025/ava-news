<?php

namespace App\Services\System;

use Illuminate\Support\Facades\Artisan;

/**
 * پاک‌سازی و بازسازی کش‌ها. فقط کش‌ها؛ هیچ داده، رسانه یا فایل آپلودی دست نمی‌خورد.
 * Artisan پشت این کلاس است تا در تست‌ها جایگزین شود و کش واقعی برنامه‌ی تست خراب نشود.
 */
class CacheMaintenance
{
    /** کش برنامه (cache:clear) */
    public function clearApplicationCache(): void
    {
        Artisan::call('cache:clear');
    }

    /** کش قالب‌های کامپایل‌شده (view:clear) */
    public function clearViewCache(): void
    {
        Artisan::call('view:clear');
    }

    /** پاک‌سازی و ساخت دوباره‌ی کش تنظیمات، مسیرها و قالب‌ها (optimize:clear سپس optimize) */
    public function rebuild(): void
    {
        Artisan::call('optimize:clear');
        Artisan::call('optimize');
    }
}
