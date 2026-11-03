{{-- پربازدیدترین خبرهای امروز و هفته --}}
<x-filament-widgets::widget>
    <x-filament::section heading="پربازدیدها" icon="heroicon-o-fire">
        @foreach (['today' => 'امروز', 'week' => '۷ روز اخیر'] as $key => $title)
            <h3 class="ava-subhead">{{ $title }}</h3>
            @if (${$key} === [])
                <p class="ava-muted">داده‌ای ثبت نشده</p>
            @else
                <ol class="ava-rank" data-list="{{ $key }}">
                    @foreach (${$key} as $row)
                        <li>
                            <span class="ava-rank__title">
                                @if ($row['url'])<a href="{{ $row['url'] }}">{{ $row['title'] }}</a>@else{{ $row['title'] }}@endif
                            </span>
                            <span class="ava-rank__views">{{ $row['display'] }} بازدید</span>
                        </li>
                    @endforeach
                </ol>
            @endif
        @endforeach
    </x-filament::section>
</x-filament-widgets::widget>
