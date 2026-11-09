<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'en' ? 'ltr' : 'rtl' }}" @class(['dark' => ($appearance ?? 'light') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- حالت پیش‌فرض روشن است؛ فقط اگر کاربر قبلاً «سیستم» را انتخاب کرده باشد، ترجیح سیستم‌عامل اعمال می‌شود --}}
        {{-- nonce: CSP سایت فقط اسکریپت داخل صفحه‌ی دارای همین nonce را اجرا می‌کند (SecurityHeaders) --}}
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
            (function() {
                const appearance = '{{ $appearance ?? "light" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- رنگ پس‌زمینه‌ی اولیه تا پیش از بارگذاری CSS سوسو نزند --}}
        <style>
            html {
                background-color: #ffffff;
            }

            html.dark {
                background-color: #0b1220;
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        {{-- فونت وزیرمتن از خود سرور؛ بدون هیچ سرویس بیرونی.
             نسخه‌ی سبک (۶۳ کیلوبایت به‌جای ۱۱۱): فقط حروف فارسی/عربی، لاتین و علامت‌ها، وزن ۴۰۰ تا ۹۰۰.
             @font-face داخل صفحه است تا یک درخواست CSS اضافه نشود، و فایل فونت preload می‌شود تا متن زودتر با فونت درست دیده شود (swap). --}}
        <link rel="preload" href="/fonts/vazirmatn/Vazirmatn-Text.woff2" as="font" type="font/woff2" crossorigin>
        <style>
            @font-face {
                font-family: 'Vazirmatn';
                src: url('/fonts/vazirmatn/Vazirmatn-Text.woff2') format('woff2');
                font-weight: 400 900;
                font-style: normal;
                font-display: swap;
            }
        </style>

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        {{-- داده‌ی ساختاریافته (JSON-LD) سمت سرور چاپ می‌شود تا ربات‌ها بدون اجرای جاوااسکریپت هم ببینند --}}
        {!! app(\App\Services\Seo\SeoContext::class)->jsonLdScripts() !!}
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
