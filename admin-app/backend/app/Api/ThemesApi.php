<?php
/** Online Store > Themes: list, import from Shopify, publish, duplicate, rename, delete. Owner only (theme code controls the whole site). */

declare(strict_types=1);

namespace App\Api;

use App\Core\Cache;
use App\Core\Database;
use App\Services\ShopifyClient;
use App\Services\ThemeImporter;
use App\Services\ThemeStore;

final class ThemesApi
{
    public function list(array $in): array
    {
        ThemeStore::ensureTables();
        $rows = Database::all(
            "SELECT t.id, t.name, t.role, t.source, t.status, t.files_count, t.created_at, t.updated_at,
                    (SELECT MAX(f.updated_at) FROM theme_files f WHERE f.theme_id = t.id) AS last_saved
               FROM themes t ORDER BY (t.role = 'live') DESC, t.updated_at DESC, t.id DESC"
        );
        $configured = false;
        try {
            $configured = (new ShopifyClient())->isConfigured();
        } catch (\Throwable) {
        }
        return [
            'configured' => $configured,
            'themes' => array_map(static fn(array $r): array => [
                'id'        => (int) $r['id'],
                'name'      => $r['name'],
                'live'      => $r['role'] === 'live',
                'source'    => $r['source'],
                'status'    => $r['status'],
                'files'     => (int) $r['files_count'],
                'createdAt' => $r['created_at'],
                'savedAt'   => $r['last_saved'] ?? $r['updated_at'],
            ], $rows),
        ];
    }

    /** Themes that exist in the Shopify store (to pick one to import). */
    public function shopifyList(array $in): array
    {
        ThemeStore::ensureTables();
        try {
            $list = (new ThemeImporter())->shopifyThemes();
        } catch (\Throwable $e) {
            $m = $e->getMessage();
            if (str_contains($m, 'ACCESS_DENIED') || str_contains($m, 'access') || str_contains($m, 'HTTP 403') || str_contains($m, 'read_themes')) {
                throw new ApiException('Shopify did not allow reading themes. In your Shopify app add the permission "read_themes", release the new version, then open the app link once to approve it. After that try again.', 422);
            }
            app_log('themes.shopifyList: ' . $m);
            throw new ApiException('Could not read the theme list from Shopify. ' . mb_substr($m, 0, 160), 502);
        }
        $have = [];
        foreach (Database::all('SELECT shopify_gid, id, status FROM themes WHERE shopify_gid IS NOT NULL') as $r) {
            $have[$r['shopify_gid']] = ['id' => (int) $r['id'], 'status' => $r['status']];
        }
        foreach ($list as &$t) {
            $t['imported'] = $have[$t['gid']] ?? null;
        }
        return ['themes' => $list];
    }

    public function importStart(array $in): array
    {
        $gid  = (string) ($in['gid'] ?? '');
        $name = self::cleanName((string) ($in['name'] ?? ''));
        $role = (string) ($in['role'] ?? '');
        if ($name === '') {
            throw new ApiException('Theme name is missing.', 422);
        }
        try {
            $id = (new ThemeImporter())->begin($gid, $name, $role);
        } catch (\InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 422);
        }
        return ['id' => $id];
    }

    public function importStep(array $in): array
    {
        session_write_close();
        @set_time_limit(90);
        @ignore_user_abort(true);
        $id = (int) ($in['id'] ?? 0);
        try {
            return (new ThemeImporter())->step($id);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'Theme not found.') {
                throw new ApiException('Theme not found.', 404);
            }
            app_log('themes.importStep: ' . $e->getMessage());
            throw new ApiException($e->getMessage(), 502);
        }
    }

    public function publish(array $in): array
    {
        ThemeStore::ensureTables();
        $id = (int) ($in['id'] ?? 0);
        Database::transaction(function () use ($id): void {
            $t = Database::one('SELECT id, status FROM themes WHERE id = ? FOR UPDATE', [$id]);
            if (!$t) {
                throw new ApiException('Theme not found.', 404);
            }
            if ($t['status'] !== 'ready') {
                throw new ApiException('This theme is not fully imported yet.', 422);
            }
            Database::execute("UPDATE themes SET role = 'draft' WHERE role = 'live'");
            Database::execute("UPDATE themes SET role = 'live' WHERE id = ?", [$id]);
        });
        \App\Services\ContentImporter::run();
        Cache::flush('pages');
        return ['ok' => true];
    }

    public function duplicate(array $in): array
    {
        ThemeStore::ensureTables();
        $id = (int) ($in['id'] ?? 0);
        $src = Database::one('SELECT * FROM themes WHERE id = ?', [$id]);
        if (!$src) {
            throw new ApiException('Theme not found.', 404);
        }
        if ($src['status'] !== 'ready') {
            throw new ApiException('Wait until the theme is fully imported.', 422);
        }
        $name = self::cleanName((string) ($in['name'] ?? '')) ?: mb_substr('Copy of ' . $src['name'], 0, 255);
        $newId = Database::transaction(function () use ($id, $name, $src): int {
            $nid = Database::insert('themes', ['name' => $name, 'role' => 'draft', 'source' => 'copy', 'status' => 'ready', 'files_count' => (int) $src['files_count']]);
            Database::execute(
                'INSERT INTO theme_files (theme_id, path, kind, content, asset_path, size_bytes, checksum)
                 SELECT ?, path, kind, content, asset_path, size_bytes, checksum FROM theme_files WHERE theme_id = ?',
                [$nid, $id]
            );
            return $nid;
        });
        return ['id' => $newId];
    }

    public function rename(array $in): array
    {
        ThemeStore::ensureTables();
        $name = self::cleanName((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new ApiException('Give the theme a name.', 422);
        }
        $n = Database::execute('UPDATE themes SET name = ? WHERE id = ?', [$name, (int) ($in['id'] ?? 0)]);
        if ($n === 0 && !Database::value('SELECT id FROM themes WHERE id = ?', [(int) ($in['id'] ?? 0)])) {
            throw new ApiException('Theme not found.', 404);
        }
        return ['name' => $name];
    }

    public function delete(array $in): array
    {
        ThemeStore::ensureTables();
        $id = (int) ($in['id'] ?? 0);
        $t = Database::one('SELECT id, role FROM themes WHERE id = ?', [$id]);
        if (!$t) {
            throw new ApiException('Theme not found.', 404);
        }
        if ($t['role'] === 'live') {
            throw new ApiException('The live theme cannot be deleted. Publish another theme first.', 422);
        }
        $assets = array_column(Database::all("SELECT asset_path FROM theme_files WHERE theme_id = ? AND kind = 'asset'", [$id]), 'asset_path');
        Database::execute('DELETE FROM themes WHERE id = ?', [$id]);       // files and versions go with it
        foreach ($assets as $a) {
            ThemeStore::dropAsset($a);
        }
        return ['ok' => true];
    }

    private static function cleanName(string $n): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $n) ?? ''), 0, 255);
    }
}
