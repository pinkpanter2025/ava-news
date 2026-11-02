{{--
    لوگوی پنل: نشانه موج (پنج میله) + نام سایت.
    نام با {{ }} چاپ می‌شود تا escape شود؛ مقدار از تنظیمات قابل ویرایش در پنل می‌آید و نباید بتواند HTML تزریق کند (XSS).
    رنگ‌ها در brand-styles.blade.php هستند (CSS پنل از پیش ساخته شده و کلاس‌های دلخواه Tailwind در آن نیست).
--}}
<span class="ava-logo" role="img" aria-label="{{ $firstWord }}{{ $restOfName !== '' ? ' '.$restOfName : '' }}">
    <span class="ava-logo__wave" aria-hidden="true">
        @foreach ([13, 25, 36, 21, 11] as $barHeight)
            <span class="ava-logo__bar" style="height: {{ $barHeight }}px"></span>
        @endforeach
    </span>
    <span class="ava-logo__text" aria-hidden="true">
        <span class="ava-logo__first">{{ $firstWord }}</span>@if ($restOfName !== '')
            <span class="ava-logo__rest">{{ $restOfName }}</span>
        @endif
    </span>
</span>
