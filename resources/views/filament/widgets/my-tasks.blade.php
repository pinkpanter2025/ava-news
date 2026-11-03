{{-- کارهای من: شمارنده‌ی زنده و لینک به فهرست فیلترشده؛ وضعیت هم رنگ دارد هم متن --}}
<x-filament-widgets::widget>
    <x-filament::section heading="کارهای من" icon="heroicon-o-clipboard-document-check">
        <ul class="ava-tasks">
            @foreach ($tasks as $task)
                <li data-task="{{ $task['key'] }}">
                    <{{ $task['url'] ? 'a' : 'div' }} @if ($task['url']) href="{{ $task['url'] }}" @endif class="ava-task ava-task--{{ $task['tone'] }}">
                        <span class="ava-task__dot" aria-hidden="true"></span>
                        <span class="ava-task__label">{{ $task['label'] }}</span>
                        <span class="ava-task__count">{{ $task['display'] }}</span>
                        <span class="ava-sr">{{ ['good' => 'وضعیت خوب', 'warn' => 'نیازمند توجه', 'bad' => 'نیازمند اقدام فوری'][$task['tone']] ?? '' }}</span>
                    </{{ $task['url'] ? 'a' : 'div' }}>
                </li>
            @endforeach
        </ul>
    </x-filament::section>
</x-filament-widgets::widget>
