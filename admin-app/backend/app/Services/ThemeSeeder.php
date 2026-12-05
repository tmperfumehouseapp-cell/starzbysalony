<?php
/**
 * ThemeSeeder: puts the built-in TM theme files (backend/theme-src/tm/...) into the database as the live theme.
 * Runs by itself the first time the website is opened and no theme exists yet, or from the Themes page ("Reset to built-in").
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class ThemeSeeder
{
    public const NAME = 'TM Perfume House (built-in)';

    /** Your menus as they are on Shopify now. Added only when a menu does not exist yet. */
    private const MENUS = [
        'main-menu' => ['Menu 1', [['Home', '/', []], ['Full Fragrance Collection', '/collections/tmperfumehouse-full-collection', [['Our Full Collection', '/collections/tmperfumehouse-full-collection', []], ['Monsoon Fragrances', '/collections/scent-of-the-first-shower-rain-perfumes', []], ['Want to smell like Rolls-Royce?', '/collections/want-to-smell-like-rolls-royce', []], ['The Odyssey Paglu', '/collections/the-odyssey-paglu', []], ['Fragrances for Badboys', '/collections/perfumes-that-built-for-badboys', []], ['Fragrances for Baddies', '/collections/fragrances-for-baddies', []], ['Want to Smell Like Coffee?', '/collections/coffee-fragance', []], ['Harsh’s Favourite Combo', '/collections/harshs-favourite-collection', []], ['New Arrivals', '/collections/latest-recreated-perfumes', []], ['Celebrity Fragrances', '/collections/celebrity-fragrances-inspired-perfumes-tmperfumehouse', []], ['Award Winning Fragrances', '/collections/award-winning-fragrances', []], ['TM Originals', '/collections/tm-originals', []], ['Attars', '/collections/attar-collection', []]]], ['TM Accessories', '/collections/chain', []]]],
        'footer' => ['Our Policies', [['Terms and Conditions', '/pages/help_desk#thc-policies', []], ['Privacy Policy', '/pages/help_desk#thc-policies', []], ['Shipping Policy', '/pages/help_desk#thc-policies', []], ['Exchange and Return policy', '/pages/help_desk#thc-exchange', []], ['FAQ', '/pages/help_desk#thc-faq', []], ['About us', '/pages/about_us', []], ['Contact us', '/pages/help_desk#thc-contact', []]]],
    ];

    public static function sourceDir(): string
    {
        return BASE_PATH . '/theme-src/tm';
    }

    /** id of the live theme; builds the built-in theme first when there is none. */
    public static function liveThemeId(): int
    {
        ThemeStore::ensureTables();
        $id = (int) Database::value("SELECT id FROM themes WHERE role = 'live' AND status = 'ready' LIMIT 1");
        if ($id > 0 && (int) Database::value('SELECT COUNT(*) FROM theme_files WHERE theme_id = ?', [$id]) > 0) {
            return $id;
        }
        return self::install(true);
    }

    /**
     * Copy the built-in files into a theme.
     * @param bool $live  true = create (or reuse) the built-in theme and make it live
     * @return int theme id
     */
    public static function install(bool $live, ?int $themeId = null): int
    {
        ThemeStore::ensureTables();
        self::seedMenus();
        $dir = self::sourceDir();
        if (!is_dir($dir)) {
            throw new \RuntimeException('The built-in theme folder is missing: backend/theme-src/tm');
        }
        $id = $themeId ?? (int) Database::value("SELECT id FROM themes WHERE source = 'copy' AND name = ? LIMIT 1", [self::NAME]);
        if ($id === 0) {
            $id = Database::insert('themes', ['name' => self::NAME, 'role' => 'draft', 'source' => 'copy', 'status' => 'ready', 'files_count' => 0]);
        }

        $count = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
            $path = ThemeStore::cleanPath($rel);
            if ($path === null || !in_array(ThemeStore::ext($path), ThemeStore::TEXT_EXT, true)) {
                continue;
            }
            $text = (string) file_get_contents($f->getPathname());
            $old = Database::one('SELECT content FROM theme_files WHERE theme_id = ? AND path = ?', [$id, $path]);
            if ($old && $old['content'] !== null && $old['content'] !== $text) {
                Database::execute('INSERT INTO theme_file_versions (theme_id, path, content, note, user_name) VALUES (?,?,?,?,?)', [$id, $path, $old['content'], 'Before reset to built-in', 'system']);
            }
            Database::execute(
                "INSERT INTO theme_files (theme_id, path, kind, content, asset_path, size_bytes, checksum) VALUES (?,?,'text',?,NULL,?,?)
                 ON DUPLICATE KEY UPDATE kind='text', content=VALUES(content), asset_path=NULL, size_bytes=VALUES(size_bytes), checksum=VALUES(checksum)",
                [$id, $path, $text, strlen($text), sha1($text)]
            );
            $count++;
        }
        Database::execute('UPDATE themes SET files_count = (SELECT COUNT(*) FROM theme_files WHERE theme_id = ?), status = ? WHERE id = ?', [$id, 'ready', $id]);
        if ($live) {
            Database::transaction(function () use ($id): void {
                Database::execute("UPDATE themes SET role = 'draft' WHERE role = 'live' AND id <> ?", [$id]);
                Database::execute("UPDATE themes SET role = 'live' WHERE id = ?", [$id]);
            });
        }
        return $id;
    }

    /** Menus: add the main menu and the footer menu when they are not in the database yet. */
    public static function seedMenus(): void
    {
        foreach (self::MENUS as $handle => [$title, $items]) {
            if (Database::value('SELECT COUNT(*) FROM menus WHERE handle = ?', [$handle])) {
                continue;
            }
            $mid = Database::insert('menus', ['handle' => $handle, 'title' => $title]);
            $add = function (array $list, ?int $parent) use (&$add, $mid): void {
                foreach ($list as $pos => [$t, $u, $children]) {
                    $iid = Database::insert('menu_items', ['menu_id' => $mid, 'parent_id' => $parent, 'position' => $pos, 'title' => $t, 'url' => $u]);
                    if ($children) {
                        $add($children, $iid);
                    }
                }
            };
            $add($items, null);
        }
    }
}
