<?php

use App\Services\FeatureService;
use App\Services\SettingService;

if (! function_exists('feature')) {
    /** میانبر سراسری: آیا ویژگی روشن است؟ مثال: feature('show_author') */
    function feature(string $key): bool
    {
        return app(FeatureService::class)->isEnabled($key);
    }
}

if (! function_exists('setting')) {
    /** میانبر سراسری: مقدار تنظیم سایت. مثال: setting('site_name', 'Ava') */
    function setting(string $key, mixed $default = null): mixed
    {
        return app(SettingService::class)->get($key, $default);
    }
}
