{{-- پشتیبان‌گیری و بازگردانی: فهرست، دانلود، و بازگردانی با تایپ کلمه‌ی تأیید. همه‌ی متن‌ها escape می‌شوند. --}}
<x-filament-panels::page>
    <div dir="rtl" style="display:grid;gap:1.25rem;">
        <p style="opacity:.8;">
            پشتیبان خودکار هر شب ساعت ۰۳:۰۰ گرفته می‌شود (دیتابیس + رسانه‌ها). پشتیبان‌ها فعلاً فقط روی همین سرور نگه‌داری می‌شوند و خودکار پاک نمی‌شوند.
            پشتیبان‌گیری و بازگردانی در صف اجرا می‌شوند؛ باید worker صف روشن باشد.
        </p>

        <div>
            <x-filament::button wire:click="backupNow" wire:loading.attr="disabled">پشتیبان‌گیری همین حالا</x-filament::button>
        </div>

        <fieldset wire:poll.15s style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;">
            <legend style="font-weight:700;padding:0 .5rem;">پشتیبان‌ها</legend>
            @forelse ($this->backups() as $backup)
                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem;padding:.4rem 0;" data-backup="{{ $backup['name'] }}">
                    <div>
                        <strong dir="ltr">{{ $backup['name'] }}</strong>
                        <div style="opacity:.75;font-size:.85rem;">{{ $backup['date'] }} — <span dir="ltr">{{ $backup['size'] }}</span></div>
                    </div>
                    <div style="display:flex;gap:.5rem;">
                        <x-filament::button wire:click="download('{{ $backup['name'] }}')" color="gray" size="sm">دانلود</x-filament::button>
                        <x-filament::button wire:click="startRestore('{{ $backup['name'] }}')" color="danger" size="sm">بازگردانی دیتابیس</x-filament::button>
                    </div>
                </div>
            @empty
                <p style="opacity:.8;">هنوز پشتیبانی ساخته نشده است.</p>
            @endforelse
        </fieldset>

        @if ($restoreTarget !== '')
            <fieldset style="border:2px solid #dc2626;border-radius:.5rem;padding:.75rem 1rem;display:grid;gap:.75rem;">
                <legend style="font-weight:700;padding:0 .5rem;color:#dc2626;">تأیید بازگردانی</legend>
                <p>
                    فقط <strong>دیتابیس</strong> از پشتیبان <strong dir="ltr">{{ $restoreTarget }}</strong> برگردانده می‌شود و هر چه بعد از آن ثبت شده از دیتابیس برمی‌گردد (فایل‌های رسانه دست نمی‌خورند).
                    قبل از شروع، یک پشتیبان ایمنی تازه ساخته می‌شود و اگر کار خراب شود، همان برگردانده می‌شود.
                </p>
                <label style="display:grid;gap:.25rem;max-width:22rem;">
                    <span>برای ادامه، کلمه‌ی «بازگردانی» را تایپ کنید</span>
                    <input type="text" wire:model="confirmWord" autocomplete="off" style="padding:.5rem;border:1px solid rgba(128,128,128,.4);border-radius:.5rem;">
                </label>
                <div style="display:flex;gap:.5rem;">
                    <x-filament::button wire:click="confirmRestore" color="danger">شروع بازگردانی</x-filament::button>
                    <x-filament::button wire:click="cancelRestore" color="gray">انصراف</x-filament::button>
                </div>
            </fieldset>
        @endif
    </div>
</x-filament-panels::page>
