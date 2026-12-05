<?php
/**
 * Is the shop up?  /backend/up.php  -> "OK" (200) when PHP and the database both work, "DOWN" (503) when not.
 * For the site-down alert (UptimeRobot): public, shows no details, never cached.
 */

declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex');

try {
    require __DIR__ . '/app/bootstrap.php';
    $ok = (int) \App\Core\Database::value('SELECT COUNT(*) FROM (SELECT 1 FROM products LIMIT 1) t') === 1;
} catch (\Throwable $e) {
    $ok = false;
    if (function_exists('app_log')) {
        app_log('up.php: ' . $e->getMessage());
    }
}
http_response_code($ok ? 200 : 503);
echo $ok ? 'OK' : 'DOWN';
