<?php
/**
 * Cache: file-based, no extra server software needed.
 *
 * 1) DATA cache   - Cache::remember('top20', 300, fn() => Database::all(...));
 * 2) PAGE cache   - whole HTML pages are saved and served without touching PHP logic or MySQL.
 *                   Ad-tracking parameters (utm_*, fbclid, gclid ...) are ignored in the page key,
 *                   so traffic from Meta/Google ads shares one cached copy.
 *
 * A page that must never be cached (cart, checkout, account, admin) calls Cache::skipPage().
 * After any product/collection/section edit in admin, call Cache::flush('pages').
 */

declare(strict_types=1);

namespace App\Core;

final class Cache
{
    private static bool $skipPage = false;

    private const IGNORED_QUERY = [
        'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
        'fbclid', 'gclid', 'gbraid', 'wbraid', 'msclkid', 'ttclid', 'ref', 'srsltid', '_ga', '_gl', 'igshid', 'gad_source', 'gad_campaignid', 'dclid', 'twclid', 'li_fat_id',
    ];

    // ---------------- data cache ----------------

    public static function get(string $key): mixed
    {
        $raw = self::read('data', $key);
        if ($raw === null) {
            return null;
        }
        return unserialize($raw, ['allowed_classes' => false]);
    }

    public static function put(string $key, mixed $value, int $ttl = 3600): void
    {
        self::write('data', $key, serialize($value), $ttl);
    }

    public static function forget(string $key): void
    {
        @unlink(self::file('data', $key));
    }

    public static function remember(string $key, int $ttl, callable $fn): mixed
    {
        $hit = self::get($key);
        if ($hit !== null) {
            return $hit;
        }
        $value = $fn();
        if ($value !== null) {
            self::put($key, $value, $ttl);
        }
        return $value;
    }

    /** Delete cached files. flush('pages') = all pages, flush('data') = data, flush() = everything. */
    public static function flush(string $bucket = ''): void
    {
        $root = STORAGE_PATH . '/cache' . ($bucket !== '' ? '/' . $bucket : '');
        if (!is_dir($root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'cache') {
                @unlink($f->getPathname());
            }
        }
    }

    // ---------------- page cache ----------------

    /** Call from any controller whose page must not be cached. */
    public static function skipPage(): void
    {
        self::$skipPage = true;
    }

    public static function pageSkipped(): bool
    {
        return self::$skipPage;
    }

    /**
     * The page address query as one cache key part. $_GET cannot be used: PHP keeps only the LAST of repeated names
     * (?filter.p.m.custom.gender=Female&filter.p.m.custom.gender=Male) and every filter page would share one saved copy.
     * @return array{_q:string}
     */
    public static function queryKey(string $rawQuery): array
    {
        $pairs = [];
        foreach (explode('&', $rawQuery) as $kv) {
            if ($kv === '') {
                continue;
            }
            $name = strtolower(urldecode(explode('=', $kv, 2)[0]));
            if (in_array($name, self::IGNORED_QUERY, true)) {
                continue;
            }
            $pairs[] = $kv;
        }
        sort($pairs);
        return ['_q' => implode('&', $pairs)];
    }

    /**
     * May this page address be SAVED? Only when every query name is one the theme really uses (page, sort, search,
     * filters, sections, variant). Made-up names (?x=123) are still shown, but never saved: otherwise anyone could
     * fill the disk and force full page builds with endless random addresses.
     */
    public static function pageCacheable(array $query): bool
    {
        foreach (explode('&', (string) ($query['_q'] ?? '')) as $kv) {
            if ($kv === '') {
                continue;
            }
            $name = strtolower(urldecode(explode('=', $kv, 2)[0]));
            if (!preg_match('/^(page|sort_by|q|type|view|variant|section_id|sections|options\[[^\]]*\]|filter\.[a-z0-9_.\-]+)$/', $name)) {
                return false;
            }
        }
        return true;
    }

    public static function pageKey(string $path, array $query): string
    {
        foreach (self::IGNORED_QUERY as $k) {
            unset($query[$k]);
        }
        ksort($query);
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        return $host . '|' . $path . '|' . http_build_query($query);
    }

    public static function getPage(string $path, array $query): ?string
    {
        return self::read('pages', self::pageKey($path, $query));
    }

    public static function putPage(string $path, array $query, string $html, int $ttl): void
    {
        self::write('pages', self::pageKey($path, $query), $html, $ttl);
    }

    // ---------------- storage ----------------

    private static function file(string $bucket, string $key): string
    {
        $h = sha1($key);
        return STORAGE_PATH . '/cache/' . $bucket . '/' . substr($h, 0, 2) . '/' . $h . '.cache';
    }

    /** File format: first line = expiry timestamp, rest = content. */
    private static function read(string $bucket, string $key): ?string
    {
        $file = self::file($bucket, $key);
        if (!is_file($file)) {
            return null;
        }
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return null;
        }
        $expires = (int) trim((string) fgets($fh));
        if ($expires < time()) {
            fclose($fh);
            @unlink($file);
            return null;
        }
        $content = stream_get_contents($fh);
        fclose($fh);
        return $content === false ? null : $content;
    }

    private static function write(string $bucket, string $key, string $content, int $ttl): void
    {
        $file = self::file($bucket, $key);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return; // cache is best-effort: never break the site because of it
        }
        if (random_int(1, 200) === 1) {
            self::sweep($bucket);                                    // now and then: remove old files nobody asked for again
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, (time() + $ttl) . "\n" . $content, LOCK_EX) !== false) {
            @rename($tmp, $file); // atomic: visitors never see a half-written file
        } else {
            @unlink($tmp);
        }
    }

    /** Delete the expired files of one of the 256 sub-folders (picked at random), so the cache cannot grow forever. */
    private static function sweep(string $bucket): void
    {
        $dir = STORAGE_PATH . '/cache/' . $bucket . '/' . bin2hex(random_bytes(1));
        $now = time();
        foreach (glob($dir . '/*.cache') ?: [] as $f) {
            $fh = @fopen($f, 'rb');
            if ($fh === false) {
                continue;
            }
            $expires = (int) trim((string) fgets($fh));
            fclose($fh);
            if ($expires < $now) {
                @unlink($f);
            }
        }
        foreach (glob($dir . '/*.tmp') ?: [] as $f) {
            if (@filemtime($f) < $now - 3600) {
                @unlink($f);                                         // half-written leftovers from a crash
            }
        }
    }
}
