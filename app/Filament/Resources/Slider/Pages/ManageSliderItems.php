<?php

namespace App\Filament\Resources\Slider\Pages;

use App\Filament\Resources\Slider\SliderItemResource;
use App\Services\Slider\SliderService;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Support\Htmlable;

/** فهرست اسلایدر با هشدار دائمی زیر عنوان وقتی اسلایدهای فعال از سقف نمایش سایت بیشتر باشند */
class ManageSliderItems extends ManageRecords
{
    protected static string $resource = SliderItemResource::class;

    /** هشدار (نه خطا): سایت فقط به تعداد تنظیم «تعداد اسلاید» نمایش می‌دهد */
    public function getSubheading(): string|Htmlable|null
    {
        return app(SliderService::class)->overLimitWarning();
    }
}
