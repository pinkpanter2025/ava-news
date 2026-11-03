{{--
    نمودار ساده‌ی تاریخچه‌ی قیمت یک قلم (SVG خطی، بدون کتابخانه‌ی بیرونی) و جدول چند ثبت آخر.
    همه‌ی مقدارها با {{ }} escape می‌شوند. رنگ به‌تنهایی معنا نمی‌دهد: عدد و علامت تغییر در جدول آمده است.
--}}
@php
    use App\Support\PersianFormat;

    $count = count($series);
    $prices = array_column($series, 'price');
    $min = $count ? min($prices) : 0;
    $max = $count ? max($prices) : 0;
    $range = max($max - $min, 0.0001);
    $width = 600;
    $height = 180;
    $pad = 12;

    $points = [];
    foreach ($series as $index => $row) {
        $x = $count > 1 ? $pad + ($index * (($width - 2 * $pad) / ($count - 1))) : $width / 2;
        $y = $height - $pad - ((($row['price'] - $min) / $range) * ($height - 2 * $pad));
        $points[] = round($x, 1).','.round($y, 1);
    }
@endphp

<div class="space-y-3" dir="rtl">
    @if ($count === 0)
        <p>هنوز قیمتی برای این قلم ثبت نشده است.</p>
    @else
        <p class="text-sm">
            {{ PersianFormat::number($count) }} ثبت آخر —
            کمترین: {{ PersianFormat::number($min, 2) }}،
            بیشترین: {{ PersianFormat::number($max, 2) }} {{ $item->unit }}
        </p>

        <svg viewBox="0 0 {{ $width }} {{ $height }}" role="img" aria-label="نمودار تاریخچه قیمت {{ $item->getTranslation('name', 'fa') }}" class="w-full" style="direction:ltr;">
            <polyline fill="none" stroke="#f27420" stroke-width="2" points="{{ implode(' ', $points) }}" />
            @foreach ($points as $point)
                @php [$cx, $cy] = explode(',', $point); @endphp
                <circle cx="{{ $cx }}" cy="{{ $cy }}" r="3" fill="#f27420" />
            @endforeach
        </svg>

        <table class="w-full text-sm">
            <thead>
                <tr>
                    <th class="p-1 text-start">زمان</th>
                    <th class="p-1 text-start">قیمت</th>
                    <th class="p-1 text-start">تغییر</th>
                </tr>
            </thead>
            <tbody>
                @foreach (array_slice(array_reverse($series), 0, 15) as $row)
                    <tr class="border-t">
                        <td class="p-1">{{ PersianFormat::dateTime(\Illuminate\Support\Carbon::parse($row['at'])) }}</td>
                        <td class="p-1">{{ PersianFormat::number($row['price'], 2) }}</td>
                        <td class="p-1">
                            @if ($row['change'] === null)
                                —
                            @else
                                {{ $row['change'] > 0 ? '+' : ($row['change'] < 0 ? '−' : '') }}{{ PersianFormat::number(abs($row['change']), 2) }}٪
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
