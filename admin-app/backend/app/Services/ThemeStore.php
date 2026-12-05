<?php
/**
 * ThemeStore: the tables for themes (created on first use) and small helpers shared by the theme code.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class ThemeStore
{
    /** Folders a theme file may live in (same as a Shopify theme). */
    public const DIRS = ['assets', 'blocks', 'config', 'layout', 'locales', 'sections', 'snippets', 'templates'];

    /** Files kept as text in the database. */
    public const TEXT_EXT = ['liquid', 'json', 'js', 'css', 'svg', 'txt', 'md', 'ts', 'map'];

    /** Pictures / fonts / media saved as files under /uploads/theme/. */
    public const ASSET_EXT = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp4', 'webm', 'mp3', 'pdf'];

    private static bool $ready = false;

    /** Safe theme path like "sections/header.liquid" or null when it is not allowed. */
    public static function cleanPath(string $p): ?string
    {
        $p = trim(str_replace('\\', '/', $p), '/');
        if ($p === '' || strlen($p) > 200 || str_contains($p, '..') || str_contains($p, '//') || !preg_match('#^[A-Za-z0-9_\-. /]+$#', $p)) {
            return null;
        }
        if (preg_match('/\.(php\d?|phtml|phar|pl|py|cgi|sh|htaccess|htpasswd)(\.|$)/i', $p)) {
            return null;          // never keep anything that a web server could treat as a script
        }
        $parts = explode('/', $p);
        if (count($parts) < 2 || !in_array($parts[0], self::DIRS, true)) {
            return null;
        }
        foreach ($parts as $seg) {
            if ($seg === '' || $seg[0] === '.') {
                return null;
            }
        }
        return $p;
    }

    public static function ext(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    public static function ensureTables(): void
    {
        if (self::$ready) {
            return;
        }
        if ((int) Database::value("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('themes','theme_files','theme_file_versions')") === 3) {
            self::$ready = true;
            return;
        }
        Database::execute("CREATE TABLE IF NOT EXISTS themes (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT, name VARCHAR(255) NOT NULL,
          role ENUM('live','draft') NOT NULL DEFAULT 'draft', source ENUM('shopify','copy') NOT NULL DEFAULT 'shopify',
          shopify_gid VARCHAR(100) NULL, status ENUM('importing','ready','failed') NOT NULL DEFAULT 'importing',
          files_count INT UNSIGNED NOT NULL DEFAULT 0, import_state MEDIUMTEXT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (id), UNIQUE KEY uq_themes_gid (shopify_gid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS theme_files (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, theme_id INT UNSIGNED NOT NULL, path VARCHAR(200) NOT NULL,
          kind ENUM('text','asset') NOT NULL DEFAULT 'text', content MEDIUMTEXT NULL, asset_path VARCHAR(500) NULL,
          size_bytes INT UNSIGNED NOT NULL DEFAULT 0, checksum CHAR(40) NULL,
          updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (id), UNIQUE KEY uq_theme_file (theme_id, path),
          CONSTRAINT fk_theme_files_theme FOREIGN KEY (theme_id) REFERENCES themes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS theme_file_versions (
          id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, theme_id INT UNSIGNED NOT NULL, path VARCHAR(200) NOT NULL,
          content MEDIUMTEXT NULL, note VARCHAR(200) NULL, user_name VARCHAR(100) NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (id), KEY idx_theme_versions (theme_id, path, id),
          CONSTRAINT fk_theme_versions_theme FOREIGN KEY (theme_id) REFERENCES themes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    /** Make sure nothing under /uploads can ever run as code (same rule as for product pictures). */
    public static function protectUploads(): void
    {
        $dir = PUBLIC_PATH . '/uploads';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $file = $dir . '/.htaccess';
        if (is_file($file)) {
            return;
        }
        @file_put_contents($file, <<<'HT'
# Files in this folder are pictures only. Never run anything here.
Options -Indexes -ExecCGI
<FilesMatch "(?i)\.(php|phtml|phar|pl|py|cgi|sh|html?)$">
    Require all denied
</FilesMatch>
<IfModule mod_headers.c>
    Header set X-Content-Type-Options "nosniff"
</IfModule>
HT);
    }

    /** Delete an uploaded theme file when no other theme file points at it. */
    public static function dropAsset(?string $assetPath): void
    {
        $a = (string) $assetPath;
        if ($a === '' || !preg_match('#^/uploads/theme/\d+/[A-Za-z0-9_\-./ ]+$#', $a) || str_contains($a, '..')) {
            return;
        }
        if ((int) Database::value('SELECT COUNT(*) FROM theme_files WHERE asset_path = ?', [$a]) === 0) {
            @unlink(PUBLIC_PATH . $a);
        }
    }
}