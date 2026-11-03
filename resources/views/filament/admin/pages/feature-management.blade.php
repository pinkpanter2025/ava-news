{{-- مدیریت ویژگی‌ها: هر ردیف یک کلید روشن/خاموش که فوراً ذخیره می‌شود. همه‌ی متن‌ها escape می‌شوند. --}}
<x-filament-panels::page>
    <div dir="rtl" style="display:grid;gap:1rem;">
        @foreach ($this->groups() as $group => $features)
            <fieldset style="border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;">
                <legend style="font-weight:700;padding:0 .5rem;">{{ $this->groupTitles()[$group] }}</legend>
                <div style="display:grid;gap:.5rem;">
                    @foreach ($features as $feature)
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:1rem;" data-feature="{{ $feature['key'] }}">
                            <div>
                                <div style="font-weight:600;">{{ $feature['title'] }}</div>
                                @if ($feature['description'] !== '')
                                    <div style="opacity:.75;font-size:.85rem;">{{ $feature['description'] }}</div>
                                @endif
                            </div>
                            <x-filament::button
                                wire:click="toggle('{{ $feature['key'] }}')"
                                :color="$feature['enabled'] ? 'success' : 'gray'"
                                size="sm"
                            >
                                {{ $feature['enabled'] ? 'روشن' : 'خاموش' }}
                            </x-filament::button>
                        </div>
                    @endforeach
                </div>
            </fieldset>
        @endforeach
    </div>
</x-filament-panels::page>
