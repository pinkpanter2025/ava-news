{{-- سلامت سیستم: هر مورد هم رنگ دارد هم برچسب متنی (دسترس‌پذیری)؛ هزینه‌ی هوش مصنوعی نوار پیشرفت دارد --}}
<x-filament-widgets::widget>
    <x-filament::section heading="سلامت سیستم" icon="heroicon-o-heart">
        <x-slot name="afterHeader">
            <x-filament::badge :color="$overall->color()">وضعیت کلی: {{ $overall->overallLabel() }}</x-filament::badge>
        </x-slot>

        <ul class="grid gap-4 md:grid-cols-2">
            @foreach ($services as $service)
                <li class="ava-service ava-service--{{ $service['health']->color() }}" data-service="{{ $service['key'] }}">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold">{{ $service['label'] }}</span>
                        <x-filament::badge :color="$service['health']->color()">{{ $service['health']->label() }}</x-filament::badge>
                    </div>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $service['summary'] }}</p>
                    @if ($service['meter'] !== null)
                        <div class="ava-meter" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $service['meter'] }}" aria-label="{{ $service['label'] }}">
                            <div class="ava-meter__fill" style="width: {{ $service['meter'] }}%"></div>
                        </div>
                    @endif
                    @if ($service['details'] !== [])
                        <ul class="mt-2 list-disc ps-5 text-xs text-gray-500 dark:text-gray-400">
                            @foreach ($service['details'] as $detail)
                                <li>{{ $detail }}</li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
        </ul>
    </x-filament::section>
</x-filament-widgets::widget>
