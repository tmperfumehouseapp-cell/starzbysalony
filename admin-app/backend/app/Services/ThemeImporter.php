<?php
/**
 * ThemeImporter: copies a theme from Shopify into our database (themes + theme_files).
 * Only READS from Shopify. Safe to run again: files are updated, never duplicated, and the text that
 * gets replaced is kept in theme_file_versions first.
 *
 * Works in short steps (about 15 seconds each) so it fits normal hosting limits; the admin page keeps
 * calling step() until it says finished.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class ThemeImporter
{
    private const BATCH       = 15;           // files asked from Shopify per request
    private const TIME_BUDGET = 15.0;         // seconds per step
    private const MAX_TEXT    = 3_000_000;    // bytes; bigger text files are skipped (and reported)
    private const MAX_ASSET   = 15_000_000;

    private ShopifyClient $api;

    public function __construct(?ShopifyClient $api = null)
    {
        $this->api = $api ?? new ShopifyClient();
    }

    /** @return array<int,array{gid:string,name:string,role:string}> the themes in the Shopify store */
    public function shopifyThemes(): array
    {
        $data = $this->api->graphql('{ themes(first: 50) { nodes { id name role } } }');
        $out = [];
        foreach ($data['themes']['nodes'] ?? [] as $t) {
            $out[] = ['gid' => (string) $t['id'], 'name' => (string) $t['name'], 'role' => (string) $t['role']];
        }
        return $out;
    }

    /** Start (or restart) the import of one Shopify theme. Returns our theme id. */
    public function begin(string $gid, string $name, string $shopifyRole): int
    {
        ThemeStore::ensureTables();
        if (!preg_match('#^gid://shopify/OnlineStoreTheme/\d+$#', $gid)) {
            throw new \InvalidArgumentException('That is not a Shopify theme id.');
        }
        $state = json_encode(['phase' => 'list', 'cursor' => null, 'names' => [], 'index' => 0, 'saved' => 0, 'assets' => 0, 'skipped' => 0, 'errors' => [], 'makeLive' => $shopifyRole === 'MAIN'], JSON_UNESCAPED_SLASHES);
        $id = (int) Database::value('SELECT id FROM themes WHERE shopify_gid = ?', [$gid]);
        if ($id) {
            Database::execute("UPDATE themes SET status = 'importing', import_state = ? WHERE id = ?", [$state, $id]);
            return $id;
        }
        return Database::insert('themes', ['name' => mb_substr($name, 0, 255), 'role' => 'draft', 'source' => 'shopify', 'shopify_gid' => $gid, 'status' => 'importing', 'import_state' => $state]);
    }

    /** Do one slice of work. Returns progress for the page. */
    public function step(int $themeId): array
    {
        ThemeStore::ensureTables();
        $t = Database::one('SELECT * FROM themes WHERE id = ?', [$themeId]);
        if (!$t || $t['shopify_gid'] === null) {
            throw new \RuntimeException('Theme not found.');
        }
        $s = json_decode((string) $t['import_state'], true);
        if (!is_array($s)) {
            return $this->report($t, ['phase' => 'done'], true);
        }
        if ($t['status'] === 'ready') {
            return $this->report($t, $s, true);
        }

        $until = microtime(true) + self::TIME_BUDGET;
        try {
            if ($s['phase'] === 'list') {
                $this->listNames($t, $s);
            }
            while ($s['phase'] === 'fetch' && microtime(true) < $until) {
                if ($s['index'] >= count($s['names'])) {
                    $this->finish($t, $s);
                    break;
                }
                $this->fetchBatch($t, $s);
            }
        } catch (\Throwable $e) {
            $s['errors'][] = mb_substr($e->getMessage(), 0, 300);
            $s['errors'] = array_slice($s['errors'], -20);
            Database::execute('UPDATE themes SET import_state = ? WHERE id = ?', [json_encode($s, JSON_UNESCAPED_SLASHES), $themeId]);
            throw $e;
        }

        $done = $s['phase'] === 'done';
        Database::execute('UPDATE themes SET import_state = ? WHERE id = ?', [json_encode($s, JSON_UNESCAPED_SLASHES), $themeId]);
        return $this->report(Database::one('SELECT * FROM themes WHERE id = ?', [$themeId]) ?? $t, $s, $done);
    }

    // ------------------------------------------------------------------

    private function listNames(array $t, array &$s): void
    {
        $guard = 0;
        do {
            $d = $this->api->graphql(
                'query($id:ID!,$after:String){ theme(id:$id){ files(first:250, after:$after){ nodes{ filename size } pageInfo{ hasNextPage endCursor } } } }',
                ['id' => $t['shopify_gid'], 'after' => $s['cursor']]
            );
            $files = $d['theme']['files'] ?? null;
            if ($files === null) {
                throw new \RuntimeException('Shopify did not return the theme files. Check that the app has the "read_themes" permission.');
            }
            foreach ($files['nodes'] ?? [] as $f) {
                $p = ThemeStore::cleanPath((string) $f['filename']);
                $ext = ThemeStore::ext((string) $f['filename']);
                if ($p === null || (!in_array($ext, ThemeStore::TEXT_EXT, true) && !in_array($ext, ThemeStore::ASSET_EXT, true))) {
                    $s['skipped']++;
                    continue;
                }
                $s['names'][] = $p;
            }
            $more = !empty($files['pageInfo']['hasNextPage']);
            $s['cursor'] = $files['pageInfo']['endCursor'] ?? null;
        } while ($more && ++$guard < 20);

        $s['names'] = array_values(array_unique($s['names']));
        $s['phase'] = 'fetch';
        $s['index'] = 0;
    }

    private function fetchBatch(array $t, array &$s): void
    {
        $names = array_slice($s['names'], (int) $s['index'], self::BATCH);
        $d = $this->api->graphql(
            'query($id:ID!,$names:[String!]){ theme(id:$id){ files(filenames:$names, first:50){ nodes{ filename size body{ __typename
                ... on OnlineStoreThemeFileBodyText { content }
                ... on OnlineStoreThemeFileBodyBase64 { contentBase64 }
                ... on OnlineStoreThemeFileBodyUrl { url } } } } } }',
            ['id' => $t['shopify_gid'], 'names' => $names]
        );
        $got = [];
        foreach ($d['theme']['files']['nodes'] ?? [] as $n) {
            $got[(string) $n['filename']] = $n;
        }
        foreach ($names as $name) {
            $n = $got[$name] ?? null;
            if ($n === null || empty($n['body'])) {
                $s['errors'][] = $name . ': Shopify sent no content.';
                continue;
            }
            try {
                $this->saveFile((int) $t['id'], $name, $n['body']);
                $isText = isset($n['body']['content']);
                $isText ? $s['saved']++ : $s['assets']++;
            } catch (\Throwable $e) {
                $s['errors'][] = $name . ': ' . mb_substr($e->getMessage(), 0, 200);
            }
        }
        $s['errors'] = array_slice($s['errors'], -20);
        $s['index'] += self::BATCH;
    }

    private function saveFile(int $themeId, string $path, array $body): void
    {
        $ext = ThemeStore::ext($path);

        if (isset($body['content']) && is_string($body['content'])) {
            if (!in_array($ext, ThemeStore::TEXT_EXT, true)) {
                throw new \RuntimeException('text content for a non-text file');
            }
            $text = $body['content'];
            if (strlen($text) > self::MAX_TEXT) {
                throw new \RuntimeException('file is bigger than 3 MB, skipped');
            }
            if (!mb_check_encoding($text, 'UTF-8')) {
                $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
            }
            $sum = sha1($text);
            $old = Database::one('SELECT content, checksum FROM theme_files WHERE theme_id = ? AND path = ?', [$themeId, $path]);
            if ($old && $old['checksum'] !== $sum && $old['content'] !== null && $old['content'] !== '') {
                Database::insert('theme_file_versions', ['theme_id' => $themeId, 'path' => $path, 'content' => $old['content'], 'note' => 'Before re-import from Shopify']);
            }
            Database::execute(
                "INSERT INTO theme_files (theme_id, path, kind, content, asset_path, size_bytes, checksum) VALUES (?,?,'text',?,NULL,?,?)
                 ON DUPLICATE KEY UPDATE kind='text', content=VALUES(content), asset_path=NULL, size_bytes=VALUES(size_bytes), checksum=VALUES(checksum)",
                [$themeId, $path, $text, strlen($text), $sum]
            );
            return;
        }

        // picture / font / media
        if (!in_array($ext, ThemeStore::ASSET_EXT, true)) {
            throw new \RuntimeException('file type not allowed');
        }
        $raw = null;
        if (isset($body['contentBase64']) && is_string($body['contentBase64'])) {
            $raw = base64_decode($body['contentBase64'], true);
        } elseif (isset($body['url']) && is_string($body['url'])) {
            $tmp = tempnam(sys_get_temp_dir(), 'thm');
            try {
                $this->api->download($body['url'], $tmp);
                $raw = (string) file_get_contents($tmp);
            } finally {
                @unlink($tmp);
            }
        }
        if ($raw === false || $raw === null || $raw === '') {
            throw new \RuntimeException('could not read the file');
        }
        if (strlen($raw) > self::MAX_ASSET) {
            throw new \RuntimeException('file is bigger than 15 MB, skipped');
        }
        if (preg_match('/<\?(php|=)/i', substr($raw, 0, 2000))) {
            throw new \RuntimeException('looks like code, skipped');
        }
        ThemeStore::protectUploads();
        $rel = '/uploads/theme/' . $themeId . '/' . $path;
        $dir = PUBLIC_PATH . dirname($rel);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('cannot create the uploads folder');
        }
        if (@file_put_contents(PUBLIC_PATH . $rel, $raw) === false) {
            throw new \RuntimeException('cannot write the file');
        }
        Database::execute(
            "INSERT INTO theme_files (theme_id, path, kind, content, asset_path, size_bytes, checksum) VALUES (?,?,'asset',NULL,?,?,?)
             ON DUPLICATE KEY UPDATE kind='asset', content=NULL, asset_path=VALUES(asset_path), size_bytes=VALUES(size_bytes), checksum=VALUES(checksum)",
            [$themeId, $path, $rel, strlen($raw), sha1($raw)]
        );
    }

    private function finish(array $t, array &$s): void
    {
        $count = (int) Database::value('SELECT COUNT(*) FROM theme_files WHERE theme_id = ?', [(int) $t['id']]);
        $failed = $count === 0;
        Database::execute('UPDATE themes SET status = ?, files_count = ? WHERE id = ?', [$failed ? 'failed' : 'ready', $count, (int) $t['id']]);
        if (!$failed && !empty($s['makeLive']) && (int) Database::value("SELECT COUNT(*) FROM themes WHERE role = 'live'") === 0) {
            Database::execute("UPDATE themes SET role = 'live' WHERE id = ?", [(int) $t['id']]);
        }
        $s['phase'] = 'done';
    }

    private function report(array $t, array $s, bool $done): array
    {
        $total = count($s['names'] ?? []);
        return [
            'id'       => (int) $t['id'],
            'phase'    => (string) ($s['phase'] ?? 'done'),
            'total'    => $total,
            'done'     => min($total, (int) ($s['index'] ?? 0)),
            'saved'    => (int) ($s['saved'] ?? 0),
            'assets'   => (int) ($s['assets'] ?? 0),
            'skipped'  => (int) ($s['skipped'] ?? 0),
            'errors'   => array_values($s['errors'] ?? []),
            'finished' => $done || ($s['phase'] ?? '') === 'done',
        ];
    }
}