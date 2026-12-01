{{--
    نوار سئوی زنده‌ی یک زبان: امتیاز ۰ تا ۱۰۰ با نوار رنگی و برچسب متنی (ضعیف، متوسط، خوب) و فهرست معیارها (✓ انجام‌شده، ✗ باقی‌مانده).
    رنگ به‌تنهایی معنا نمی‌دهد: برچسب متنی و علامت ✓/✗ همیشه هست. همه‌ی متن‌ها با {{ }} escape می‌شوند.
    استایل inline است چون CSS پنل از قبل ساخته شده و کلاس‌های دلخواه در آن نیست.
--}}
@php
    use App\Support\PersianFormat;
@endphp

<div dir="rtl" data-seo-bar="{{ $locale }}" data-seo-state="{{ $enabled && $report !== null ? 'ready' : 'disabled' }}" data-seo-scope="{{ $scope ?? '' }}" style="position:sticky;top:1rem;border:1px solid rgba(128,128,128,.35);border-radius:.5rem;padding:1rem;">
    <div style="font-weight:700;margin-bottom:.5rem;">
        سئوی {{ $locale === 'fa' ? 'فارسی' : 'انگلیسی' }}{{ filled($scope ?? null) ? ' · '.$scope : '' }}
    </div>

    @if (! $enabled || $report === null)
        <p style="font-size:.85rem;opacity:.8;">برای دیدن امتیاز سئوی انگلیسی، کلید «نسخه انگلیسی» را روشن کنید.</p>
    @else
        <div style="display:flex;justify-content:space-between;font-size:.9rem;margin-bottom:.25rem;">
            <span><strong>{{ PersianFormat::number($report->score) }}</strong> از ۱۰۰</span>
            <strong style="color:{{ $report->color() }};">{{ $report->label() }}</strong>
        </div>

        <div
            role="progressbar"
            aria-valuemin="0"
            aria-valuemax="100"
            aria-valuenow="{{ $report->score }}"
            aria-label="امتیاز سئو: {{ $report->label() }}"
            style="height:.6rem;background:rgba(128,128,128,.25);border-radius:999px;overflow:hidden;"
        >
            <div style="height:100%;width:{{ $report->score }}%;background:{{ $report->color() }};"></div>
        </div>

        <ul style="list-style:none;margin:.75rem 0 0;padding:0;font-size:.85rem;">
            @foreach ($report->checks as $check)
                <li style="margin-bottom:.5rem;" data-seo-check="{{ $check->key }}" data-passed="{{ $check->passed ? '1' : '0' }}">
                    <span aria-hidden="true" style="color:{{ $check->passed ? '#16a34a' : '#dc2626' }};font-weight:700;">{{ $check->passed ? '✓' : '✗' }}</span>
                    <span class="sr-only">{{ $check->passed ? 'انجام شد:' : 'باقی‌مانده:' }}</span>
                    {{ $check->message }}
                    @unless ($check->passed)
                        <div style="opacity:.75;margin-inline-start:1.1rem;">{{ $check->advice }}</div>
                    @endunless
                </li>
            @endforeach
        </ul>
    @endif
</div>
