<?php
/**
 * ThemeBuilder: the live theme is stored in the database (Online Store > Themes). To render quickly it is written once to
 * backend/storage/theme/ as ordinary files; the public copies (assets, compiled CSS) go to /cdn/ so Apache serves them directly.
 * ensure() rebuilds by itself when the live theme or any of its files changed.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Database;
use App\Services\ThemeStore;

final class ThemeBuilder
{
    public static function dir(): string
    {
        return BASE_PATH . '/storage/theme';
    }

    public static function cacheDir(): string
    {
        return BASE_PATH . '/storage/compiled';
    }

    /** @return ?int id of the live theme, null when no theme was imported yet */
    public static function liveId(): ?int
    {
        ThemeStore::ensureTables();
        $id = (int) Database::value("SELECT id FROM themes WHERE role = 'live' AND status = 'ready' ORDER BY id LIMIT 1");
        return $id > 0 ? $id : null;
    }

    /** Folder with the built theme, rebuilt when needed. null = there is no theme to show. */
    public static function ensure(): ?string
    {
        $dir = self::dir();
        $check = $dir . '.checked';
        // look at the database at most every 20 seconds
        if (is_dir($dir) && is_file($dir . '/.stamp') && is_file($check) && time() - (int) filemtime($check) < 20) {
            return $dir;
        }
        $id = self::liveId();
        if ($id === null) {
            return null;
        }
        $row = Database::one('SELECT COUNT(*) AS n, COALESCE(MAX(updated_at), 0) AS u, COALESCE(SUM(size_bytes), 0) AS s FROM theme_files WHERE theme_id = ?', [$id]);
        $stamp = $id . '|' . $row['n'] . '|' . $row['u'] . '|' . $row['s'] . '|' . ThemePatches::version();
        if (is_dir($dir) && is_file($dir . '/.stamp') && trim((string) file_get_contents($dir . '/.stamp')) === $stamp) {
            @touch($check);
            return $dir;
        }
        // one request rebuilds, the others wait for it
        $lock = fopen(BASE_PATH . '/storage/cache/theme-build.lock', 'c');
        if ($lock && flock($lock, LOCK_EX)) {
            if (!(is_dir($dir) && is_file($dir . '/.stamp') && trim((string) file_get_contents($dir . '/.stamp')) === $stamp)) {
                self::build($id, $stamp);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        @touch($check);
        return is_dir($dir) ? $dir : null;
    }

    public static function build(int $themeId, ?string $stamp = null): string
    {
        $dir = self::dir();
        $tmp = $dir . '.new.' . bin2hex(random_bytes(4));
        if (!@mkdir($tmp, 0775, true)) {
            throw new \RuntimeException('Cannot create ' . $tmp);
        }
        $n = 0;
        foreach (Database::all('SELECT path, kind, content, asset_path FROM theme_files WHERE theme_id = ?', [$themeId]) as $f) {
            $p = ThemeStore::cleanPath((string) $f['path']);
            if ($p === null) {
                continue;
            }
            $to = $tmp . '/' . $p;
            if (!is_dir(dirname($to))) {
                mkdir(dirname($to), 0775, true);
            }
            if ($f['kind'] === 'text') {
                file_put_contents($to, ThemePatches::apply($p, (string) $f['content']));
                $n++;
            } elseif (is_string($f['asset_path']) && str_starts_with($f['asset_path'], '/uploads/')) {
                $src = PUBLIC_PATH . $f['asset_path'];
                if (is_file($src) && !str_contains($f['asset_path'], '..')) {
                    copy($src, $to);
                    $n++;
                }
            }
        }
        if ($stamp === null) {
            $row = Database::one('SELECT COUNT(*) AS n, COALESCE(MAX(updated_at), 0) AS u, COALESCE(SUM(size_bytes), 0) AS s FROM theme_files WHERE theme_id = ?', [$themeId]);
            $stamp = $themeId . '|' . $row['n'] . '|' . $row['u'] . '|' . $row['s'] . '|' . ThemePatches::version();
        }
        file_put_contents($tmp . '/.stamp', $stamp);

        $old = null;
        if (is_dir($dir)) {
            $old = $dir . '.old.' . bin2hex(random_bytes(4));
            rename($dir, $old);
        }
        rename($tmp, $dir);
        if ($old !== null) {
            self::rmdir($old);
        }
        self::publish($dir);
        return $dir;
    }

    /** Public, ready-to-serve copies: /cdn/assets/* and /cdn/compiled_assets/styles.css */
    private static function publish(string $dir): void
    {
        $web = PUBLIC_PATH . '/cdn';
        $files = new ThemeFiles($dir, self::cacheDir());
        $assets = new ThemeAssets($files, self::cacheDir());
        foreach (['assets', 'compiled_assets'] as $sub) {
            if (!is_dir($web . '/' . $sub) && !@mkdir($web . '/' . $sub, 0755, true) && !is_dir($web . '/' . $sub)) {
                return;
            }
        }
        foreach (glob($dir . '/assets/*') ?: [] as $f) {
            if (is_file($f) && preg_match('/^[A-Za-z0-9_.\-]+$/', basename($f))) {
                $to = $web . '/assets/' . basename($f);
                if (!is_file($to) || filesize($to) !== filesize($f) || md5_file($to) !== md5_file($f)) {
                    copy($f, $to);
                }
            }
        }
        copy($assets->stylesPath(), $web . '/compiled_assets/styles.css');
        copy($assets->scriptsPath(), $web . '/compiled_assets/scripts.js');
        if (!is_file($web . '/.htaccess')) {
            file_put_contents($web . '/.htaccess', "# Files here have a version in their address (?v=...), so browsers may keep them for a year.\n<IfModule mod_expires.c>\n    ExpiresActive On\n    ExpiresDefault \"access plus 1 year\"\n    ExpiresByType text/css \"access plus 1 year\"\n    ExpiresByType application/javascript \"access plus 1 year\"\n    ExpiresByType text/javascript \"access plus 1 year\"\n    ExpiresByType image/svg+xml \"access plus 1 year\"\n</IfModule>\n<IfModule mod_headers.c>\n    Header set Cache-Control \"public, max-age=31536000, immutable\"\n</IfModule>\nOptions -Indexes\n");
        }
    }

    private static function rmdir(string $d): void
    {
        if (!is_dir($d)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($d);
    }
}