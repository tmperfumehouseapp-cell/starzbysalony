<?php
/**
 * Public website entry. Every page address that is not a real file ends up here (see the .htaccess rules).
 *     /  /collections/x  /products/x  /pages/x  /cart  /search  /cdn/...
 */

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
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
// Abandoned checkout reminder on WhatsApp, a few minutes after the customer left the payment (see Services/AbandonedWa.php)
register_shutdown_function(static function (): void {
    try {
        \App\Services\AbandonedWa::tick();
    } catch (\Throwable) {
    }
});
// Follower numbers (Instagram, Facebook, YouTube) refreshed twice a day (see Services/SocialCounts.php)
register_shutdown_function(static function (): void {
    try {
        \App\Services\SocialCounts::tick();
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

\App\Theme\Front::run();
