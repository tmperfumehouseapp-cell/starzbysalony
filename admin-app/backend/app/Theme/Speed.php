<?php
/**
 * Speed: the "make every page lighter and snappier" helpers of the public website.
 *
 *  - local fonts    Google Fonts stylesheets are saved on your server once and served from /tm-speed/gf...
 *  - local images   pictures from Shopify's "Files" (cdn.shopify.com/.../files/NAME) are saved on your server, resized, WebP
 *  - small script   /tm-speed/s (the file speed.js): fills the cart count on saved pages, "Show all" for long filter lists
 *  - prerender      (off by default) Chrome opens the next page in the background when a finger touches a link
 *  - settings       saved in site_settings as speed.NAME; change them with the control address below
 *
 * Safe by design: a font or picture is only switched to your server AFTER it was saved there. Until then the page keeps
 * using the old address, so nothing can break. Saving happens in the background after the visitor already got the page.
 *
 * Control addresses (they need   key = health_key from backend/config/config.php):
 *   /tm-speed/status?key=KEY                     shows every switch
 *   /tm-speed/set?key=KEY&name=prerender&value=1 changes a switch
 *   /tm-speed/warm?key=KEY                       saves all fonts and pictures now (instead of waiting for visitors) and clears the page cache
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Cache;
use App\Core\Database;

final class Speed
{
    /** switch => default */
    public const DEFAULTS = [
        'strip_gokwik' => '1',   // remove the GoKwik scripts (your own checkout replaces them)
        'lean_filters' => '1',   // long filter lists show the first 24 values + a "Show all" button
        'local_fonts'  => '1',   // Google Fonts from your server
        'local_images' => '1',   // Shopify "Files" pictures from your server
        'cart_cache'   => '1',   // visitors with a cart also get the saved (fast) page; the cart count is filled in by script
        'prerender'    => '0',   // Chrome opens the next page in the background
        's_maxage'     => '900', // seconds Varnish may keep a page (admin changes clear it at once)
    ];

    public const LEAN_LIMIT = 24;

    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
    private const IMG_RE = '#https://cdn\.shopify\.com/s/files/1/\d+/\d+/\d+/files/([A-Za-z0-9_.\-]+)(\?[^"\'\s)<>\\\\]*)?#';
    private const FONT_RE = '#https://fonts\.googleapis\.com/css2\?([^"\'\s)<>\\\\]+)#';

    /** @var array<string,?string> */
    private static array $cfg = [];
    /** @var array<string,true> */
    private static array $fontQueue = [];
    /** @var array<string,true> */
    private static array $imageQueue = [];

    // ------------------------------------------------------------------ switches

    public static function value(string $name): string
    {
        $key = 'speed.' . $name;
        if (!array_key_exists($key, self::$cfg)) {
            try {
                $v = Database::value('SELECT svalue FROM site_settings WHERE skey = ?', [$key]);
            } catch (\Throwable) {
                $v = null;
            }
            self::$cfg[$key] = $v === null || $v === false ? null : (string) $v;
        }
        return self::$cfg[$key] ?? (self::DEFAULTS[$name] ?? '0');
    }

    /** All switches with their current values (for the admin screen). */
    public static function switches(): array
    {
        $o = [];
        foreach (self::DEFAULTS as $k => $d) {
            $o[$k] = self::value($k);
        }
        return $o;
    }

    /** Saves the switches the admin screen sent, then clears the page cache so the change shows at once. */
    public static function apply(array $in): void
    {
        foreach (self::DEFAULTS as $k => $d) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $v = $k === 's_maxage' ? (string) max(60, min(86400, (int) $in[$k])) : (!empty($in[$k]) && (string) $in[$k] !== '0' ? '1' : '0');
            self::save($k, $v);
        }
        Cache::flush('pages');
        \App\Services\Varnish::purge();
    }

    /** How many fonts and pictures are saved on this server. */
    public static function stats(): array
    {
        $css = glob(self::dir() . '/*.css') ?: [];
        $woff = glob(self::dir() . '/*.woff2') ?: [];
        $img = glob(BASE_PATH . '/storage/cdn/orig/*') ?: [];
        return ['font_sheets' => count($css), 'font_files' => count($woff), 'pictures' => count($img)];
    }

    private static function save(string $name, string $val): void
    {
        $key = 'speed.' . $name;
        Database::execute('INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', [$key, $val]);
        self::$cfg[$key] = $val;
    }

    public static function on(string $name): bool
    {
        return self::value($name) === '1';
    }

    /** Seconds Varnish may keep a page. */
    public static function sMaxAge(): int
    {
        return max(60, min(86400, (int) self::value('s_maxage')));
    }

    private static function dir(string $sub = ''): string
    {
        $d = BASE_PATH . '/storage/cdn/gf' . ($sub !== '' ? '/' . $sub : '');
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }
        return $d;
    }

    // ------------------------------------------------------------------ the page filter

    /** Runs once when a page is built (before it is saved in the page cache). */
    public static function filter(string $html): string
    {
        if (!str_contains($html, '</body>') || stripos($html, '<head') === false) {
            return $html;
        }
        if (self::on('local_fonts') && str_contains($html, 'fonts.googleapis.com/css2?')) {
            $html = (string) preg_replace_callback(self::FONT_RE, static function (array $m): string {
                $q = str_replace('&amp;', '&', $m[1]);
                if (is_file(self::dir() . '/' . md5($q) . '.css')) {
                    return '/tm-speed/gf?' . $m[1];
                }
                self::allowFont($q);
                self::$fontQueue[$q] = true;
                return $m[0];                         // not saved yet: keep Google's address for now
            }, $html);
            if (!str_contains($html, 'https://fonts.googleapis.com/')) {
                $html = (string) preg_replace('#<link\b[^>]*\brel=["\']preconnect["\'][^>]*\bhref=["\']https://fonts\.(?:googleapis|gstatic)\.com/?["\'][^>]*>\s*#i', '', $html);
                $html = (string) preg_replace('#<link\b[^>]*\bhref=["\']https://fonts\.(?:googleapis|gstatic)\.com/?["\'][^>]*\brel=["\']preconnect["\'][^>]*>\s*#i', '', $html);
            }
        }
        $html = self::localFiles($html);

        $tail = '<script src="/tm-speed/s?v=' . (int) @filemtime(__DIR__ . '/speed.js') . '" defer></script>';
        if (self::on('prerender')) {
            $tail .= '<script type="speculationrules">' . json_encode([
                'prerender' => [[
                    'where' => ['and' => [
                        ['href_matches' => '/*'],
                        ['not' => ['href_matches' => ['/cart', '/cart/*', '/checkout', '/checkout/*', '/tm-*', '/account*', '/cdn/*', '/backend/*', '/discount/*', '/search*', '/*logout*', '/*.json', '/*.js']]],
                        ['not' => ['selector_matches' => '[rel~=nofollow], [data-no-prefetch], [download], [target=_blank]']],
                    ]],
                    'eagerness' => 'conservative',
                ]],
            ], JSON_UNESCAPED_SLASHES) . '</script>';
        }
        $pos = strripos($html, '</body>');
        return substr($html, 0, $pos) . $tail . substr($html, $pos);
    }


    /**
     * Shopify "Files" addresses (https://cdn.shopify.com/s/files/.../files/NAME) -> our copy /cdn/shop/files/NAME when it is
     * saved (backend/storage/cdn/orig); a missing one is saved in the background and switched next time.
     * Used for the theme pages and, since 2 Dec 2026 (Shopify closes), for the /store pages too (the theme popups in them).
     */
    public static function localFiles(string $html): string
    {
        if (!self::on('local_images') || !str_contains($html, 'cdn.shopify.com/s/files/')) {
            return $html;
        }
        $orig = BASE_PATH . '/storage/cdn/orig/';
        $html = (string) preg_replace_callback(self::IMG_RE, static function (array $m) use ($orig): string {
            $name = $m[1];
            if (!preg_match('/\.(jpe?g|png|webp|gif|avif)$/i', $name)) {
                return $m[0];
            }
            if (!is_file($orig . $name)) {
                self::$imageQueue[$name] = true;     // save it in the background, switch next time
                return $m[0];
            }
            $keep = [];
            if (!empty($m[2])) {
                parse_str(html_entity_decode(substr($m[2], 1)), $q);
                foreach (['width', 'height', 'crop'] as $k) {
                    if (isset($q[$k]) && is_string($q[$k]) && preg_match('/^[a-z0-9,]{1,12}$/i', $q[$k])) {
                        $keep[] = $k . '=' . $q[$k];
                    }
                }
            }
            return '/cdn/shop/files/' . $name . ($keep ? '?' . implode('&', $keep) : '');
        }, $html);
        return $html;
    }

    // ------------------------------------------------------------------ background saving

    /** Called when the page was already sent: saves the fonts and pictures the page asked for. */
    public static function after(): void
    {
        if (!self::$fontQueue && !self::$imageQueue) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        $lock = @fopen(self::dir() . '/.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;                                  // another visitor's request is already doing it
        }
        @set_time_limit(60);
        $t = time();
        try {
            foreach (array_keys(self::$fontQueue) as $q) {
                if (time() - $t > 40) {
                    break;
                }
                self::buildFont($q);
            }
            foreach (array_keys(self::$imageQueue) as $name) {
                if (time() - $t > 40) {
                    break;
                }
                self::mirrorImage($name);
            }
        } catch (\Throwable $e) {
            app_log('speed.after ' . $e->getMessage());
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    // ------------------------------------------------------------------ fonts

    /** Only stylesheets that our own pages asked for may be built (nobody can use the address to download random fonts). */
    private static function allowFont(string $q): void
    {
        static $seen = [];
        $k = md5($q);
        if (isset($seen[$k])) {
            return;
        }
        $seen[$k] = true;
        $f = self::dir() . '/allowed.txt';
        $have = is_file($f) ? (string) file_get_contents($f) : '';
        if (!str_contains($have, $k)) {
            @file_put_contents($f, $k . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    private static function fontAllowed(string $q): bool
    {
        $f = self::dir() . '/allowed.txt';
        return is_file($f) && str_contains((string) file_get_contents($f), md5($q));
    }

    /** Saves one Google Fonts stylesheet and its font files here. Returns true when it is ready. */
    public static function buildFont(string $q): bool
    {
        $file = self::dir() . '/' . md5($q) . '.css';
        if (is_file($file)) {
            return true;
        }
        $css = self::http('https://fonts.googleapis.com/css2?' . $q, 'text/css');
        if ($css === null) {
            return false;
        }
        $local = self::localizeCss($css, static fn(string $url): ?string => self::downloadFont($url));
        if ($local === null) {
            return false;
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $local);
        rename($tmp, $file);
        return true;
    }

    /**
     * Replaces every Google font file in a stylesheet with a saved copy. $save gets the Google address and returns the
     * file name it saved under (or null when it could not). Returns null when any font file failed.
     * @param callable(string):?string $save
     */
    public static function localizeCss(string $css, callable $save): ?string
    {
        $failed = false;
        $out = preg_replace_callback('#url\((["\']?)(https://fonts\.gstatic\.com/[^)"\']+)\1\)#', static function (array $m) use ($save, &$failed): string {
            $name = $save($m[2]);
            if ($name === null) {
                $failed = true;
                return $m[0];
            }
            return 'url(/tm-speed/gf/' . preg_replace('/\.woff2$/', '', $name) . ')';
        }, $css);
        if ($failed || $out === null || !str_contains($out, '@font-face')) {
            return null;
        }
        return $out;
    }

    private static function downloadFont(string $url): ?string
    {
        if (!preg_match('#^https://fonts\.gstatic\.com/[A-Za-z0-9_./\-]+\.woff2$#', $url)) {
            return null;
        }
        $name = sha1($url) . '.woff2';
        $path = self::dir() . '/' . $name;
        if (is_file($path)) {
            return $name;
        }
        $raw = self::http($url, 'font/woff2,*/*');
        if ($raw === null || substr($raw, 0, 4) !== 'wOF2') {
            return null;
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $raw);
        rename($tmp, $path);
        return $name;
    }

    private static function http(string $url, string $accept): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (!in_array($host, ['fonts.googleapis.com', 'fonts.gstatic.com'], true) || !str_starts_with($url, 'https://') || !function_exists('curl_init')) {
            return null;
        }
        $buf = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: ' . $accept], CURLOPT_USERAGENT => self::UA,
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$buf): int {
                $buf .= $chunk;
                return strlen($buf) > 6 * 1024 * 1024 ? -1 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $ok !== false && $code === 200 && $buf !== '' ? $buf : null;
    }

    // ------------------------------------------------------------------ pictures

    public static function mirrorImage(string $name): bool
    {
        if (is_file(BASE_PATH . '/storage/cdn/orig/' . $name)) {
            return true;
        }
        $dir = ThemeBuilder::ensure();
        if ($dir === null) {
            return false;
        }
        $cdn = new Cdn(new ThemeFiles($dir, ThemeBuilder::cacheDir()), ThemeBuilder::cacheDir());
        return $cdn->shopFile($name) !== null;
    }

    // ------------------------------------------------------------------ addresses under /tm-speed/

    public static function handle(string $method, string $path): bool
    {
        if (!str_starts_with($path, '/tm-speed/') || !in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }
        try {
            if ($path === '/tm-speed/s' || $path === '/tm-speed/speed.js') {
                self::file(__DIR__ . '/speed.js', 'application/javascript; charset=utf-8', 'public, max-age=86400');
            }
            if ($path === '/tm-speed/gf' || $path === '/tm-speed/gf.css') {
                $q = str_replace('&amp;', '&', (string) ($_SERVER['QUERY_STRING'] ?? ''));
                if ($q === '' || strlen($q) > 900 || !str_starts_with($q, 'family=') || !preg_match('/^[A-Za-z0-9+:;,@.&=_%\-]+$/', $q)) {
                    self::text(404, 'Not found');
                }
                $f = self::dir() . '/' . md5($q) . '.css';
                if (!is_file($f)) {
                    // not saved yet (only possible right after a cache purge): try now, otherwise send the visitor to Google
                    if (!self::fontAllowed($q) || !self::buildFont($q)) {
                        header('Cache-Control: no-store');
                        header('Location: https://fonts.googleapis.com/css2?' . $q, true, 302);
                        exit;
                    }
                }
                self::file($f, 'text/css; charset=utf-8', 'public, max-age=604800', true);
            }
            if (preg_match('#^/tm-speed/gf/([a-f0-9]{40})(?:\.woff2)?$#', $path, $m)) {
                self::file(self::dir() . '/' . $m[1] . '.woff2', 'font/woff2', 'public, max-age=31536000, immutable');
            }
            if (in_array($path, ['/tm-speed/status', '/tm-speed/set', '/tm-speed/warm'], true)) {
                self::control($path);
            }
        } catch (\Throwable $e) {
            app_log('speed error: ' . $e->getMessage());
            self::text(500, 'Error');
        }
        self::text(404, 'Not found');
    }

    private static function control(string $path): never
    {
        $real = (string) config('app.health_key', '');
        $key = (string) ($_GET['key'] ?? '');
        if ($real === '' || str_starts_with($real, 'CHANGE_ME') || !hash_equals($real, $key)) {
            self::text(403, 'Forbidden');
        }
        if ($path === '/tm-speed/set') {
            $name = (string) ($_GET['name'] ?? '');
            $val = (string) ($_GET['value'] ?? '');
            if (!isset(self::DEFAULTS[$name]) || !preg_match('/^\d{1,6}$/', $val)) {
                self::text(422, 'Unknown switch or value. Switches: ' . implode(', ', array_keys(self::DEFAULTS)));
            }
            self::save($name, $val);
            Cache::flush('pages');
            \App\Services\Varnish::purge();
        }
        if ($path === '/tm-speed/warm') {
            self::text(200, self::warm());
        }
        $lines = [];
        foreach (self::DEFAULTS as $k => $d) {
            $lines[] = str_pad($k, 14) . ' = ' . self::value($k) . '   (default ' . $d . ')';
        }
        self::text(200, implode("\n", $lines));
    }

    /** Saves every font and picture the theme uses, then clears the page cache so the new addresses are used. */
    public static function warm(): string
    {
        @set_time_limit(280);
        $id = ThemeBuilder::liveId();
        $texts = $id === null ? [] : Database::all("SELECT content FROM theme_files WHERE theme_id = ? AND kind = 'text'", [$id]);
        $blob = '';
        foreach ($texts as $r) {
            $blob .= "\n" . (string) $r['content'];
        }
        $out = [];
        $fonts = [];
        if (preg_match_all(self::FONT_RE, $blob, $mm)) {
            foreach ($mm[1] as $q) {
                $fonts[str_replace('&amp;', '&', $q)] = true;
            }
        }
        $ok = 0;
        foreach (array_keys($fonts) as $q) {
            self::allowFont($q);
            $good = self::buildFont($q);
            $ok += $good ? 1 : 0;
            if (!$good) {
                $out[] = 'FONT FAILED  ' . substr($q, 0, 90);
            }
        }
        $out[] = 'Fonts: ' . $ok . ' of ' . count($fonts) . ' saved';
        $imgs = [];
        if (preg_match_all(self::IMG_RE, $blob, $mi)) {
            foreach ($mi[1] as $n) {
                if (preg_match('/\.(jpe?g|png|webp|gif|avif)$/i', $n)) {
                    $imgs[$n] = true;
                }
            }
        }
        $ok = 0;
        $t = time();
        foreach (array_keys($imgs) as $n) {
            if (time() - $t > 200) {
                $out[] = 'Stopped early (time). Run this address again to continue.';
                break;
            }
            $good = self::mirrorImage($n);
            $ok += $good ? 1 : 0;
            if (!$good) {
                $out[] = 'PICTURE FAILED  ' . $n;
            }
        }
        $out[] = 'Pictures: ' . $ok . ' of ' . count($imgs) . ' saved';
        Cache::flush('pages');
        \App\Services\Varnish::purge();
        $out[] = 'Page cache cleared.';
        return implode("\n", $out);
    }

    // ------------------------------------------------------------------ small senders

    private static function file(string $path, string $mime, string $cache, bool $css = false): never
    {
        if (!is_file($path)) {
            self::text(404, 'Not found');
        }
        $body = null;
        if ($css) {
            // stylesheets saved earlier may still point at ".woff2" addresses: the web server would answer those itself (404)
            $body = (string) preg_replace('#(/tm-speed/gf/[a-f0-9]{40})\.woff2#', '$1', (string) file_get_contents($path));
        }
        $etag = '"' . dechex((int) filemtime($path)) . '-' . dechex((int) filesize($path)) . ($css ? 'c' : '') . '"';
        header('Content-Type: ' . $mime);
        header('Cache-Control: ' . $cache);
        header('ETag: ' . $etag);
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            exit;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            if ($body !== null) {
                echo $body;
            } else {
                readfile($path);
            }
        }
        exit;
    }

    private static function text(int $code, string $msg): never
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $msg;
        exit;
    }
}