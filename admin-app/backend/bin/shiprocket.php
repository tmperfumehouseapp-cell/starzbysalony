<?php
/**
 * Shiprocket sync from a cron job (optional: the website already runs it about once a minute while people use it).
 *     php backend/bin/shiprocket.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

$r = \App\Services\Shiprocket::run(50, in_array('--track', $argv, true));
echo date('Y-m-d H:i:s') . ' sent ' . $r['sent'] . ', failed ' . $r['failed'] . ', cancelled ' . $r['cancelled'] . ', tracked ' . $r['tracked'] . PHP_EOL;
foreach ($r['errors'] as $e) {
    echo '  ' . $e . PHP_EOL;
}
