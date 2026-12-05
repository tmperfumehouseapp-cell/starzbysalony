<?php
/**
 * Online Store > Themes > Edit code: list, open, save, create, delete and restore the code files of a theme.
 * Owner only (theme code controls the whole site). Every save keeps the old text in theme_file_versions,
 * so nothing is ever lost. Liquid and JSON are checked before they are saved, so a typo cannot break the site.
 */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Core\Cache;
use App\Core\Database;
use App\Services\ThemeStore;
use App\Theme\Compiler;

final class ThemeFilesApi
{
    private const MAX_BYTES = 1_000_000;
    private const KEEP_VERSIONS = 30;
    /** files the site cannot work without: they can be edited and restored, but not deleted */
    private const PROTECTED = ['layout/theme.liquid', 'templates/index.json', 'templates/product.json', 'templates/collection.json', 'templates/cart.json', 'templates/page.json', 'config/settings_schema.json', 'config/settings_data.json'];
    private const EDIT_EXT = ['liquid', 'json', 'css', 'js', 'svg', 'txt', 'md'];

    /** All text files of a theme (name, size, last saved) for the file list. */
    public function tree(array $in): array
    {
        ThemeStore::ensureTables();
        $t = $this->theme($in);
        $rows = Database::all("SELECT path, size_bytes, updated_at FROM theme_files WHERE theme_id = ? AND kind = 'text' ORDER BY path", [$t['id']]);
        $out = [];
        foreach ($rows as $r) {
            if (!in_array(ThemeStore::ext((string) $r['path']), self::EDIT_EXT, true)) {
                continue;
            }
            $out[] = ['path' => $r['path'], 'size' => (int) $r['size_bytes'], 'saved' => $r['updated_at']];
        }
        return ['theme' => ['id' => (int) $t['id'], 'name' => $t['name'], 'live' => $t['role'] === 'live'], 'files' => $out];
    }

    public function get(array $in): array
    {
        $t = $this->theme($in);
        $path = $this->path($in);
        $f = Database::one("SELECT content, size_bytes, updated_at, kind FROM theme_files WHERE theme_id = ? AND path = ?", [$t['id'], $path]);
        if (!$f || $f['kind'] !== 'text') {
            throw new ApiException('File not found.', 404);
        }
        $vers = Database::all('SELECT id, created_at, user_name, note, LENGTH(content) AS size FROM theme_file_versions WHERE theme_id = ? AND path = ? ORDER BY id DESC LIMIT 30', [$t['id'], $path]);
        return [
            'path'      => $path,
            'content'   => (string) $f['content'],
            'saved'     => $f['updated_at'],
            'protected' => in_array($path, self::PROTECTED, true),
            'live'      => $t['role'] === 'live',
            'versions'  => array_map(static fn(array $v): array => ['id' => (int) $v['id'], 'at' => $v['created_at'], 'by' => $v['user_name'], 'note' => $v['note'], 'size' => (int) $v['size']], $vers),
        ];
    }

    public function save(array $in): array
    {
        $t = $this->theme($in);
        $path = $this->path($in);
        $content = $this->text($in);
        $warn = $this->check($path, $content);
        $old = Database::one("SELECT content FROM theme_files WHERE theme_id = ? AND path = ? AND kind = 'text'", [$t['id'], $path]);
        if (!$old) {
            throw new ApiException('File not found. Use "New file" to create it.', 404);
        }
        $this->store((int) $t['id'], $path, $content, (string) $old['content'], mb_substr(trim((string) ($in['note'] ?? '')), 0, 190) ?: 'Saved in the editor');
        return ['ok' => true, 'warnings' => $warn, 'live' => $t['role'] === 'live'];
    }

    /**
     * "Copy from Shopify": takes this one file from the live (main) theme of the Shopify store and puts it in place of ours.
     * The old text stays in History (Restore works). Only text files.
     */
    public function pull(array $in): array
    {
        $t = $this->theme($in);
        $path = $this->path($in);
        $api = new \App\Services\ShopifyClient();
        if (!$api->isConfigured()) {
            throw new ApiException('The Shopify connection is not set up (Import from Shopify).', 422);
        }
        try {
            $main = $api->graphql('{ themes(first: 1, roles: [MAIN]) { nodes { id name } } }')['themes']['nodes'][0] ?? null;
            if (!$main) {
                throw new ApiException('Shopify has no live theme.', 422);
            }
            $d = $api->graphql('query($id:ID!,$n:[String!]){ theme(id:$id){ files(filenames:$n, first:1){ nodes{ filename body{ __typename ... on OnlineStoreThemeFileBodyText { content } } } } } }',
                ['id' => (string) $main['id'], 'n' => [$path]]);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable $e) {
            app_log('themefiles.pull ' . $path . ': ' . $e->getMessage());
            throw new ApiException(stripos($e->getMessage(), 'access') !== false || stripos($e->getMessage(), 'scope') !== false
                ? 'Shopify did not allow reading the theme. The Shopify app needs the "read_themes" permission.' : 'Could not read the file from Shopify. Please try again.', 422);
        }
        $node = $d['theme']['files']['nodes'][0] ?? null;
        $content = is_array($node) ? ($node['body']['content'] ?? null) : null;
        if (!is_string($content)) {
            throw new ApiException('Shopify\'s live theme "' . (string) $main['name'] . '" has no text file called ' . $path . '.', 404);
        }
        $content = $this->text(['content' => $content]);
        $warn = $this->check($path, $content);
        $old = Database::one("SELECT content FROM theme_files WHERE theme_id = ? AND path = ? AND kind = 'text'", [$t['id'], $path]);
        if (!$old) {
            Database::execute("INSERT INTO theme_files (theme_id, path, kind, content, asset_path, size_bytes, checksum) VALUES (?,?,'text',?,NULL,?,?)",
                [$t['id'], $path, $content, strlen($content), sha1($content)]);
            $this->touch((int) $t['id']);
        } else {
            $this->store((int) $t['id'], $path, $content, (string) $old['content'], 'Before copy from Shopify');
        }
        \App\Core\Cache::forget('front.snippet.' . preg_replace('#^snippets/|\.liquid$#', '', $path));
        return ['ok' => true, 'same' => $old && (string) $old['content'] === $content, 'from' => (string) $main['name'], 'warnings' => $warn, 'live' => $t['role'] === 'live'];
    }

