<?php

declare(strict_types=1);
use AvaAi\App;
use AvaAi\Config;
use AvaAi\Store;

/**
 * بارگذار ساده‌ی کلاس‌های سرویس (بدون composer)؛ هر دو نقطه‌ی ورود (وب و worker) از همین استفاده می‌کنند.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'AvaAi\\';

    if (str_starts_with($class, $prefix)) {
        $file = __DIR__.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

return static function (): App {
    $base = dirname(__DIR__);
    $config = Config::fromEnvironment($base);
    $database = $config->get('DB_PATH', $base.'/storage/jobs.sqlite');

    return new App($config, new Store($database));
};
