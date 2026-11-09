<?php

declare(strict_types=1);
use AvaAi\ClientIp;

/**
 * نقطه‌ی ورود وب سرویس هوش مصنوعی.
 * توسعه: php -S 127.0.0.1:8090 -t ai-service/public (از ریشه‌ی پروژه)
 */
$factory = require dirname(__DIR__).'/src/bootstrap.php';
$app = $factory();

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
    }
}

// سقف حجم بدنه (۲ مگابایت): خبر خام بزرگ‌تر از این معنا ندارد
$body = (string) file_get_contents('php://input', false, null, 0, 2_097_152);

[$status, $payload] = $app->handle(
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string) ($_SERVER['REQUEST_URI'] ?? '/'),
    $headers,
    $body,
    // پشت proxy، IP واقعی فقط از proxyهای مورد اعتماد (TRUSTED_PROXIES) پذیرفته می‌شود
    ClientIp::resolve((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $headers, $app->config()),
);

http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
echo json_encode($payload, JSON_UNESCAPED_UNICODE);
