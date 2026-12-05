<?php
/**
 * Command-line importer (optional; the /admin/import page does the same thing).
 *
 *   php bin/import.php            run / continue the import until finished
 *   php bin/import.php status     show progress only
 *   php bin/import.php reset      start over from the beginning (imported data stays)
 *   php bin/import.php retry      put failed images back in the queue
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\ShopifyImporter;

$cmd = $argv[1] ?? 'run';
$imp = new ShopifyImporter();

if ($cmd === 'status') {
    $r = $imp->status();
    echo $r['label'] . ' - ' . $r['detail'] . PHP_EOL . json_encode($r['counts']) . PHP_EOL;
    exit(0);
}
if ($cmd === 'reset') {
    $imp->reset();
    echo "Progress reset.\n";
    exit(0);
}
if ($cmd === 'retry') {
    echo $imp->retryFailedImages() . " images put back in the queue.\n";
    exit(0);
}

@set_time_limit(0);
$last = '';
while (true) {
    $r = $imp->run();
    if (!empty($r['error'])) {
        fwrite(STDERR, 'ERROR: ' . $r['error'] . PHP_EOL);
        exit(1);
    }
    $line = $r['label'] . ' - ' . $r['detail'];
    if ($line !== $last) {
        echo $line . PHP_EOL;
        $last = $line;
    }
    if (!empty($r['finished'])) {
        echo json_encode($r['counts']) . PHP_EOL . "Done.\n";
        exit(0);
    }
    if (!empty($r['busy'])) {
        sleep(3);
    }
}
