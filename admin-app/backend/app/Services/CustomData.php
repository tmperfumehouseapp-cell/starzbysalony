<?php
/**
 * CustomData: the shop's own data types, like Shopify's "Custom data".
 *   - metaobject types (perfume_note, ...) with their field list (metaobject_definitions)
 *   - metaobject entries (metaobjects table): list, open, save, add, delete
 *   - files used by custom fields (media_files): pictures (WebP) and voice notes / videos / PDFs (kept as they are)
 *   - names + pictures of linked items, so the admin can show "Vanilla" instead of gid://shopify/Metaobject/123
 *
 * Ids: items copied from Shopify keep their Shopify id (gid://shopify/...). Items made here get gid://tmph/<Kind>/<our id>.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class CustomData
{
    /** A linked item id: copied from Shopify or made in this admin. */
    public const GID = '#^gid://(shopify|tmph)/([A-Za-z]+)/(\d+)$#';

    /** Field types an entry / product field can have, and how the admin edits them. */
    public const KIND = [
        'single_line_text_field' => 'text', 'url' => 'text', 'color' => 'text', 'date' => 'text', 'date_time' => 'text',
        'multi_line_text_field' => 'textarea', 'rich_text_field' => 'json',
        'number_integer' => 'number', 'number_decimal' => 'number',
        'boolean' => 'bool',
        'list.single_line_text_field' => 'list',
        'json' => 'json', 'rating' => 'json',
        'file_reference' => 'file', 'list.file_reference' => 'file',
        'metaobject_reference' => 'object', 'list.metaobject_reference' => 'object',
        'mixed_reference' => 'object', 'list.mixed_reference' => 'object',
        'product_reference' => 'product', 'list.product_reference' => 'product',
    ];

    private static bool $schemaOk = false;

    public static function ensureSchema(): void
    {
        if (self::$schemaOk) {
            return;
        }
        Database::execute('CREATE TABLE IF NOT EXISTS metaobject_definitions (
            type        VARCHAR(100) NOT NULL,
            name        VARCHAR(255) NOT NULL,
            display_key VARCHAR(100) NULL,
            fields_json MEDIUMTEXT NULL,
            updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        self::$schemaOk = true;
    }

    // ------------------------------------------------------------------
    // Types
    // ------------------------------------------------------------------

    /** Every type: from the copied definitions, plus types that only have entries. */
    public static function types(): array
    {
        self::ensureSchema();
        $out = [];
        foreach (Database::all('SELECT type, name, fields_json FROM metaobject_definitions ORDER BY name') as $d) {
            $out[$d['type']] = ['type' => (string) $d['type'], 'name' => (string) $d['name'], 'fields' => count(json_decode((string) $d['fields_json'], true) ?: []), 'entries' => 0];
        }
        foreach (Database::all('SELECT type, COUNT(*) n FROM metaobjects GROUP BY type') as $r) {
            $t = (string) $r['type'];
            $out[$t] ??= ['type' => $t, 'name' => self::niceName($t), 'fields' => count(self::fieldsOf($t)), 'entries' => 0];
            $out[$t]['entries'] = (int) $r['n'];
        }
        // the shop's own types first, Shopify's standard ones (shopify--color-pattern ...) after
        uasort($out, static fn($a, $b) => [str_starts_with($a['type'], 'shopify--'), strtolower($a['name'])] <=> [str_starts_with($b['type'], 'shopify--'), strtolower($b['name'])]);
        return array_values($out);
    }

    /** Field list of a type: [{key, name, type}] (from the definition, else from the entries). */
    public static function fieldsOf(string $type): array
    {
        self::ensureSchema();
        $def = Database::value('SELECT fields_json FROM metaobject_definitions WHERE type = ?', [$type]);
        $list = $def !== null ? (json_decode((string) $def, true) ?: []) : [];
        if ($list) {
            return array_values(array_filter($list, static fn($f) => is_array($f) && isset($f['key'])));
        }
        $seen = [];
        foreach (Database::all('SELECT fields_json FROM metaobjects WHERE type = ? LIMIT 50', [$type]) as $r) {
            foreach (json_decode((string) $r['fields_json'], true) ?: [] as $k => $f) {
                $seen[(string) $k] ??= ['key' => (string) $k, 'name' => self::niceName((string) $k), 'type' => is_array($f) ? (string) ($f['type'] ?? 'single_line_text_field') : 'single_line_text_field'];
            }
        }
        return array_values($seen);
    }

    public static function niceName(string $key): string
    {
        $n = trim(preg_replace('/[_-]+/', ' ', preg_replace('/^shopify--/', '', $key)) ?? $key);
        return mb_strtoupper(mb_substr($n, 0, 1)) . mb_substr($n, 1);
    }

    // ------------------------------------------------------------------
    // Entries
    // ------------------------------------------------------------------

    /** Entries of a type (search by name), 50 per page, with a small picture when the entry has one. */
    public static function entries(string $type, string $q = '', int $page = 1): array
    {
        $where = 'type = ?';
        $par = [$type];
        if ($q !== '') {
            $where .= ' AND (display LIKE ? OR handle LIKE ?)';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            array_push($par, $like, $like);
        }
        $total = (int) Database::value("SELECT COUNT(*) FROM metaobjects WHERE $where", $par);
        $page = max(1, $page);
        $rows = Database::all("SELECT id, shopify_gid, handle, display, fields_json FROM metaobjects WHERE $where ORDER BY display, id LIMIT 50 OFFSET " . (($page - 1) * 50), $par);
        $items = [];
        foreach ($rows as $r) {
            $items[] = ['id' => (int) $r['id'], 'gid' => (string) $r['shopify_gid'], 'handle' => (string) $r['handle'], 'name' => (string) ($r['display'] ?: $r['handle']), 'thumb' => self::entryThumb((string) $r['fields_json'])];
        }
        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / 50))];
    }

    /** One entry with every field of its type (empty ones too) and what linked items are called. */
    public static function entry(int $id): array
    {
        $r = Database::one('SELECT id, shopify_gid, type, handle, display, fields_json FROM metaobjects WHERE id = ?', [$id]);
        if (!$r) {
            throw new ApiException('This entry was not found. It may have been deleted.', 404);
        }
        $vals = json_decode((string) $r['fields_json'], true) ?: [];
        $fields = [];
        foreach (self::fieldsOf((string) $r['type']) as $f) {
            $v = $vals[$f['key']] ?? null;
            $fields[] = self::fieldOut($f['key'], (string) ($f['name'] ?? $f['key']), (string) (is_array($v) && !empty($v['type']) ? $v['type'] : $f['type']), is_array($v) ? (string) ($v['value'] ?? '') : (string) ($v ?? ''));
            unset($vals[$f['key']]);
        }
        foreach ($vals as $k => $v) {        // a value whose field is not in the definition any more
            $fields[] = self::fieldOut((string) $k, self::niceName((string) $k), is_array($v) ? (string) ($v['type'] ?? 'single_line_text_field') : 'single_line_text_field', is_array($v) ? (string) ($v['value'] ?? '') : (string) $v);
        }
        $used = self::usedBy((string) $r['shopify_gid']);
        return ['id' => (int) $r['id'], 'gid' => (string) $r['shopify_gid'], 'type' => (string) $r['type'], 'type_name' => self::typeName((string) $r['type']),
            'handle' => (string) $r['handle'], 'name' => (string) ($r['display'] ?: $r['handle']), 'fields' => $fields, 'used_by' => $used];
    }

    /** A blank entry of a type (for "Add entry"). */
    public static function blank(string $type): array
    {
        if (!preg_match('/^[a-z0-9_-]{1,100}$/i', $type)) {
            throw new ApiException('Unknown type.', 422);
        }
        $fields = array_map(static fn($f) => self::fieldOut($f['key'], (string) ($f['name'] ?? $f['key']), (string) $f['type'], ''), self::fieldsOf($type));
        if (!$fields) {
            throw new ApiException('This type has no fields yet. Copy custom data from Shopify first.', 422);
        }
        return ['id' => 0, 'gid' => '', 'type' => $type, 'type_name' => self::typeName($type), 'handle' => '', 'name' => '', 'fields' => $fields, 'used_by' => 0];
    }

    /** Save an entry (id 0 = new). $values: key => value as the admin sends it. Returns the saved entry. */
    public static function save(int $id, string $type, string $handle, array $values): array
    {
        $defs = [];
        foreach (self::fieldsOf($type) as $f) {
            $defs[$f['key']] = $f;
        }
        $cur = [];
        if ($id > 0) {
            $row = Database::one('SELECT type, fields_json FROM metaobjects WHERE id = ?', [$id]);
            if (!$row) {
                throw new ApiException('This entry was not found. It may have been deleted.', 404);
            }
            $type = (string) $row['type'];
            $cur = json_decode((string) $row['fields_json'], true) ?: [];
            foreach ($cur as $k => $v) {
                $defs[$k] ??= ['key' => $k, 'name' => self::niceName((string) $k), 'type' => is_array($v) ? (string) ($v['type'] ?? 'single_line_text_field') : 'single_line_text_field'];
            }
        } elseif (!$defs) {
            throw new ApiException('This type has no fields yet. Copy custom data from Shopify first.', 422);
        }

        foreach ($values as $k => $v) {
            $k = (string) $k;
            if (!isset($defs[$k])) {
                throw new ApiException('Unknown field "' . $k . '".', 422);
            }
            $t = (string) $defs[$k]['type'];
            $val = self::normalize($defs[$k]['name'] ?? $k, $t, $v);
            if ($val === null) {
                unset($cur[$k]);
            } else {
                $cur[$k] = ['type' => $t, 'value' => $val];
            }
        }
        if (!$cur) {
            throw new ApiException('Fill in at least one field.', 422);
        }

        // the name shown in lists: the definition's display field, else the first text field
        $dk = Database::value('SELECT display_key FROM metaobject_definitions WHERE type = ?', [$type]);
        $display = '';
        if ($dk && isset($cur[$dk])) {
            $display = (string) $cur[$dk]['value'];
        }
        if ($display === '') {
            foreach ($cur as $f) {
                if (in_array($f['type'], ['single_line_text_field', 'multi_line_text_field'], true) && trim((string) $f['value']) !== '') {
                    $display = (string) $f['value'];
                    break;
                }
            }
        }
        $display = mb_substr(trim($display), 0, 500);

        $handle = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $handle !== '' ? $handle : ($display !== '' ? $display : $type)) ?? '', '-'));
        $handle = mb_substr($handle !== '' ? $handle : 'entry', 0, 200);
        $json = json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return Database::transaction(function () use ($id, $type, $handle, $display, $json): array {
            $h = $handle;
            for ($i = 2; Database::value('SELECT id FROM metaobjects WHERE type = ? AND handle = ? AND id <> ?', [$type, $h, $id]); $i++) {
                $h = $handle . '-' . $i;
            }
            if ($id > 0) {
                Database::execute('UPDATE metaobjects SET handle = ?, display = ?, fields_json = ? WHERE id = ?', [$h, $display ?: null, $json, $id]);
            } else {
                $id = Database::insert('metaobjects', ['type' => $type, 'handle' => $h, 'display' => $display ?: null, 'fields_json' => $json]);
                Database::execute('UPDATE metaobjects SET shopify_gid = ? WHERE id = ?', ['gid://tmph/Metaobject/' . $id, $id]);
            }
            return self::entry($id);
        });
    }

    /** Delete an entry that no product uses. */
    public static function delete(int $id): void
    {
        $r = Database::one('SELECT shopify_gid FROM metaobjects WHERE id = ?', [$id]);
        if (!$r) {
            return;
        }
        $n = self::usedBy((string) $r['shopify_gid']);
        if ($n > 0) {
            throw new ApiException('This entry is used by ' . $n . ' product' . ($n === 1 ? '' : 's') . '. Remove it from ' . ($n === 1 ? 'that product' : 'those products') . ' first.', 422);
        }
        Database::execute('DELETE FROM metaobjects WHERE id = ?', [$id]);
    }

    /** How many products point to an item. */
    public static function usedBy(string $gid): int
    {
        if ($gid === '') {
            return 0;
        }
        return (int) Database::value('SELECT COUNT(DISTINCT product_id) FROM product_metafields WHERE value = ? OR value LIKE ?', [$gid, '%"' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $gid) . '"%']);
    }

    // ------------------------------------------------------------------
    // Field values
    // ------------------------------------------------------------------

    /** Checks a value for its type; returns the text to store, null = empty. */
    public static function normalize(string $label, string $type, mixed $v): ?string
    {
        $bad = static fn(string $why): ApiException => new ApiException('"' . $label . '": ' . $why, 422);
        $kind = self::KIND[$type] ?? 'text';
        $list = str_starts_with($type, 'list.');

        if (in_array($kind, ['file', 'object', 'product'], true)) {
            $ids = is_array($v) ? $v : ($v === null || $v === '' ? [] : [$v]);
            $out = [];
            foreach ($ids as $g) {
                if (!is_string($g) || !preg_match(self::GID, $g)) {
                    throw $bad('a linked item is not valid.');
                }
                if (!self::exists($g)) {
                    throw $bad('a linked item no longer exists. Pick it again.');
                }
                $out[] = $g;
            }
            $out = array_values(array_unique($out));
            if (!$out) {
                return null;
            }
            if (!$list && count($out) > 1) {
                throw $bad('only one item can be linked here.');
            }
            if (count($out) > 128) {
                throw $bad('up to 128 items.');
            }
            return $list ? json_encode($out, JSON_UNESCAPED_SLASHES) : $out[0];
        }
        if ($kind === 'list') {
            if (!is_array($v)) {
                throw $bad('expected a list.');
            }
            $out = [];
            foreach ($v as $x) {
                if (!is_scalar($x)) {
                    throw $bad('expected a list of text.');
                }
                $x = trim(preg_replace('/\s+/u', ' ', (string) $x) ?? '');
                if ($x !== '') {
                    $out[] = mb_substr($x, 0, 255);
                }
            }
            return $out ? json_encode(array_values(array_unique($out)), JSON_UNESCAPED_UNICODE) : null;
        }
        if ($kind === 'bool') {
            return $v === true || $v === 'true' ? 'true' : 'false';
        }
        if (!is_scalar($v) && $v !== null) {
            throw $bad('expected text.');
        }
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        if ($kind === 'number') {
            if (!preg_match($type === 'number_integer' ? '/^-?\d{1,15}$/' : '/^-?\d{1,15}(\.\d{1,9})?$/', $s)) {
                throw $bad($type === 'number_integer' ? 'expected a whole number.' : 'expected a number.');
            }
            return $s;
        }
        if ($kind === 'json') {
            json_decode($s);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw $bad('this is not valid JSON.');
            }
            return $s;
        }
        if ($type === 'url' && !preg_match('#^(https?://|/)#i', $s)) {
            throw $bad('a link must start with https:// or /.');
        }
        if ($type === 'color' && !preg_match('/^#[0-9a-f]{6}$/i', $s)) {
            throw $bad('a colour looks like #1a2b3c.');
        }
        if ($kind === 'textarea') {
            return mb_substr($s, 0, 65000);
        }
        return mb_substr(preg_replace('/\s+/u', ' ', $s) ?? $s, 0, 2048);
    }

    /** Does a linked item exist here? */
    public static function exists(string $gid): bool
    {
        if (!preg_match(self::GID, $gid, $m)) {
            return false;
        }
        return match ($m[2]) {
            'Metaobject' => (bool) Database::value('SELECT 1 FROM metaobjects WHERE shopify_gid = ?', [$gid]),
            'Product'    => $m[1] === 'shopify'
                ? (bool) Database::value('SELECT 1 FROM products WHERE shopify_id = ?', [(int) $m[3]])
                : (bool) Database::value('SELECT 1 FROM products WHERE id = ?', [(int) $m[3]]),
            default      => (bool) Database::value('SELECT 1 FROM media_files WHERE shopify_gid = ?', [$gid]),
        };
    }

    /** Linked ids in a stored value (one id or a JSON list). */
    public static function gidsIn(string $raw): array
    {
        $j = json_decode($raw, true);
        $out = [];
        foreach (is_array($j) ? $j : [$raw] as $x) {
            if (is_string($x) && preg_match(self::GID, $x)) {
                $out[] = $x;
            }
        }
        return $out;
    }

    /**
     * Name + picture (+ address for files) of linked items, in one go.
     * @return array<string,array{name:string,thumb:?string,url:?string,kind:string}>
     */
    public static function describe(array $gids): array
    {
        $out = [];
        $by = ['file' => [], 'Metaobject' => [], 'Product' => []];
        foreach (array_unique($gids) as $g) {
            if (preg_match(self::GID, (string) $g, $m)) {
                $k = in_array($m[2], ['Metaobject', 'Product'], true) ? $m[2] : 'file';
                $by[$k][] = (string) $g;
            }
        }
        foreach (array_chunk($by['file'], 200) as $c) {
            $ph = implode(',', array_fill(0, count($c), '?'));
            foreach (Database::all("SELECT shopify_gid, filename, path, original_url, mime_type FROM media_files WHERE shopify_gid IN ($ph)", $c) as $r) {
                $p = (string) $r['path'];
                $local = $p !== '' && $p[0] === '/';
                $isPic = !$local || str_ends_with($p, '.webp');
                $out[$r['shopify_gid']] = ['name' => (string) $r['filename'], 'kind' => 'file',
                    'thumb' => $local && $isPic ? $p : null, 'url' => $local ? $p : null, 'mime' => (string) ($r['mime_type'] ?? '')];
            }
        }
        foreach (array_chunk($by['Metaobject'], 200) as $c) {
            $ph = implode(',', array_fill(0, count($c), '?'));
            foreach (Database::all("SELECT shopify_gid, type, handle, display, fields_json FROM metaobjects WHERE shopify_gid IN ($ph)", $c) as $r) {
                $out[$r['shopify_gid']] = ['name' => (string) ($r['display'] ?: $r['handle']), 'kind' => 'object', 'type' => (string) $r['type'], 'thumb' => self::entryThumb((string) $r['fields_json']), 'url' => null];
            }
        }
        $shop = $own = [];
        foreach ($by['Product'] as $g) {
            preg_match(self::GID, $g, $m);
            if ($m[1] === 'shopify') {
                $shop[(int) $m[3]] = $g;
            } else {
                $own[(int) $m[3]] = $g;
            }
        }
        foreach ([['shopify_id', $shop], ['id', $own]] as [$col, $map]) {
            foreach (array_chunk(array_keys($map), 200) as $c) {
                $ph = implode(',', array_fill(0, count($c), '?'));
                foreach (Database::all("SELECT id, shopify_id, title, featured_image FROM products WHERE $col IN ($ph)", $c) as $r) {
                    $g = $map[(int) $r[$col]];
                    $fi = (string) ($r['featured_image'] ?? '');
                    $out[$g] = ['name' => (string) $r['title'], 'kind' => 'product', 'thumb' => $fi !== '' && $fi[0] === '/' ? $fi : null, 'url' => null];
                }
            }
        }
        return $out;
    }

    /** Small picture of an entry: its first file field that is a picture. */
    private static function entryThumb(string $fieldsJson): ?string
    {
        foreach (json_decode($fieldsJson, true) ?: [] as $f) {
            if (is_array($f) && str_contains((string) ($f['type'] ?? ''), 'file_reference') && !empty($f['value'])) {
                $g = self::gidsIn((string) $f['value'])[0] ?? null;
                if ($g !== null) {
                    $p = (string) Database::value('SELECT path FROM media_files WHERE shopify_gid = ?', [$g]);
                    if ($p !== '' && $p[0] === '/' && str_ends_with($p, '.webp')) {
                        return $p;
                    }
                }
            }
        }
        return null;
    }

    private static function typeName(string $type): string
    {
        self::ensureSchema();
        return (string) (Database::value('SELECT name FROM metaobject_definitions WHERE type = ?', [$type]) ?: self::niceName($type));
    }

    /** One field as the admin gets it: the value to edit + names/pictures of linked items. */
    private static function fieldOut(string $key, string $name, string $type, string $raw): array
    {
        $kind = self::KIND[$type] ?? 'text';
        $f = ['key' => $key, 'name' => $name, 'type' => $type, 'kind' => $kind, 'multi' => str_starts_with($type, 'list.')];
        if (in_array($kind, ['file', 'object', 'product'], true)) {
            $gids = self::gidsIn($raw);
            $d = self::describe($gids);
            $f['value'] = $gids;
            $f['refs'] = array_map(static fn($g) => ['gid' => $g] + ($d[$g] ?? ['name' => 'Missing item', 'thumb' => null, 'url' => null, 'kind' => $kind]), $gids);
        } elseif ($kind === 'list') {
            $j = json_decode($raw, true);
            $f['value'] = is_array($j) ? array_values(array_map(static fn($x) => is_scalar($x) ? (string) $x : '', $j)) : ($raw !== '' ? [$raw] : []);
        } elseif ($kind === 'bool') {
            $f['value'] = $raw === 'true';
        } else {
            $f['value'] = $raw;
        }
        return $f;
    }

    // ------------------------------------------------------------------
    // Pickers (admin): entries of a type / products, by name
    // ------------------------------------------------------------------

    public static function pickObjects(string $type, string $q): array
    {
        $where = '1 = 1';
        $par = [];
        if ($type !== '') {
            $where .= ' AND type = ?';
            $par[] = $type;
        }
        if ($q !== '') {
            $where .= ' AND (display LIKE ? OR handle LIKE ?)';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            array_push($par, $like, $like);
        }
        $out = [];
        foreach (Database::all("SELECT shopify_gid, type, handle, display, fields_json FROM metaobjects WHERE $where AND shopify_gid IS NOT NULL ORDER BY display LIMIT 40", $par) as $r) {
            $out[] = ['gid' => (string) $r['shopify_gid'], 'name' => (string) ($r['display'] ?: $r['handle']), 'type' => (string) $r['type'], 'thumb' => self::entryThumb((string) $r['fields_json'])];
        }
        return $out;
    }

    public static function pickProducts(string $q): array
    {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $out = [];
        foreach (Database::all('SELECT id, shopify_id, title, featured_image FROM products WHERE title LIKE ? OR handle LIKE ? ORDER BY units_sold DESC, id LIMIT 30', [$like, $like]) as $r) {
            $fi = (string) ($r['featured_image'] ?? '');
            $out[] = ['gid' => $r['shopify_id'] ? 'gid://shopify/Product/' . $r['shopify_id'] : 'gid://tmph/Product/' . $r['id'], 'name' => (string) $r['title'], 'thumb' => $fi !== '' && $fi[0] === '/' ? $fi : null];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Files (upload from the admin)
    // ------------------------------------------------------------------

    /** Save an uploaded file (picture -> WebP; voice note / video / PDF kept). Returns its id, name and address. */
    public static function upload(array $f): array
    {
        if (is_array($f['error'] ?? null)) {
            throw new ApiException('No file was received.', 422);
        }
        $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiException('This file is bigger than the server allows (' . ini_get('upload_max_filesize') . ').', 413);
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            throw new ApiException('The file could not be received. Please try again.', 422);
        }
        if ((int) $f['size'] > 25 * 1024 * 1024) {
            throw new ApiException('A file can be up to 25 MB.', 422);
        }
        $name = mb_substr(basename((string) ($f['name'] ?? 'file')), 0, 200);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $raw = (string) file_get_contents((string) $f['tmp_name']);
        $key = hash('sha256', $raw) . '|' . microtime(true);
        $store = new ImageStore();
        if (isset(ImageStore::RAW_EXT[$ext])) {
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($raw);
            $family = strtok(ImageStore::RAW_EXT[$ext], '/');
            if ($mime !== ImageStore::RAW_EXT[$ext] && !str_starts_with($mime, (string) $family . '/') && !($ext === 'm4a' && $mime === 'video/mp4')) {
                throw new ApiException('This file is not a real .' . $ext . ' file.', 422);
            }
            $path = $store->saveRaw($raw, 'files', $key, $ext);
            $mimeOut = ImageStore::RAW_EXT[$ext];
        } else {
            $path = $store->saveWebp($raw, 'files', $key);
            $mimeOut = 'image/webp';
        }
        if ($path === null) {
            throw new ApiException('This file cannot be used. Use a picture (JPG, PNG, WEBP, GIF), a voice note (MP3, M4A), a video (MP4) or a PDF.', 422);
        }
        $size = $mimeOut === 'image/webp' ? (@getimagesize(PUBLIC_PATH . $path) ?: [null, null]) : [null, null];
        $id = Database::insert('media_files', ['filename' => $name, 'path' => $path, 'mime_type' => $mimeOut, 'size_bytes' => (int) @filesize(PUBLIC_PATH . $path), 'width' => $size[0], 'height' => $size[1]]);
        $gid = 'gid://tmph/File/' . $id;
        Database::execute('UPDATE media_files SET shopify_gid = ? WHERE id = ?', [$gid, $id]);
        return ['gid' => $gid, 'name' => $name, 'kind' => 'file', 'url' => $path, 'thumb' => $mimeOut === 'image/webp' ? $path : null, 'mime' => $mimeOut];
    }

    // ------------------------------------------------------------------
    // Product fields overview
    // ------------------------------------------------------------------

    /** Every product field name with its type and how many products fill it. */
    public static function productFields(): array
    {
        $out = [];
        foreach (Database::all('SELECT namespace, mkey, type, COUNT(*) n FROM product_metafields GROUP BY namespace, mkey, type ORDER BY namespace, mkey') as $r) {
            $out[] = ['key' => $r['namespace'] . '.' . $r['mkey'], 'name' => self::niceName((string) $r['mkey']), 'type' => (string) $r['type'], 'products' => (int) $r['n']];
        }
        return $out;
    }
}
