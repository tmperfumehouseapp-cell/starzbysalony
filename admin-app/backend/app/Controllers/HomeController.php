<?php
/**
 * HomeController: home page placeholder + /_health diagnostics page.
 */

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Cache;
use App\Core\Database;
use App\Core\View;

final class HomeController
{
    private const EXPECTED_TABLES = 31;

    public function index(): void
    {
        echo View::render('home', ['title' => (string) config('app.name')]);
    }

    /**
     * Open:  /_health?key=<health_key from config.php>
     * Shows green/red checks so you can confirm the server is ready. Hidden without the key.
     */
    public function health(): void
    {
        Cache::skipPage();

        $key = (string) config('app.health_key', '');
        if ($key === '' || $key === 'CHANGE_ME_to_a_long_random_text'
            || !hash_equals($key, (string) ($_GET['key'] ?? ''))) {
            abort(404);
        }

        $checks = [];
        $add = static function (string $name, string $detail, bool $ok) use (&$checks): void {
            $checks[] = ['name' => $name, 'detail' => $detail, 'ok' => $ok];
        };

        $add('PHP version (need 8.1 or higher)', PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>='));
        foreach (['pdo_mysql', 'mbstring', 'curl', 'json', 'fileinfo', 'gd'] as $ext) {
            $add('PHP extension: ' . $ext, extension_loaded($ext) ? 'enabled' : 'MISSING', extension_loaded($ext));
        }
        $add('WebP image support (for fast images)', function_exists('imagewebp') ? 'available' : 'MISSING', function_exists('imagewebp'));

        foreach (['cache', 'logs'] as $dir) {
            $path = STORAGE_PATH . '/' . $dir;
            if (!is_dir($path)) {
                @mkdir($path, 0775, true);
            }
            $add('Folder writable: storage/' . $dir, is_writable($path) ? 'yes' : 'NO', is_writable($path));
        }

        $uploads = PUBLIC_PATH . '/uploads';
        if (!is_dir($uploads)) {
            @mkdir($uploads, 0775, true);
        }
        $add('Folder writable: uploads (product images)', is_writable($uploads) ? 'yes' : 'NO', is_writable($uploads));

        try {
            $tables = (int) Database::value(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
            $add('Database connection', 'connected to "' . config('db.name') . '"', true);
            $add(
                'Tables imported from schema.sql',
                $tables . ' found (expected ' . self::EXPECTED_TABLES . ')',
                $tables >= self::EXPECTED_TABLES
            );
        } catch (\Throwable $e) {
            $add('Database connection', 'FAILED: ' . $e->getMessage(), false);
        }

        echo View::render('health', [
            'title'  => 'Server health',
            'checks' => $checks,
        ]);
    }
}
