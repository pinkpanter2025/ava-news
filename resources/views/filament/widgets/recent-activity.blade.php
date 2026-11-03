{{-- فعالیت اخیر کارکنان --}}
<x-filament-widgets::widget>
    <x-filament::section heading="فعالیت اخیر کارکنان" icon="heroicon-o-clock">
        @if ($rows === [])
            <p class="ava-muted">هنوز فعالیتی ثبت نشده است.</p>
        @else
            <ul class="ava-activity" data-list="activity">
                @foreach ($rows as $row)
                    <li>
                        <strong>{{ $row['who'] }}</strong>
                        <span>{{ $row['what'] }}</span>
                        <x-filament::badge color="gray">{{ $row['type'] }}</x-filament::badge>
                        <span class="ava-muted">{{ $row['when'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
