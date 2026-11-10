{{-- جایگزینی متن: ورودی‌ها ← پیش‌نمایش با تیک تکی ← اجرا در صف با نوار پیشرفت ← فهرست اجراها با «برگرداندن». همه‌ی متن‌ها escape می‌شوند. --}}
@php
    $run = $this->activeRun();
    $box = 'border:1px solid rgba(128,128,128,.3);border-radius:.5rem;padding:.75rem 1rem;';
@endphp
<x-filament-panels::page>
    <div dir="rtl" style="display:grid;gap:1.25rem;" @if ($run?->isActive()) wire:poll.2s @endif>
        @if ($run !== null && $run->isActive())
            <fieldset style="{{ $box }}" data-test="progress">
                <legend style="font-weight:700;padding:0 .5rem;">در حال جایگزینی «{{ $run->find }}» ← «{{ $run->replace }}»</legend>
                <div style="height:.75rem;border-radius:999px;background:rgba(128,128,128,.2);overflow:hidden;" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $run->percent() }}">
                    <div style="height:100%;width:{{ $run->percent() }}%;background:var(--primary-500,#f27420);transition:width .4s;"></div>
                </div>
                <p style="margin-top:.5rem;opacity:.8;">{{ $run->statusLabel() }} — {{ $run->percent() }}٪ ({{ $run->processed }} از {{ $run->total }})</p>
            </fieldset>
        @endif

        <fieldset style="{{ $box }}">
            <legend style="font-weight:700;padding:0 .5rem;">۱) چه چیزی، با چه چیزی</legend>
            <div style="display:grid;gap:.75rem;grid-template-columns:repeat(auto-fit,minmax(16rem,1fr));">
                <label style="display:grid;gap:.25rem;">
                    <span>متن پیدا کردن</span>
                    <x-filament::input.wrapper><x-filament::input type="text" wire:model.live.debounce.500ms="find" maxlength="500" /></x-filament::input.wrapper>
                </label>
                <label style="display:grid;gap:.25rem;">
                    <span>متن جایگزین (خالی = حذف آن متن)</span>
                    <x-filament::input.wrapper><x-filament::input type="text" wire:model.live.debounce.500ms="replace" maxlength="500" /></x-filament::input.wrapper>
                </label>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:1.25rem;margin-top:.75rem;">
                <label style="display:flex;gap:.5rem;align-items:center;"><x-filament::input.checkbox wire:model.live="wholeWord" /> کل کلمه</label>
                <label style="display:flex;gap:.5rem;align-items:center;"><x-filament::input.checkbox wire:model.live="caseSensitive" /> حساس به حروف بزرگ و کوچک (لاتین)</label>
            </div>
            <p style="margin-top:.5rem;opacity:.75;font-size:.875rem;">«ی» و «ک» عربی و فارسی در جستجو یکی حساب می‌شوند. در متن خبر و صفحه فقط متن قابل نمایش عوض می‌شود؛ لینک‌ها، کلاس‌ها و آدرس تصویرها دست نمی‌خورند.</p>
        </fieldset>

        <fieldset style="{{ $box }}">
            <legend style="font-weight:700;padding:0 .5rem;">۲) کجا</legend>
            <div style="display:grid;gap:.5rem;grid-template-columns:repeat(auto-fit,minmax(18rem,1fr));">
                @foreach ($this->scopeOptions() as $value => $label)
                    <label style="display:flex;gap:.5rem;align-items:center;"><x-filament::input.checkbox wire:model.live="scopes" value="{{ $value }}" /> {{ $label }}</label>
                @endforeach
            </div>
            <label style="display:flex;gap:.5rem;align-items:center;margin-top:.75rem;"><x-filament::input.checkbox wire:model.live="slugs" /> نامک‌ها (آدرس) خبر، صفحه و دسته هم عوض شوند</label>
            @if ($slugs)
                <p style="margin-top:.5rem;color:#b45309;font-size:.875rem;">هشدار: عوض شدن نامک یعنی عوض شدن آدرس صفحه. برای آدرس‌های قدیمی خبر منتشرشده، صفحه و دسته‌ی فعال، ریدایرکت ۳۰۱ خودکار ساخته می‌شود؛ با این حال لینک‌های بیرونی تا مدتی آدرس قدیمی را نشان می‌دهند.</p>
            @endif
            <div style="margin-top:.75rem;">
                <x-filament::button wire:click="runPreview" wire:loading.attr="disabled" :disabled="$run?->isActive()">پیش‌نمایش</x-filament::button>
            </div>
        </fieldset>

        @if ($preview !== null && $preview['total_items'] > 0)
            <fieldset style="{{ $box }}" data-test="preview">
                <legend style="font-weight:700;padding:0 .5rem;">۳) پیش‌نمایش</legend>
                <p><strong>{{ $preview['total_occurrences'] }}</strong> مورد در <strong>{{ $preview['total_items'] }}</strong> فیلد پیدا شد. هر موردی را نمی‌خواهید، از تیک درآورید.</p>
                @if ($preview['truncated'])
                    <p style="color:#b45309;">فقط {{ count($preview['items']) }} فیلد اول نمایش داده شده است؛ با اجرا همه‌ی {{ $preview['total_items'] }} فیلد (به‌جز تیک‌برداشته‌ها) عوض می‌شوند.</p>
                @endif
                <div style="display:flex;gap:.5rem;margin:.5rem 0;">
                    <x-filament::button size="xs" color="gray" wire:click="selectAll(true)">انتخاب همه</x-filament::button>
                    <x-filament::button size="xs" color="gray" wire:click="selectAll(false)">برداشتن همه</x-filament::button>
                </div>
                @foreach ($this->groupedItems() as $section => $items)
                    <h3 style="font-weight:700;margin:.75rem 0 .25rem;">{{ $section }} ({{ count($items) }})</h3>
                    <div style="display:grid;gap:.5rem;">
                        @foreach ($items as $item)
                            <label wire:key="item-{{ md5($item['key']) }}" style="display:grid;grid-template-columns:auto 1fr;gap:.5rem;border-top:1px solid rgba(128,128,128,.2);padding-top:.5rem;">
                                <x-filament::input.checkbox wire:model.live="selected" value="{{ $item['key'] }}" />
                                <span style="display:grid;gap:.25rem;min-width:0;">
                                    <span style="font-size:.875rem;opacity:.85;">{{ $item['record'] }} — {{ $item['field'] }} ({{ $item['locale'] === 'en' ? 'انگلیسی' : 'فارسی' }}) — {{ $item['count'] }} مورد</span>
                                    <span dir="auto" style="overflow-wrap:anywhere;"><span style="opacity:.6;">قبل: </span>{!! str_replace(['⟦', '⟧'], ['<mark style="background:#fee2e2;">', '</mark>'], e($item['before'])) !!}</span>
                                    <span dir="auto" style="overflow-wrap:anywhere;"><span style="opacity:.6;">بعد: </span>{!! str_replace(['⟦', '⟧'], ['<mark style="background:#dcfce7;">', '</mark>'], e($item['after'])) !!}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                @endforeach
                <div style="margin-top:1rem;">
                    <x-filament::button color="danger" wire:click="execute"
                        wire:confirm="جایگزینی «{{ $find }}» با «{{ $replace }}» در فیلدهای انتخاب‌شده اجرا شود؟ برای خبرها نسخه‌ی تاریخچه ثبت می‌شود و بعداً با «برگرداندن این جایگزینی» قابل برگشت است.">
                        اجرای جایگزینی ({{ count($selected) + max(0, $preview['total_items'] - count($preview['items'])) }} فیلد)
                    </x-filament::button>
                </div>
            </fieldset>
        @endif

        <fieldset style="{{ $box }}">
            <legend style="font-weight:700;padding:0 .5rem;">اجراهای اخیر</legend>
            @forelse ($this->history() as $past)
                <div wire:key="run-{{ $past->id }}" style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:.5rem;border-top:1px solid rgba(128,128,128,.2);padding:.5rem 0;">
                    <span>#{{ $past->id }} — «{{ $past->find }}» ← «{{ $past->replace }}» — {{ $past->statusLabel() }} — {{ $past->changed }} فیلد — {{ $past->user?->name ?? '—' }} — {{ $this->formatTime($past->created_at) }}</span>
                    @if ($past->canBeReverted())
                        <x-filament::button size="xs" color="warning" wire:click="revert({{ $past->id }})"
                            wire:confirm="همه‌ی فیلدهایی که این اجرا عوض کرد به متن قبلی برگردند؟ فیلدی که بعداً دستی ویرایش شده دست نمی‌خورد.">
                            برگرداندن این جایگزینی
                        </x-filament::button>
                    @endif
                </div>
            @empty
                <p style="opacity:.75;">هنوز جایگزینی‌ای انجام نشده است.</p>
            @endforelse
        </fieldset>
    </div>
</x-filament-panels::page>
