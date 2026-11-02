{{-- وضعیت سرویس‌ها: هر مورد هم رنگ دارد هم برچسب متنی (دسترس‌پذیری) --}}
<x-filament-widgets::widget>
    <x-filament::section heading="وضعیت سرویس‌ها">
        <x-slot name="afterHeader">
            <x-filament::badge :color="$overall->color()">وضعیت کلی: {{ $overall->overallLabel() }}</x-filament::badge>
        </x-slot>

        <ul class="grid gap-4 md:grid-cols-2">
            @foreach ($services as $service)
                <li class="rounded-lg border border-gray-200 p-3 dark:border-white/10" data-service="{{ $service['key'] }}">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold">{{ $service['label'] }}</span>
                        <x-filament::badge :color="$service['health']->color()">{{ $service['health']->label() }}</x-filament::badge>
                    </div>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $service['summary'] }}</p>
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
