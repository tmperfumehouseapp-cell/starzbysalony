<?php
/**
 * Server health page:  /backend/health.php?key=<health_key from config.php>
 * Green/red checks for PHP, extensions, folders and the database. Hidden without the key.
 */

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

(new \App\Controllers\HomeController())->health();
