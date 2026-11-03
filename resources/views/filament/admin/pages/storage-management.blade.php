{{-- مدیریت فضا: حجم‌ها و دکمه‌های کش. دکمه‌ای برای حذف رسانه یا داده وجود ندارد. --}}
<x-filament-panels::page>
    <div dir="rtl" style="display:grid;gap:1.25rem;">
        <fieldset style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;">
            <legend style="font-weight:700;padding:0 .5rem;">حجم‌ها</legend>
            <div style="display:grid;gap:.5rem;">
                @foreach ($this->rows() as $row)
                    <div style="display:flex;justify-content:space-between;gap:1rem;">
                        <span>{{ $row['label'] }}</span>
                        <strong dir="ltr">{{ $row['size'] }}</strong>
                    </div>
                @endforeach
            </div>
            <div style="margin-top:.75rem;">
                <x-filament::button wire:click="refreshSizes" color="gray" size="sm">محاسبه‌ی دوباره</x-filament::button>
            </div>
        </fieldset>

        <fieldset style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;">
            <legend style="font-weight:700;padding:0 .5rem;">کش‌ها</legend>
            <p style="opacity:.8;margin-bottom:.75rem;">این دکمه‌ها فقط کش را پاک می‌کنند و به خبرها، رسانه‌ها و داده‌ها دست نمی‌زنند.</p>
            <div style="display:flex;flex-wrap:wrap;gap:.5rem;">
                <x-filament::button wire:click="clearApplicationCache" wire:loading.attr="disabled" color="gray">پاک کردن کش برنامه</x-filament::button>
                <x-filament::button wire:click="clearViewCache" wire:loading.attr="disabled" color="gray">پاک کردن کش قالب‌ها</x-filament::button>
                <x-filament::button wire:click="rebuildCaches" wire:loading.attr="disabled">بازسازی کش‌ها</x-filament::button>
            </div>
        </fieldset>
    </div>
</x-filament-panels::page>
