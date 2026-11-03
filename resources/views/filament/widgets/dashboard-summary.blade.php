{{-- کارت‌های خلاصه: عدد، درصد تغییر (با فلش، نه فقط رنگ)، روند ۷ روزه و رنگ وضعیت --}}
<x-filament-widgets::widget>
    <div class="ava-dash-cards">
        @foreach ($cards as $card)
            @php($tag = $card['url'] ? 'a' : 'div')
            <{{ $tag }} @if ($card['url']) href="{{ $card['url'] }}" @endif class="ava-card ava-card--{{ $card['tone'] }}" data-card="{{ $card['key'] }}">
                <span class="ava-card__icon"><x-filament::icon :icon="$card['icon']" class="h-6 w-6" /></span>
                <span class="ava-card__label">{{ $card['label'] }}{{ $card['suffix'] }}</span>
                <span class="ava-card__value">{{ $card['display'] }}</span>
                @if ($card['change_label'])
                    <span class="ava-card__change">{{ $card['change_label'] }}</span>
                @elseif ($card['key'] === 'visits' && $card['value'] === 0)
                    <span class="ava-card__change">داده‌ای ثبت نشده</span>
                @endif
                @if ($card['points'] !== '')
                    <svg class="ava-card__spark" viewBox="0 0 100 28" preserveAspectRatio="none" aria-hidden="true"><polyline points="{{ $card['points'] }}" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke" /></svg>
                    <span class="ava-sr">روند ۷ روز اخیر نمایش داده شده است.</span>
                @endif
            </{{ $tag }}>
        @endforeach
    </div>
</x-filament-widgets::widget>
