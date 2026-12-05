<?php
/**
 * SearchFilters: the filters shown on collection and search pages (Shopify's "Search & Discovery > Filters").
 *
 * Each filter has a label, a source (a product metafield, a product option such as Brand, tags, product type, vendor,
 * price or availability), an order, an on/off switch and small settings (rename, hide and order values).
 * Values of metafields, options and tags are copied into product_facets (one row per product and value) so that
 * counting and filtering stay fast; lists such as ["Male","Female"] are split, extra spaces are removed.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Cache;
use App\Core\Database;

final class SearchFilters
{
    public const SOURCES = [
        'metafield'    => 'Product metafield',
        'option'       => 'Product option',
        'tag'          => 'Tags',
        'product_type' => 'Product type',
        'vendor'       => 'Vendor',
        'price'        => 'Price',
        'availability' => 'Availability',
    ];
    /** sources whose values are copied into product_facets */
    public const INDEXED = ['metafield', 'option', 'tag'];

    private static bool $ready = false;
    /** @var list<array<string,mixed>>|null */
    private static ?array $rows = null;

    /** The filters the live shop has today; added once, when the first filter table is made. */
    private const STARTER = [
        ['Gender',                   'metafield', 'custom.gender'],
        ['BRAND',                    'option',    'Brand'],
        ['Longevity',                'metafield', 'custom.longevity'],
        ['Shop by Occasion',         'metafield', 'custom.shoy_by_category'],
        ['Award Winning Fragrances', 'option',    'Award Winning Fragrances'],
        ['Notes',                    'metafield', 'custom.notes'],
    ];

    public static function ensureTables(): void
    {
        if (self::$ready) {
            return;
        }
        Database::execute("CREATE TABLE IF NOT EXISTS search_filters (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            label       VARCHAR(150) NOT NULL,
            source      VARCHAR(20)  NOT NULL,
            source_key  VARCHAR(200) NOT NULL DEFAULT '',
            position    INT NOT NULL DEFAULT 0,
            enabled     TINYINT(1) NOT NULL DEFAULT 1,
            show_on     VARCHAR(12) NOT NULL DEFAULT 'all',
            config      MEDIUMTEXT NULL,
            updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS product_facets (
            filter_id   INT UNSIGNED NOT NULL,
            value       VARCHAR(190) NOT NULL,
            product_id  BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (filter_id, value, product_id),
            KEY idx_pf_product (product_id, filter_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
        if (Database::value("SELECT svalue FROM site_settings WHERE skey = 'filters.seeded'") === null) {
            $pos = 0;
            foreach (self::STARTER as [$label, $src, $key]) {
                Database::execute('INSERT INTO search_filters (label, source, source_key, position) VALUES (?,?,?,?)', [$label, $src, $key, ++$pos]);
            }
            Database::execute("INSERT INTO site_settings (skey, svalue) VALUES ('filters.seeded', '1') ON DUPLICATE KEY UPDATE svalue = '1'");
            self::reindex();
        }
    }

    // ------------------------------------------------------------------ the filters

    /** @return list<array<string,mixed>> all filters in order, with the settings decoded */
    public static function rows(bool $fresh = false): array
    {
        if (self::$rows !== null && !$fresh) {
            return self::$rows;
        }
        try {
            $all = Database::all('SELECT * FROM search_filters ORDER BY position, id');
        } catch (\Throwable) {
            self::ensureTables();
            $all = Database::all('SELECT * FROM search_filters ORDER BY position, id');
        }
        $out = [];
        foreach ($all as $r) {
            $out[] = self::shape($r);
        }
        return self::$rows = $out;
    }

    public static function find(int $id): ?array
    {
        self::ensureTables();
        $r = Database::one('SELECT * FROM search_filters WHERE id = ?', [$id]);
        return $r ? self::shape($r) : null;
    }

    private static function shape(array $r): array
    {
        $c = json_decode((string) ($r['config'] ?? ''), true);
        $c = is_array($c) ? $c : [];
        return [
            'id' => (int) $r['id'], 'label' => (string) $r['label'], 'source' => (string) $r['source'], 'source_key' => (string) $r['source_key'],
            'position' => (int) $r['position'], 'enabled' => (int) $r['enabled'] === 1, 'show_on' => (string) $r['show_on'],
            'config' => [
                'sort'   => in_array($c['sort'] ?? '', ['alpha', 'count', 'custom'], true) ? $c['sort'] : 'alpha',
                'order'  => array_values(array_map('strval', (array) ($c['order'] ?? []))),
                'hide'   => array_values(array_map('strval', (array) ($c['hide'] ?? []))),
                'rename' => is_array($c['rename'] ?? null) ? array_map('strval', $c['rename']) : [],
                'tags'   => array_values(array_map('strval', (array) ($c['tags'] ?? []))),
                'groups' => self::groups($c['groups'] ?? []),
            ],
        ];
    }

    /** @return list<array{id:string,label:string,values:list<string>,alias:string}> */
    private static function groups(mixed $raw): array
    {
        $out = [];
        foreach ((array) $raw as $g) {
            if (!is_array($g) || trim((string) ($g['label'] ?? '')) === '') {
                continue;
            }
            $out[] = [
                'id' => preg_replace('/[^a-z0-9]/i', '', (string) ($g['id'] ?? '')) ?: substr(md5((string) $g['label']), 0, 8),
                'label' => trim((string) $g['label']),
                'values' => array_values(array_map('strval', (array) ($g['values'] ?? []))),
                'alias' => trim((string) ($g['alias'] ?? '')),
            ];
        }
        return $out;
    }

    /** What goes in the page address for a group: the old Shopify id when the shop typed one, otherwise group:<id>. */
    public static function token(array $g): string
    {
        return $g['alias'] !== '' ? $g['alias'] : 'group:' . $g['id'];
    }

    /** Values chosen by a visitor with every group token replaced by the values inside the group. */
    public static function expand(array $cfg, array $chosen): array
    {
        $map = [];
        foreach ($cfg['groups'] ?? [] as $g) {
            $map[self::token($g)] = $g['values'];
            $map['group:' . $g['id']] = $g['values'];
        }
        $out = [];
        foreach ($chosen as $v) {
            foreach ($map[$v] ?? [$v] as $x) {
                $out[$x] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * Number of products for each group of one filter, token => count, within the products given by $from / $where.
     * @return array<string,int>
     */
    public static function groupCounts(array $f, string $from, string $where, array $params): array
    {
        $out = [];
        foreach ($f['config']['groups'] ?? [] as $g) {
            if (!$g['values']) {
                continue;
            }
            $ph = implode(',', array_fill(0, count($g['values']), '?'));
            $out[self::token($g)] = (int) Database::value("SELECT COUNT(DISTINCT p.id) FROM {$from} JOIN product_facets x ON x.product_id = p.id AND x.filter_id = ? AND x.value IN ({$ph}) WHERE {$where}", array_merge([(int) $f['id']], $g['values'], $params));
        }
        return $out;
    }

    /** The name used in the page address, same as Shopify where there is one (filter.p.m.custom.gender, filter.v.option.brand). */
    public static function param(array $f): string
    {
        $slug = fn(string $s): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
        return match ($f['source']) {
            'metafield'    => 'filter.p.m.' . strtolower($f['source_key']),
            'option'       => 'filter.v.option.' . $slug($f['source_key']),
            'tag'          => 'filter.p.tags-' . $f['id'],
            'product_type' => 'filter.p.product_type',
            'vendor'       => 'filter.p.vendor',
            'price'        => 'filter.v.price',
            'availability' => 'filter.v.availability',
            default        => '',
        };
    }

    // ------------------------------------------------------------------ copying values into product_facets

    /** One value cleaned: spaces collapsed, stray commas / semicolons / bars at the ends removed ("Amber," and ", Fresh Petals"). */
    public static function tidy(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s), " \t\n\r,;|");
    }

    /** @return list<string> the clean values inside one metafield value ("[\"Male\",\" Female \"]" gives Male, Female) */
    private static function parts(string $raw, array &$gids): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $items = [$raw];
        if ($raw[0] === '[') {
            $j = json_decode($raw, true);
            if (is_array($j)) {
                $items = $j;
            }
        }
        $out = [];
        foreach ($items as $it) {
            if (is_array($it) || is_object($it)) {
                continue;
            }
            $s = self::tidy((string) $it);
            if ($s === '') {
                continue;
            }
            if (str_starts_with($s, 'gid://')) {
                if ($gids === []) {
                    foreach (Database::all('SELECT shopify_gid, display FROM metaobjects') as $m) {
                        $gids[(string) $m['shopify_gid']] = trim((string) $m['display']);
                    }
                    $gids['__loaded'] = '';
                }
                $s = $gids[$s] ?? '';
                if ($s === '') {
                    continue;
                }
            }
            $out[] = mb_substr($s, 0, 190);
        }
        return $out;
    }

    /** Copies the values of one filter (or all) into product_facets. Returns [filter id => number of rows]. */
    public static function reindex(?int $onlyId = null): array
    {
        self::ensureTables();
        $done = [];
        $gids = [];
        foreach (self::rows(true) as $f) {
            if (($onlyId !== null && $f['id'] !== $onlyId) || !in_array($f['source'], self::INDEXED, true)) {
                continue;
            }
            $pairs = [];
            if ($f['source'] === 'metafield') {
                [$ns, $key] = array_pad(explode('.', $f['source_key'], 2), 2, '');
                foreach (Database::all('SELECT product_id, value FROM product_metafields WHERE namespace = ? AND mkey = ?', [$ns, $key]) as $r) {
                    foreach (self::parts((string) $r['value'], $gids) as $v) {
                        $pairs[(int) $r['product_id'] . "\0" . mb_strtolower($v)] = [(int) $r['product_id'], $v];
                    }
                }
            } elseif ($f['source'] === 'option') {
                foreach (Database::all('SELECT o.product_id, v.value FROM product_options o JOIN product_option_values v ON v.option_id = o.id WHERE LOWER(TRIM(o.name)) = LOWER(TRIM(?))', [$f['source_key']]) as $r) {
                    $v = self::tidy((string) $r['value']);
                    if ($v !== '') {
                        $pairs[(int) $r['product_id'] . "\0" . mb_strtolower($v)] = [(int) $r['product_id'], mb_substr($v, 0, 190)];
                    }
                }
            } else {
                $tags = $f['config']['tags'];
                if ($tags) {
                    $ph = implode(',', array_fill(0, count($tags), '?'));
                    foreach (Database::all("SELECT product_id, tag FROM product_tags WHERE tag IN ({$ph})", $tags) as $r) {
                        $v = self::tidy((string) $r['tag']);
                        $pairs[(int) $r['product_id'] . "\0" . mb_strtolower($v)] = [(int) $r['product_id'], mb_substr($v, 0, 190)];
                    }
                }
            }
            // "Unisex" and "UNISEX" are one choice, written the way most products write it
            $tally = [];
            foreach ($pairs as [, $v]) {
                $tally[mb_strtolower($v)][$v] = ($tally[mb_strtolower($v)][$v] ?? 0) + 1;
            }
            foreach ($pairs as $k => [$pid, $v]) {
                $best = $tally[mb_strtolower($v)];
                foreach ($best as $w => $n) {       // "Unisex" beats "UNISEX" and "unisex"; then the more common one
                    $best[$w] = $n + (mb_strtoupper((string) $w) !== (string) $w && mb_strtolower((string) $w) !== (string) $w ? 1000000 : 0);
                }
                arsort($best);
                $pairs[$k] = [$pid, (string) array_key_first($best)];
            }
            Database::transaction(function () use ($f, $pairs): void {
                Database::execute('DELETE FROM product_facets WHERE filter_id = ?', [$f['id']]);
                foreach (array_chunk(array_values($pairs), 400) as $chunk) {
                    $sql = 'INSERT IGNORE INTO product_facets (filter_id, value, product_id) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?)'));
                    $par = [];
                    foreach ($chunk as [$pid, $v]) {
                        array_push($par, $f['id'], $v, $pid);
                    }
                    Database::execute($sql, $par);
                }
            });
            $done[$f['id']] = count($pairs);
        }
        if ($onlyId === null) {
            // filters that no longer exist leave nothing behind
            Database::execute('DELETE FROM product_facets WHERE filter_id NOT IN (SELECT id FROM search_filters)');
        }
        self::setSetting('filters.signature', self::signature());
        Cache::flush('pages');
        return $done;
    }

    /** Changes to products, metafields, options or tags since the last copy. */
    private static function signature(): string
    {
        $a = Database::one('SELECT COUNT(*) c, MAX(updated_at) m FROM products');
        $b = Database::one('SELECT COUNT(*) c, MAX(id) m FROM product_metafields');
        $c = Database::one('SELECT COUNT(*) c, MAX(id) m FROM product_options');
        $d = Database::one('SELECT COUNT(*) c FROM product_tags');
        return implode('|', [$a['c'] ?? 0, $a['m'] ?? '', $b['c'] ?? 0, $b['m'] ?? 0, $c['c'] ?? 0, $c['m'] ?? 0, $d['c'] ?? 0]);
    }

    /** Called by the storefront: copies again when products changed (checked at most every 5 minutes). */
    public static function ensureFresh(): void
    {
        try {
            self::ensureTables();
            Cache::remember('filters.fresh', 300, function (): bool {
                if (self::getSetting('filters.signature') !== self::signature()) {
                    self::reindex();
                }
                return true;
            });
        } catch (\Throwable $e) {
            app_log('filters.ensureFresh: ' . $e->getMessage());
        }
    }

    public static function indexedAt(): ?string
    {
        $v = Database::value("SELECT updated_at FROM site_settings WHERE skey = 'filters.signature'");
        return $v !== null ? (string) $v : null;
    }

    private static function getSetting(string $k): ?string
    {
        $v = Database::value('SELECT svalue FROM site_settings WHERE skey = ?', [$k]);
        return $v === null ? null : (string) $v;
    }

    private static function setSetting(string $k, string $v): void
    {
        Database::execute('INSERT INTO site_settings (skey, svalue) VALUES (?,?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', [$k, $v]);
    }

    // ------------------------------------------------------------------ for the admin

    /** What a new filter can be made from, with how many products have it and a few example values. */
    public static function discover(): array
    {
        self::ensureTables();
        $gids = [];
        $skip = ['judgeme', 'mc-facebook', 'mm-google-shopping', 'reviews', 'global', 'seo', 'shopify--discovery--product_recommendation'];
        $ok = ['single_line_text_field', 'list.single_line_text_field', 'multi_line_text_field', 'number_integer', 'number_decimal', 'boolean', 'list.metaobject_reference', 'metaobject_reference', 'string', 'color'];
        $mf = [];
        $ph = implode(',', array_fill(0, count($skip), '?'));
        foreach (Database::all("SELECT namespace, mkey, MAX(type) type, COUNT(DISTINCT product_id) c FROM product_metafields WHERE namespace NOT IN ({$ph}) GROUP BY namespace, mkey ORDER BY c DESC", $skip) as $r) {
            if (!in_array($r['type'], $ok, true)) {
                continue;
            }
            $sample = [];
            foreach (Database::all('SELECT value FROM product_metafields WHERE namespace = ? AND mkey = ? LIMIT 30', [$r['namespace'], $r['mkey']]) as $s) {
                foreach (self::parts((string) $s['value'], $gids) as $v) {
                    $sample[$v] = true;
                }
                if (count($sample) >= 4) {
                    break;
                }
            }
            $mf[] = ['key' => $r['namespace'] . '.' . $r['mkey'], 'type' => (string) $r['type'], 'products' => (int) $r['c'], 'sample' => array_slice(array_keys($sample), 0, 4)];
        }
        $opt = [];
        foreach (Database::all('SELECT MIN(TRIM(name)) name, COUNT(DISTINCT product_id) c FROM product_options GROUP BY LOWER(TRIM(name)) ORDER BY c DESC') as $r) {
            $vals = array_column(Database::all('SELECT DISTINCT v.value FROM product_options o JOIN product_option_values v ON v.option_id = o.id WHERE LOWER(TRIM(o.name)) = LOWER(?) LIMIT 4', [$r['name']]), 'value');
            $opt[] = ['key' => (string) $r['name'], 'products' => (int) $r['c'], 'sample' => $vals];
        }
        $tags = [];
        foreach (Database::all('SELECT tag, COUNT(*) c FROM product_tags GROUP BY tag ORDER BY c DESC LIMIT 300') as $r) {
            $tags[] = ['tag' => (string) $r['tag'], 'products' => (int) $r['c']];
        }
        return [
            'metafields' => $mf, 'options' => $opt, 'tags' => $tags,
            'product_type' => (int) Database::value("SELECT COUNT(DISTINCT product_type) FROM products WHERE product_type <> ''"),
            'vendor' => (int) Database::value("SELECT COUNT(DISTINCT vendor) FROM products WHERE vendor <> ''"),
        ];
    }

    /**
     * The values of one filter with counts, in the order the shop chose.
     * @return array{values:list<array<string,mixed>>,raw:list<array<string,mixed>>,groups:array<string,int>,with:int,total:int}
     */
    public static function values(array $f): array
    {
        $total = (int) Database::value("SELECT COUNT(*) FROM products WHERE status = 'active'");
        $rows = [];
        $with = 0;
        if (in_array($f['source'], self::INDEXED, true)) {
            foreach (Database::all("SELECT x.value, COUNT(DISTINCT p.id) c FROM product_facets x JOIN products p ON p.id = x.product_id WHERE x.filter_id = ? AND p.status = 'active' GROUP BY x.value", [$f['id']]) as $r) {
                $rows[(string) $r['value']] = (int) $r['c'];
            }
            $with = (int) Database::value("SELECT COUNT(DISTINCT x.product_id) FROM product_facets x JOIN products p ON p.id = x.product_id WHERE x.filter_id = ? AND p.status = 'active'", [$f['id']]);
        } elseif ($f['source'] === 'product_type' || $f['source'] === 'vendor') {
            $col = $f['source'] === 'vendor' ? 'vendor' : 'product_type';
            foreach (Database::all("SELECT {$col} v, COUNT(*) c FROM products WHERE status = 'active' AND {$col} <> '' GROUP BY {$col}") as $r) {
                $rows[(string) $r['v']] = (int) $r['c'];
            }
            $with = array_sum($rows);
        } else {
            $with = $total;
        }
        $raw = [];
        foreach ($rows as $v => $c) {
            $raw[] = ['value' => (string) $v, 'count' => $c];
        }
        $gc = in_array($f['source'], self::INDEXED, true) ? self::groupCounts($f, 'products p', "p.status = 'active'", []) : [];
        return ['values' => self::arrange($rows, $f['config'], $gc), 'raw' => $raw, 'groups' => $gc, 'with' => $with, 'total' => $total];
    }

    /**
     * Quality check of one filter: products without a value, values written differently, values used once.
     * @return array<string,mixed>
     */
    public static function health(array $f): array
    {
        $v = self::values($f);
        $indexed = in_array($f['source'], self::INDEXED, true);
        $missing = $indexed ? max(0, $v['total'] - $v['with']) : 0;
        $titles = [];
        if ($missing > 0) {
            foreach (Database::all("SELECT p.title FROM products p WHERE p.status = 'active' AND NOT EXISTS (SELECT 1 FROM product_facets x WHERE x.product_id = p.id AND x.filter_id = ?) ORDER BY p.units_sold DESC LIMIT 5", [$f['id']]) as $r) {
                $titles[] = (string) $r['title'];
            }
        }
        $tidied = 0;
        if ($f['source'] === 'metafield') {
            [$ns, $key] = array_pad(explode('.', $f['source_key'], 2), 2, '');
            foreach (Database::all('SELECT value FROM product_metafields WHERE namespace = ? AND mkey = ?', [$ns, $key]) as $r) {
                $raw = trim((string) $r['value']);
                $items = [$raw];
                if ($raw !== '' && $raw[0] === '[' && is_array($j = json_decode($raw, true))) {
                    $items = $j;
                }
                foreach ($items as $it) {
                    if (is_scalar($it) && !str_starts_with((string) $it, 'gid://') && (string) $it !== self::tidy((string) $it)) {
                        $tidied++;
                    }
                }
            }
        }
        $once = 0;
        foreach ($v['values'] as $x) {
            if ($x['count'] === 1) {
                $once++;
            }
        }
        return [
            'products' => $v['total'], 'with_value' => $v['with'], 'missing' => $missing, 'missing_titles' => $titles,
            'tidied' => $tidied, 'values' => count($v['values']), 'used_once' => $once,
            'hidden' => count(array_filter($v['values'], fn($x) => $x['hidden'])),
        ];
    }

    /**
     * Applies the shop's choices to a list of value => count: groups made, hidden ones marked, names changed, ordered.
     * @param array<string,int> $rows
     * @return list<array{value:string,label:string,count:int,hidden:bool}>
     */
    public static function arrange(array $rows, array $cfg, array $groupCounts = []): array
    {
        foreach ($cfg['groups'] ?? [] as $g) {
            if (!$g['values']) {
                continue;
            }
            foreach ($g['values'] as $m) {
                unset($rows[$m]);
            }
            $t = self::token($g);
            $rows[$t] = $groupCounts[$t] ?? 0;
            $cfg['rename'][$t] = $g['label'];
        }
        $out = [];
        foreach ($rows as $v => $c) {
            $v = (string) $v;
            $out[] = ['value' => $v, 'label' => ($cfg['rename'][$v] ?? '') !== '' ? $cfg['rename'][$v] : $v, 'count' => (int) $c, 'hidden' => in_array($v, $cfg['hide'], true)];
        }
        $alpha = fn($a, $b) => strcasecmp($a['label'], $b['label']);
        if ($cfg['sort'] === 'count') {
            usort($out, fn($a, $b) => $b['count'] <=> $a['count'] ?: $alpha($a, $b));
        } elseif ($cfg['sort'] === 'custom') {
            $pos = array_flip($cfg['order']);
            usort($out, function ($a, $b) use ($pos, $alpha) {
                $pa = $pos[$a['value']] ?? PHP_INT_MAX;
                $pb = $pos[$b['value']] ?? PHP_INT_MAX;
                return $pa <=> $pb ?: $alpha($a, $b);
            });
        } else {
            usort($out, $alpha);
        }
        return $out;
    }
}