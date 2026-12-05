<?php
/**
 * Bootstrap: paths, autoloader, config, helpers, error handling.
 * Loaded first by public/index.php.
 */

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));          // .../backend
define('APP_PATH', BASE_PATH . '/app');
define('STORAGE_PATH', BASE_PATH . '/storage');
define('VIEW_PATH', APP_PATH . '/Views');

// ---------------------------------------------------------------------
// Autoloader:  App\Core\Router  ->  app/Core/Router.php
// ---------------------------------------------------------------------
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = APP_PATH . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// ---------------------------------------------------------------------
// Config
// ---------------------------------------------------------------------
/**
 * config('db.host')  /  config('cache.pages.ttl', 600)
 */
function config(string $key, mixed $default = null): mixed
{
    static $cfg = null;

    if ($cfg === null) {
        $file = BASE_PATH . '/config/config.php';
        if (!is_file($file)) {
            http_response_code(500);
            exit('config/config.php is missing. Copy config/config.sample.php to config/config.php and fill in your database details.');
        }
        $cfg = require $file;
    }

    $value = $cfg;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

// Web root = the folder that holds the frontend HTML files and /uploads.
// On Hostinger it is the folder ABOVE backend/. For local testing config.php can set 'paths' => ['web' => '...frontend'].
define('PUBLIC_PATH', rtrim((string) config('paths.web', dirname(BASE_PATH)), '/\\'));

date_default_timezone_set((string) config('app.timezone', 'Asia/Kolkata'));
mb_internal_encoding('UTF-8');

// ---------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------

/** Escape text for safe HTML output. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Absolute URL:  url('/products/abc')  */
function url(string $path = '/'): string
{
    return rtrim((string) config('app.url', ''), '/') . '/' . ltrim($path, '/');
}

/**
 * A redirect target that stays on this site: "/cart" yes; "//evil.com", "/\\evil.com", "https://..." or control characters no.
 * Browsers treat "/\\x" like "//x" (another website), so both slashes are refused.
 */
function local_path(string $to, string $fallback = '/'): string
{
    return preg_match('#^/(?![/\\\\])[^\x00-\x1f\x7f]*$#', $to) === 1 ? $to : $fallback;
}

/** The page the visitor came from, only when it is on this same site (else the fallback). */
function local_referer(string $fallback = '/'): string
{
    $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $p = parse_url($ref);
    if ($ref === '' || $host === '' || !is_array($p) || strcasecmp((string) ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : ''), $host) !== 0) {
        return $fallback;
    }
    return local_path(($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : ''), $fallback);
}

function redirect(string $to, int $code = 302): never
{
    header('Location: ' . $to, true, $code);
    exit;
}

function json_response(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * The visitor's real internet address. On the server, Varnish / nginx sit in front of PHP, so REMOTE_ADDR can be
 * 127.0.0.1 for everybody; then the right-most public address in X-Forwarded-For is used (the one our own proxy
 * added: a visitor can put fake addresses on the LEFT of that header, never on the right).
 */
function client_ip(): string
{
    static $ip = null;
    if ($ip !== null) {
        return $ip;
    }
    $public = static fn(string $x): bool => (bool) filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remote === '' || $public($remote)) {
        return $ip = $remote;
    }
    foreach (array_reverse(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))) as $x) {
        $x = trim($x);
        if ($public($x)) {
            return $ip = $x;
        }
    }
    $real = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
    return $ip = $public($real) ? $real : $remote;
}

/** client_ip() for rate limits: one IPv6 home / phone network (/64) counts as one address. */
function client_ip_bucket(): string
{
    $ip = client_ip();
    if (str_contains($ip, ':') && ($bin = @inet_pton($ip)) !== false) {
        return substr(bin2hex($bin), 0, 16) . '::/64';
    }
    return $ip;
}

/** Stop and show an error page (404 by default). Never page-cached. */
function abort(int $code = 404): never
{
    http_response_code($code);
    if ($code === 404) {
        echo \App\Core\View::render('404', ['title' => 'Page not found']);
    } else {
        echo 'Something went wrong. Please try again in a moment.';
    }
    exit;
}

function app_log(string $message): void
{
    $dir = STORAGE_PATH . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($dir . '/app.log', '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);
}

// ---------------------------------------------------------------------
// Errors
// ---------------------------------------------------------------------
$debug = (bool) config('app.debug', false);
error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');

set_exception_handler(static function (Throwable $e) use ($debug): void {
    app_log(get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    if ($debug) {
        echo '<pre style="padding:16px;font:13px/1.5 monospace">'
            . e(get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n\n" . $e->getTraceAsString())
            . '</pre>';
        return;
    }
    echo 'Something went wrong. Please try again in a moment.';
});

// Test site: tell search engines to stay away until launch
if (config('app.noindex', true) && !headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
}
