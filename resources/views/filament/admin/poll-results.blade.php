{{-- نتایج نظرسنجی: هر گزینه با رأی، درصد و نوار. همه متن‌ها با {{ }} escape می‌شوند. --}}
<div class="space-y-3" dir="rtl">
    <p class="text-sm text-gray-600 dark:text-gray-300">
        مجموع آراء: <strong>{{ $total }}</strong>
    </p>

    @forelse ($options as $option)
        <div>
            <div class="mb-1 flex items-center justify-between text-sm">
                <span>{{ $option['title'] }}</span>
                <span class="text-gray-600 dark:text-gray-300">{{ $option['votes'] }} رأی ({{ $option['percent'] }}٪)</span>
            </div>
            <div class="h-3 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $option['percent_raw'] }}">
                <div class="h-3 rounded-full bg-primary-600" style="width: {{ $option['percent_raw'] }}%"></div>
            </div>
        </div>
    @empty
        <p class="text-sm text-gray-500">هنوز گزینه‌ای ثبت نشده است.</p>
    @endforelse
</div>
