{{--
    استایل لوگو و کپچای پنل؛ یک بار در head چاپ می‌شود (نه داخل خود لوگو که در چند جای صفحه تکرار می‌شود).
    بدون فایل یا سرویس بیرونی. حالت تاریک Filament با کلاس dark روی html فعال می‌شود.
--}}
<style>
    .ava-logo { display: inline-flex; align-items: center; gap: 0.5rem; height: 100%; white-space: nowrap; }
    .ava-logo__wave { display: inline-flex; align-items: center; gap: 3px; }
    .ava-logo__bar { display: block; width: 6px; border-radius: 3px; background-color: #f27420; }
    .ava-logo__text { font-family: 'Vazirmatn', sans-serif; font-weight: 900; font-size: 1.5rem; line-height: 1; }
    .ava-logo__first { color: #13213f; }
    .ava-logo__rest { color: #f27420; }
    .dark .ava-logo__first { color: #ffffff; }

    .ava-captcha { display: flex; align-items: center; gap: 0.75rem; }
    .ava-captcha__image { border-radius: 0.5rem; border: 1px solid rgb(0 0 0 / 0.1); }
    .ava-captcha__refresh { font-size: 0.875rem; font-weight: 600; color: #f27420; cursor: pointer; }
    .ava-captcha__refresh:hover { text-decoration: underline; }
</style>
