{{-- خبرهای زمان‌بندی‌شده‌ی امروز --}}
<x-filament-widgets::widget>
    <x-filament::section heading="زمان‌بندی‌شده‌های امروز" icon="heroicon-o-calendar-days">
        @if ($rows === [])
            <p class="ava-muted">امروز خبر زمان‌بندی‌شده‌ای نداریم.</p>
        @else
            <ul class="ava-rank" data-list="scheduled">
                @foreach ($rows as $row)
                    <li>
                        <span class="ava-rank__title">
                            @if ($row['url'])<a href="{{ $row['url'] }}">{{ $row['title'] }}</a>@else{{ $row['title'] }}@endif
                        </span>
                        <span class="ava-rank__views">ساعت {{ $row['time'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
