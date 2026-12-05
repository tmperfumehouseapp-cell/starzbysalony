<?php
/**
 * API entry point. The frontend HTML pages call this file and nothing else:
 *     POST/GET  /backend/api.php?a=<area>.<action>      e.g.  ?a=auth.login   ?a=import.run
 * Always answers JSON:  {"ok":true,"data":...}  or  {"ok":false,"error":"..."}
 */

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
// HTTPS only from now on for this browser (1 year). Sent only on https, so local testing over http is not affected.
if ((($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
    header('Strict-Transport-Security: max-age=31536000');
}

// Shiprocket auto-sync: runs after the answer is sent, at most once a minute (see Services/Shiprocket.php)
register_shutdown_function(static function (): void {
    try {
        \App\Services\Shiprocket::tick();
    } catch (\Throwable) {
    }
});
// Meta Conversions API: server-side Purchase, sent after the answer reached the customer (see Services/MetaCapi.php)
register_shutdown_function(static function (): void {
    try {
        \App\Services\MetaCapi::tick();
    } catch (\Throwable) {
    }
});
// "New order" notification on the owner's phone: sent after the answer reached the customer (see Services/OrderPush.php)
register_shutdown_function(static function (): void {
    try {
        \App\Services\OrderPush::tick();
    } catch (\Throwable) {
    }
});
// Payment safety net: a payment that is paid at Cashfree / PhonePe but has no order is found and made into the order (Services/PaymentWatch.php)
register_shutdown_function(static function (): void {
    try {
        \App\Services\PaymentWatch::tick();
    } catch (\Throwable) {
    }
});
// WhatsApp order message: sent after the answer reached the customer (see Services/WhatsAppOrders.php)
register_shutdown_function(static function (): void {
    try {
        \App\Services\WhatsAppOrders::tick();
    } catch (\Throwable) {
    }
});

\App\Api\Dispatcher::run();
