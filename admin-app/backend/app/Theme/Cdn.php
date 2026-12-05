<?php
/**
 * Cdn: answers every /cdn/... address of the website.
 *   /cdn/assets/NAME                 files of the live theme (css, js, svg)       (normally Apache serves the copy made at build time)
 *   /cdn/compiled_assets/styles.css  the CSS of all {% stylesheet %} tags
 *   /cdn/compiled_assets/scripts.js  the JS of all {% javascript %} tags
 *   /cdn/shop/files/NAME?width=360   pictures uploaded in Shopify "Content > Files" (logo ...), pulled once, then kept here
 *   /cdn/img/<path>?width=360        product pictures under /uploads, resized on demand
 *   /cdn/fonts/fredoka_n4.woff2      theme fonts, pulled once from Google Fonts
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Database;

final class Cdn
{
    private const IMG_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'avif', 'ico'];
    private const MAX_FETCH = 25 * 1024 * 1024;

    public function __construct(private ThemeFiles $files, private string $cacheDir)
    {
    }

    private static function storage(string $sub): string
    {
        $d = BASE_PATH . '/storage/cdn/' . $sub;
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }
        return $d;
    }

    /** Sends the answer and returns true when the address belongs to /cdn. */
    public function serve(string $uri, string $method = 'GET'): bool
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '';
        if (!str_starts_with($path, '/cdn/')) {
            return false;
        }
        parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $q);
        $file = null;
        // videos uploaded in Shopify (/cdn/shop/videos/c/vp/...): since the domain moved here, they are sent on to Shopify's
        // public video server, which keeps them at /videos/c/vp/... (same file name and query)
        if (preg_match('#^/cdn/shop(/videos/[A-Za-z0-9_./\-]+)$#', $path, $vm) && !str_contains($path, '..')) {
            // our own copy first (media/videos/, saved by the shopify-save tool, owner 2 Dec 2026: Shopify closes)
            if (is_file(PUBLIC_PATH . '/media/videos/' . basename($vm[1]))) {
                header('Cache-Control: public, max-age=604800');
                header('Location: /media/videos/' . basename($vm[1]), true, 301);
                return true;
            }
            $qs = (string) (parse_url($uri, PHP_URL_QUERY) ?? '');
            header('Cache-Control: public, max-age=86400');
            header('Location: https://cdn.shopify.com' . $vm[1] . ($qs !== '' ? '?' . $qs : ''), true, 302);
            return true;
        }

        if (preg_match('#^/cdn/(assets/[A-Za-z0-9_.\-]+|compiled_assets/(?:styles\.css|scripts\.js))$#', $path)) {
            $a = (new ThemeAssets($this->files, $this->cacheDir))->find($path);
            $file = $a;
        } elseif (preg_match('#^/cdn/shop/files/([A-Za-z0-9_.\-]+)$#', $path, $m)) {
            $file = $this->image($this->shopFile($m[1]), $q);
        } elseif (preg_match('#^/cdn/img/([A-Za-z0-9_./\-]+)$#', $path, $m) && !str_contains($m[1], '..')) {
            $orig = $this->localPicture($m[1]);
            $file = $orig !== null && $this->imageExt($orig) ? $this->image($orig, $q) : null;
        } elseif (preg_match('#^/cdn/fonts/([a-z0-9_]+)\.woff2$#', $path, $m)) {
            $f = $this->font($m[1]);
            $file = $f ? [$f, 'font/woff2'] : null;
        }

        if ($file === null || !is_file($file[0])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Not found';
            return true;
        }
        $this->send($file[0], $file[1], $method);
        return true;
    }

    private function send(string $file, string $mime, string $method): void
    {
        $mt = (int) filemtime($file);
        $size = (int) filesize($file);
        $etag = '"' . dechex($mt) . '-' . dechex($size) . '"';
        header('Content-Type: ' . $mime);
        header('Cache-Control: public, max-age=31536000, immutable');
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mt) . ' GMT');
        header('Vary: Accept');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            return;
        }
        header('Content-Length: ' . $size);
        if ($method !== 'HEAD') {
            readfile($file);
        }
    }

    private function imageExt(string $p): bool
    {
        return in_array(strtolower(pathinfo($p, PATHINFO_EXTENSION)), self::IMG_EXT, true);
    }

    /** @return array{0:string,1:string}|null */
    private function image(?string $orig, array $q): ?array
    {
        if ($orig === null || !is_file($orig)) {
            return null;
        }
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if ($ext === 'svg') {
            return [$orig, 'image/svg+xml'];
        }
        if ($ext === 'ico') {
            return [$orig, 'image/x-icon'];
        }
        $accept = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'image/webp');
        return ImageResizer::variant($orig, [
            'width' => (int) ($q['width'] ?? 0),
            'height' => (int) ($q['height'] ?? 0),
            'crop' => (string) ($q['crop'] ?? ''),
            'format' => (string) ($q['format'] ?? ''),
        ], $accept, self::storage('v'));
    }

    /**
     * The stored copy of a product/collection picture. When this server does not have the file yet
     * (fresh server, database copied from the old one), it is fetched once from the original address
     * kept in the database, saved under /uploads and used from then on.
     */
    private function localPicture(string $rel): ?string
    {
        $path = PUBLIC_PATH . '/uploads/' . $rel;
        if (is_file($path)) {
            return $path;
        }
        $web = '/uploads/' . $rel;
        $url = '';
        try {
            $url = (string) Database::value('SELECT src_original FROM product_images WHERE src_local = ? LIMIT 1', [$web]);
            if ($url === '') {
                $url = (string) Database::value('SELECT image_original FROM collections WHERE image_local = ? LIMIT 1', [$web]);
            }
        } catch (\Throwable) {
        }
        if ($url === '') {
            return null;
        }
        $raw = $this->get($url, 'image/*');
        if ($raw === null || @getimagesizefromstring($raw) === false) {
            return null;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $info = @getimagesizefromstring($raw);
        // the name says .webp but Shopify may hold a png/jpg: store real WebP so the name and the bytes agree
        if ($ext === 'webp' && ($info['mime'] ?? '') !== 'image/webp' && function_exists('imagewebp')) {
            $im = @imagecreatefromstring($raw);
            if ($im !== false) {
                imagealphablending($im, false);
                imagesavealpha($im, true);
                ob_start();
                imagewebp($im, null, 88);
                $webp = (string) ob_get_clean();
                imagedestroy($im);
                if ($webp !== '') {
                    $raw = $webp;
                }
            }
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $raw) === false) {
            return null;
        }
        rename($tmp, $path);
        return $path;
    }

    // ------------------------------------------------------------------ pictures from Shopify "Files"

    /** Where the Shopify CDN keeps this store's files, learned from any product picture: https://cdn.shopify.com/s/files/1/0123/4567 */
    private function shopifyPrefix(): ?string
    {
        static $p = false;
        if ($p !== false) {
            return $p;
        }
        $p = null;
        try {
            $u = (string) Database::value("SELECT src_original FROM product_images WHERE src_original LIKE 'https://cdn.shopify.com/s/files/%' LIMIT 1");
            if (preg_match('#^(https://cdn\.shopify\.com/s/files/1(?:/\d+)+)/(?:files|products)/#', $u, $m)) {
                $p = $m[1];
            }
        } catch (\Throwable) {
        }
        return $p;
    }

    public function shopFile(string $name): ?string
    {
        if (!$this->imageExt($name) && !str_ends_with(strtolower($name), '.mp4')) {
            return null;
        }
        $dir = self::storage('orig');
        $path = $dir . '/' . $name;
        if (is_file($path)) {
            return $path;
        }
        $prefix = $this->shopifyPrefix();
        if ($prefix === null) {
            return null;
        }
        $url = $prefix . '/files/' . rawurlencode($name);
        $raw = $this->get($url, 'image/*,video/*');
        if ($raw === null) {
            // not at the usual address: use the address Shopify gave us when the files were imported
            try {
                $alt = (string) Database::value('SELECT original_url FROM media_files WHERE filename = ? AND original_url IS NOT NULL LIMIT 1', [$name]);
            } catch (\Throwable) {
                $alt = '';
            }
            $raw = $alt !== '' ? $this->get($alt, 'image/*,video/*') : null;
        }
        if ($raw === null) {
            app_log('cdn.shopfile.fail ' . $name . ' (tried ' . $url . ')');
            return null;
        }
        $isMedia = str_ends_with(strtolower($name), '.svg') ? str_contains(substr($raw, 0, 500), '<svg') : (@getimagesizefromstring($raw) !== false || str_ends_with(strtolower($name), '.mp4'));
        if (!$isMedia) {
            return null;
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $raw);
        rename($tmp, $path);
        return $path;
    }

    private function get(string $url, string $accept = '*/*', string $ua = ''): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (!in_array($host, ['cdn.shopify.com', 'fonts.googleapis.com', 'fonts.gstatic.com'], true) || !str_starts_with($url, 'https://')) {
            return null;
        }
        $buf = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: ' . $accept], CURLOPT_USERAGENT => $ua ?: 'TMStore/1.0',
            CURLOPT_WRITEFUNCTION => function ($c, string $chunk) use (&$buf): int {
                $buf .= $chunk;
                return strlen($buf) > self::MAX_FETCH ? -1 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $ok !== false && $code === 200 && $buf !== '' ? $buf : null;
    }

    // ------------------------------------------------------------------ fonts

    private function font(string $handle): ?string
    {
        if (!preg_match('/^([a-z0-9_]+)_([ni])([1-9])$/', $handle, $m)) {
            return null;
        }
        $path = self::storage('fonts') . '/' . $handle . '.woff2';
        if (is_file($path)) {
            return $path;
        }
        $family = str_replace(' ', '+', ucwords(str_replace('_', ' ', $m[1])));
        $weight = (int) $m[3] * 100;
        $spec = $m[2] === 'i' ? "ital,wght@1,{$weight}" : "wght@{$weight}";
        $css = $this->get('https://fonts.googleapis.com/css2?family=' . $family . ':' . $spec . '&display=swap', 'text/css',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36');
        if ($css === null || !preg_match('#/\* latin \*/\s*@font-face\s*\{[^}]*?src:\s*url\((https://fonts\.gstatic\.com/[^)]+\.woff2)\)#s', $css, $mm)) {
            return null;
        }
        $raw = $this->get($mm[1], 'font/woff2,*/*');
        if ($raw === null || substr($raw, 0, 4) !== 'wOF2') {
            return null;
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $raw);
        rename($tmp, $path);
        return $path;
    }
}