    public function create(array $in): array
    {
        $t = $this->theme($in);
        $path = $this->path($in);
        if (!in_array(ThemeStore::ext($path), self::EDIT_EXT, true)) {
            throw new ApiException('Use a name ending in .liquid, .json, .css or .js', 422);
        }
        if (Database::value('SELECT COUNT(*) FROM theme_files WHERE theme_id = ? AND path = ?', [$t['id'], $path])) {
            throw new ApiException('A file with this name already exists.', 422);
        }
        $content = (string) ($in['content'] ?? '');
        if ($content === '') {
            $content = match (ThemeStore::ext($path)) {
                'json'   => "{}\n",
                'liquid' => str_starts_with($path, 'sections/') ? "<div class=\"section\">\n  \n</div>\n\n{% schema %}\n{\n  \"name\": \"New section\",\n  \"settings\": []\n}\n{% endschema %}\n" : "\n",
                default  => "\n",
            };
        }
        $content = $this->text(['content' => $content]);
        $this->check($path, $content);
        Database::execute(
            "INSERT INTO theme_files (theme_id, path, kind, content, asset_path, size_bytes, checksum) VALUES (?,?,'text',?,NULL,?,?)",
            [$t['id'], $path, $content, strlen($content), sha1($content)]
        );
        $this->touch((int) $t['id']);
        return ['ok' => true, 'path' => $path];
    }

    public function delete(array $in): array
    {
        $t = $this->theme($in);
        $path = $this->path($in);
        if (in_array($path, self::PROTECTED, true)) {
            throw new ApiException('This file is needed by the site and cannot be deleted. You can still edit it.', 422);
        }
        $old = Database::one("SELECT content FROM theme_files WHERE theme_id = ? AND path = ? AND kind = 'text'", [$t['id'], $path]);
        if (!$old) {
            throw new ApiException('File not found.', 404);
        }
        Database::execute('INSERT INTO theme_file_versions (theme_id, path, content, note, user_name) VALUES (?,?,?,?,?)', [$t['id'], $path, $old['content'], 'Before delete', $this->who()]);
        Database::execute('DELETE FROM theme_files WHERE theme_id = ? AND path = ?', [$t['id'], $path]);
        $this->touch((int) $t['id']);
        return ['ok' => true];
    }

    /** Put an older saved text back (the text being replaced is kept as a new version). */
    public function restore(array $in): array
    {
        $t = $this->theme($in);
        $path = $this->path($in);
        $v = Database::one('SELECT content FROM theme_file_versions WHERE id = ? AND theme_id = ? AND path = ?', [(int) ($in['version_id'] ?? 0), $t['id'], $path]);
        if (!$v) {
            throw new ApiException('That older version was not found.', 404);
        }
        $cur = Database::one("SELECT content FROM theme_files WHERE theme_id = ? AND path = ?", [$t['id'], $path]);
        $content = (string) $v['content'];
        if ($cur) {
            $this->store((int) $t['id'], $path, $content, (string) $cur['content'], 'Before restoring an older version');
        } else {
            Database::execute("INSERT INTO theme_files (theme_id, path, kind, content, asset_path, size_bytes, checksum) VALUES (?,?,'text',?,NULL,?,?)", [$t['id'], $path, $content, strlen($content), sha1($content)]);
            $this->touch((int) $t['id']);
        }
        return ['ok' => true, 'content' => $content];
    }

    // ------------------------------------------------------------------ helpers

    private function theme(array $in): array
    {
        ThemeStore::ensureTables();
        $t = Database::one('SELECT id, name, role, status FROM themes WHERE id = ?', [(int) ($in['id'] ?? 0)]);
        if (!$t) {
            throw new ApiException('Theme not found.', 404);
        }
        if ($t['status'] !== 'ready') {
            throw new ApiException('This theme is not fully imported yet.', 422);
        }
        return $t;
    }

