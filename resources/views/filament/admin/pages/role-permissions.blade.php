{{-- نقش‌ها و دسترسی‌ها: انتخاب نقش و چک‌باکس هر دسترسی. نقش مدیر کل فقط نمایش است. همه‌ی متن‌ها escape می‌شوند. --}}
<x-filament-panels::page>
    <div dir="rtl" style="display:grid;gap:1rem;">
        <label style="display:grid;gap:.25rem;max-width:22rem;">
            <span style="font-weight:600;">نقش</span>
            <select wire:model.live="role" class="fi-input" style="padding:.5rem;border:1px solid rgba(128,128,128,.4);border-radius:.5rem;">
                @foreach ($this->roleOptions() as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>

        @if ($this->isReadOnly())
            <p style="opacity:.8;">مدیر کل همیشه همه‌ی دسترسی‌ها را دارد و این نقش قابل ویرایش نیست.</p>
        @else
            <p style="opacity:.8;">
                «دبیر به بالا» یعنی کسی که دسترسی «اخبار ← انتشار» دارد؛ برداشتن آن، بخش‌های وابسته را برای نقش می‌بندد.
                دسترسی‌های ویژه‌ی مدیر کل (هوش مصنوعی، نقش‌ها، سیستم) اینجا نیست.
            </p>
        @endif

        <form wire:submit="save" style="display:grid;gap:1rem;">
            @foreach ($this->catalog() as $group => $permissions)
                <fieldset style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;">
                    <legend style="font-weight:700;padding:0 .5rem;">{{ $group }}</legend>
                    <div style="display:flex;flex-wrap:wrap;gap:.5rem 1.5rem;">
                        @foreach ($permissions as $name => $label)
                            <label style="display:inline-flex;align-items:center;gap:.4rem;">
                                <input
                                    type="checkbox"
                                    wire:model="selected"
                                    value="{{ $name }}"
                                    data-permission="{{ $name }}"
                                    @disabled($this->isReadOnly())
                                >
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endforeach

            @unless ($this->isReadOnly())
                <div>
                    <x-filament::button type="submit">ذخیره دسترسی‌ها</x-filament::button>
                </div>
            @endunless
        </form>
    </div>
</x-filament-panels::page>
