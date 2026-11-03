{{-- دسترسی سریع --}}
<x-filament-widgets::widget>
    <x-filament::section heading="دسترسی سریع" icon="heroicon-o-rocket-launch">
        <div class="ava-quick">
            @foreach ($links as $link)
                <a href="{{ $link['url'] }}" class="ava-quick__btn {{ $link['primary'] ? 'ava-quick__btn--primary' : '' }}">
                    <x-filament::icon :icon="$link['icon']" class="h-6 w-6" />
                    <span>{{ $link['label'] }}</span>
                </a>
            @endforeach
            @if ($links === [])
                <p class="ava-muted">میان‌بری برای نقش شما تعریف نشده است.</p>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