    private function path(array $in): string
    {
        $p = ThemeStore::cleanPath((string) ($in['path'] ?? ''));
        if ($p === null) {
            throw new ApiException('That file name is not allowed. Use letters, numbers, - _ . and one of the folders: templates, sections, blocks, snippets, layout, config, locales, assets.', 422);
        }
        return $p;
    }

    private function text(array $in): string
    {
        $c = (string) ($in['content'] ?? '');
        if (strlen($c) > self::MAX_BYTES) {
            throw new ApiException('This file is too large to edit here (limit 1 MB).', 422);
        }
        if (!mb_check_encoding($c, 'UTF-8')) {
            throw new ApiException('The text has characters that are not valid UTF-8.', 422);
        }
        return str_replace("\r\n", "\n", $c);
    }

    private function who(): string
    {
        return mb_substr((string) (Auth::user()['name'] ?? 'admin'), 0, 100);
    }

    /** Writes the new text, keeps the old text as a version and wakes the site up. */
    private function store(int $themeId, string $path, string $new, string $old, string $note): void
    {
        if ($new === $old) {
            return;
        }
        Database::transaction(function () use ($themeId, $path, $new, $old, $note): void {
            Database::execute('INSERT INTO theme_file_versions (theme_id, path, content, note, user_name) VALUES (?,?,?,?,?)', [$themeId, $path, $old, $note, $this->who()]);
            Database::execute('UPDATE theme_files SET content = ?, size_bytes = ?, checksum = ? WHERE theme_id = ? AND path = ?', [$new, strlen($new), sha1($new), $themeId, $path]);
            Database::execute(
                'DELETE FROM theme_file_versions WHERE theme_id = ? AND path = ? AND id NOT IN (SELECT id FROM (SELECT id FROM theme_file_versions WHERE theme_id = ? AND path = ? ORDER BY id DESC LIMIT ' . self::KEEP_VERSIONS . ') k)',
                [$themeId, $path, $themeId, $path]
            );
        });
        $this->touch($themeId);
    }

    /** The site rebuilds itself within about 20 seconds when the live theme changes; clear saved pages now. */
    private function touch(int $themeId): void
    {
        Database::execute('UPDATE themes SET files_count = (SELECT COUNT(*) FROM theme_files WHERE theme_id = ?) WHERE id = ?', [$themeId, $themeId]);
        Cache::flush('pages');
    }

    /** Refuses text that would break the site; returns soft warnings. */
    private function check(string $path, string $c): array
    {
        $ext = ThemeStore::ext($path);
        $warn = [];
        if ($ext === 'json') {
            // theme JSON files start with a /* ... */ note from Shopify
            $j = preg_replace('#^\s*/\*.*?\*/#s', '', $c) ?? $c;
            $j = preg_replace('#^[ \t]*//[^\n]*$#m', '', $j) ?? $j;     // whole-line // notes are allowed in theme JSON
            json_decode($j);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new ApiException('Not saved. The JSON has a mistake (' . json_last_error_msg() . '). Check commas, quotes and brackets.', 422);
            }
        } elseif ($ext === 'liquid') {
            try {
                $php = (new Compiler())->compile($c, $path);
                token_get_all($php, TOKEN_PARSE);
            } catch (\ParseError $e) {
                throw new ApiException('Not saved. This Liquid cannot be turned into a page: ' . mb_substr($e->getMessage(), 0, 160), 422);
            } catch (\Throwable $e) {
                throw new ApiException('Not saved. Liquid mistake: ' . mb_substr($e->getMessage(), 0, 200), 422);
            }
            if (preg_match('#\{%-?\s*schema\s*-?%\}(.*?)\{%-?\s*endschema\s*-?%\}#s', $c, $m)) {
                json_decode($m[1]);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new ApiException('Not saved. The {% schema %} block has a JSON mistake (' . json_last_error_msg() . ').', 422);
                }
            }
            // every opening tag needs its closing tag (Shopify refuses such a file too)
            $body = preg_replace('#\{%-?\s*(comment|raw)\s*-?%\}.*?\{%-?\s*end\1\s*-?%\}#s', '', $c) ?? $c;
            $body = preg_replace('#\{%-?\s*(schema|javascript|stylesheet)\s*-?%\}.*?\{%-?\s*end\1\s*-?%\}#s', '', $body) ?? $body;
            $body = preg_replace('#\{%-?\s*liquid\b.*?-?%\}#s', '', $body) ?? $body;   // {% liquid %} blocks are checked by the compiler
            foreach (['if', 'unless', 'for', 'case', 'capture', 'form', 'paginate', 'style'] as $tag) {
                $o = preg_match_all('/\{%-?\s*' . $tag . '\b/', $body);
                $e = preg_match_all('/\{%-?\s*end' . $tag . '\s*-?%\}/', $body);
                if ($o !== $e) {
                    throw new ApiException('Not saved. "{% ' . $tag . ' %}" is opened ' . $o . ' time(s) but closed ' . $e . ' time(s) with {% end' . $tag . ' %}. Add or remove the missing one.', 422);
                }
            }
        }
        return $warn;
    }
}