<?php

declare(strict_types=1);

/**
 * worker سرویس: کارهای منتظر را یکی‌یکی انجام می‌دهد.
 * اجرا: php ai-service/bin/worker.php          (حلقه‌ی دائمی)
 *       php ai-service/bin/worker.php --once   (فقط تا خالی شدن صف؛ برای cron)
 */
$factory = require dirname(__DIR__).'/src/bootstrap.php';
$app = $factory();
$once = in_array('--once', $argv, true);
$lastMaintenance = 0;

do {
    if (time() - $lastMaintenance > 300) {
        $app->maintain();
        $lastMaintenance = time();
    }

    $worked = $app->work();

    if (! $worked && ! $once) {
        sleep(2);
    }
} while ($worked || ! $once);
