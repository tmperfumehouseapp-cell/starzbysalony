<?php
/**
 * Shop analytics: the website sends one small note per page view and per WhatsApp tap (store/js/track.js).
 * Public, POST only, small body, bots skipped. Always answers 204 (never shows errors).
 */

declare(strict_types=1);

http_response_code(204);
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    exit;
}
$raw = (string) file_get_contents('php://input', false, null, 0, 4097);
if ($raw === '' || strlen($raw) > 4096) {
    exit;
}
try {
    require __DIR__ . '/app/bootstrap.php';
    $in = json_decode($raw, true);
    if (is_array($in)) {
        \App\Services\Analytics::record($in, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    }
} catch (\Throwable $e) {
    if (function_exists('app_log')) {
        app_log('t.php: ' . $e->getMessage());
    }
}
