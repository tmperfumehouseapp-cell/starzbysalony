<?php

declare(strict_types=1);

namespace App\Theme;

use App\Core\Database;
use App\Services\SearchFilters;

/**
 * Storefront filters and sorting for collection and search pages.
 *
 * Which filters exist is managed in the admin (Online Store > Search & Discovery) and kept in the table search_filters
 * (see App\Services\SearchFilters). This class turns them into what the theme reads (collection.filters / search.filters),
 * applies what the visitor chose (?filter.p.m.custom.gender=Male) and counts the products.
 */
final class Facets
{
    /** The raw query string of the page being built; filters can repeat a name (filter.p.tag=a&filter.p.tag=b). */
    public static string $raw = '';

    /** @var list<array<string,mixed>>|null */
    private static ?array $defs = null;
    /** @var array<string,array<string,mixed>> */
    private static array $memo = [];

    // ------------------------------------------------------------------ sorting

    /** @return list<array{name:string,value:string}> */
    public static function sortOptions(bool $search = false): array
    {
        $o = [];
        if ($search) {
            $o[] = ['name' => 'Relevance', 'value' => 'relevance'];
        } else {
            $o[] = ['name' => 'Featured', 'value' => 'manual'];
        }
        return array_merge($o, [
            ['name' => 'Best selling', 'value' => 'best-selling'],
            ['name' => 'Alphabetically, A-Z', 'value' => 'title-ascending'],
            ['name' => 'Alphabetically, Z-A', 'value' => 'title-descending'],
            ['name' => 'Price, low to high', 'value' => 'price-ascending'],
            ['name' => 'Price, high to low', 'value' => 'price-descending'],
            ['name' => 'Date, old to new', 'value' => 'created-ascending'],
            ['name' => 'Date, new to old', 'value' => 'created-descending'],
        ]);
    }

    // ------------------------------------------------------------------ the filters of the shop

    /** @return list<array<string,mixed>> the filters that are switched on */
    public static function defs(): array
    {
        if (self::$defs !== null) {
            return self::$defs;
        }
        $out = [];
        try {
            SearchFilters::ensureFresh();
            foreach (SearchFilters::rows() as $f) {
                if (!$f['enabled']) {
                    continue;
                }
                $f['param'] = SearchFilters::param($f);
                if ($f['param'] === '' || ($f['source'] === 'tag' && !$f['config']['tags'])) {
                    continue;
                }
                $out[] = $f;
            }
        } catch (\Throwable $e) {
            app_log('Facets::defs: ' . $e->getMessage());
        }
        return self::$defs = $out;
    }

    // ------------------------------------------------------------------ what the visitor chose

    /** @return array<string,list<string>> filter.* name => values */
    public static function params(): array
    {
        $out = [];
        foreach (explode('&', self::$raw) as $kv) {
            if ($kv === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
            $k = urldecode($k);
            $v = trim(urldecode($v));
            if (str_starts_with($k, 'filter.') && $v !== '') {
                $out[$k][] = $v;
            }
        }
        return $out;
    }

    private static function num(string $s): ?float
    {
        $s = preg_replace('/[^0-9.]/', '', str_replace(',', '', $s)) ?? '';
        return $s === '' || !is_numeric($s) ? null : (float) $s;
    }

    private static function inList(array $vals): array
    {
        return [implode(',', array_fill(0, count($vals), '?')), array_values($vals)];
    }

    private const IN_STOCK = 'EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND (v.track_inventory = 0 OR v.inventory_policy = \'continue\' OR v.inventory_qty > 0))';

    /**
     * SQL for ONE filter from what the visitor chose; '' when it is not in use.
     * @return array{0:string,1:list<mixed>}
     */
    private static function cond(array $d, array $q): array
    {
        $p = (string) $d['param'];
        switch ((string) $d['source']) {
            case 'availability':
                $v = array_unique($q[$p] ?? []);
                $in = in_array('1', $v, true);
                $out = in_array('0', $v, true);
                if ($in && !$out) {
                    return [' AND ' . self::IN_STOCK, []];
                }
                if ($out && !$in) {
                    return [' AND NOT ' . self::IN_STOCK, []];
                }
                return ['', []];
            case 'price':
                $sql = '';
                $par = [];
                $gte = self::num((string) (($q[$p . '.gte'] ?? [''])[0]));
                $lte = self::num((string) (($q[$p . '.lte'] ?? [''])[0]));
                if ($gte !== null) {
                    $sql .= ' AND p.price_min >= ?';
                    $par[] = $gte;
                }
                if ($lte !== null) {
                    $sql .= ' AND p.price_min <= ?';
                    $par[] = $lte;
                }
                return [$sql, $par];
            case 'product_type':
            case 'vendor':
                $v = $q[$p] ?? [];
                if (!$v) {
                    return ['', []];
                }
                [$ph, $par] = self::inList($v);
                return [' AND p.' . ($d['source'] === 'vendor' ? 'vendor' : 'product_type') . ' IN (' . $ph . ')', $par];
            default:    // metafield, option, tag: copied into product_facets
                $v = $q[$p] ?? [];
                if (!$v) {
                    return ['', []];
                }
                [$ph, $par] = self::inList(SearchFilters::expand($d['config'], $v));
                return [' AND EXISTS (SELECT 1 FROM product_facets x WHERE x.product_id = p.id AND x.filter_id = ? AND x.value IN (' . $ph . '))', array_merge([(int) $d['id']], $par)];
        }
    }

    /**
     * SQL for everything the visitor chose, to add to a query on "products p".
     * @return array{0:string,1:list<mixed>}
     */
    public static function sql(?string $except = null): array
    {
        $q = self::params();
        $sql = '';
        $par = [];
        foreach (self::defs() as $d) {
            if ($except !== null && $d['param'] === $except) {
                continue;
            }
            [$s, $p] = self::cond($d, $q);
            $sql .= $s;
            array_push($par, ...$p);
        }
        return [$sql, $par];
    }

    // ------------------------------------------------------------------ the filter objects the theme reads

    /** link to the same page without one chosen value (or all values of one filter when $value is null) */
    private static function urlWithout(string $param, ?string $value): string
    {
        $keep = [];
        foreach (explode('&', self::$raw) as $kv) {
            if ($kv === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
            $k = urldecode($k);
            if (in_array($k, ['section_id', 'sections', 'page'], true)) {
                continue;
            }
            $match = $k === $param || str_starts_with($k, $param . '.');
            if ($match && ($value === null || urldecode($v) === $value || $k !== $param)) {
                continue;
            }
            $keep[] = $kv;
        }
        $path = Site::encodePath(Data::$currentPath ?: '/');
        return $path . ($keep ? '?' . implode('&', $keep) : '');
    }

    /**
     * The filters for a page, with counts. $from and $where describe the products of the page, for example
     *   "products p JOIN collection_products cp ON cp.product_id = p.id", "cp.collection_id = ? AND p.status = 'active'".
     * $kind is 'collection' or 'search': a filter can be limited to one of them.
     * @param list<mixed> $params
     * @return list<array<string,mixed>>
     */
    public static function filters(string $from, string $where, array $params, string $kind = 'collection'): array
    {
        $lean = !(($_GET['tm_full_filters'] ?? '') === '1') && Speed::on('lean_filters');
        $key = md5($from . '|' . $where . '|' . json_encode($params) . '|' . self::$raw . '|' . $kind . '|' . ($lean ? 'lean' : 'full'));
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        $q = self::params();
        $out = [];
        foreach (self::defs() as $d) {
            $showOn = (string) $d['show_on'];
            if ($showOn === 'collections' && $kind !== 'collection' || $showOn === 'search' && $kind !== 'search') {
                continue;
            }
            [$ex, $exPar] = self::sql((string) $d['param']);
            $src = (string) $d['source'];
            $param = (string) $d['param'];
            $cfg = $d['config'];

            if ($src === 'price') {
                $row = Database::one("SELECT MIN(p.price_min) lo, MAX(p.price_max) hi FROM {$from} WHERE {$where}{$ex}", array_merge($params, $exPar));
                $hi = $row && $row['hi'] !== null ? (int) ceil((float) $row['hi']) : 0;
                if ($hi <= 0) {
                    continue;
                }
                $gte = self::num((string) (($q[$param . '.gte'] ?? [''])[0]));
                $lte = self::num((string) (($q[$param . '.lte'] ?? [''])[0]));
                $out[] = [
                    'label' => $d['label'], 'param_name' => $param, 'type' => 'price_range', 'presentation' => 'text',
                    'range_max' => $hi * 100,
                    'min_value' => ['param_name' => $param . '.gte', 'value' => $gte !== null ? (int) round($gte * 100) : null],
                    'max_value' => ['param_name' => $param . '.lte', 'value' => $lte !== null ? (int) round($lte * 100) : null],
                    'values' => [], 'active_values' => [], 'url_to_remove' => self::urlWithout($param, null),
                ];
                continue;
            }

            $counts = [];
            $labels = [];
            $gc = [];
            if ($src === 'availability') {
                foreach (Database::all('SELECT IF(' . self::IN_STOCK . ", 1, 0) v, COUNT(*) c FROM {$from} WHERE {$where}{$ex} GROUP BY v", array_merge($params, $exPar)) as $r) {
                    $counts[(string) $r['v']] = (int) $r['c'];
                    $labels[(string) $r['v']] = (int) $r['v'] === 1 ? 'In stock' : 'Out of stock';
                }
                krsort($counts);
            } elseif ($src === 'product_type' || $src === 'vendor') {
                $col = $src === 'vendor' ? 'p.vendor' : 'p.product_type';
                foreach (Database::all("SELECT {$col} v, COUNT(*) c FROM {$from} WHERE {$where}{$ex} AND {$col} <> '' GROUP BY {$col}", array_merge($params, $exPar)) as $r) {
                    $counts[(string) $r['v']] = (int) $r['c'];
                }
            } else {
                $gc = SearchFilters::groupCounts($d, $from, $where . $ex, array_merge($params, $exPar));
                $sql = "SELECT x.value v, COUNT(DISTINCT p.id) c FROM {$from} JOIN product_facets x ON x.product_id = p.id AND x.filter_id = ? WHERE {$where}{$ex} GROUP BY x.value";
                foreach (Database::all($sql, array_merge([(int) $d['id']], $params, $exPar)) as $r) {
                    $counts[(string) $r['v']] = (int) $r['c'];
                }
            }
            // a value the visitor has chosen stays in the list even when nothing is left for it
            foreach ($q[$param] ?? [] as $v) {
                $counts[$v] ??= 0;
            }
            if ($src === 'availability') {
                $list = [];
                foreach ($counts as $v => $c) {
                    $list[] = ['value' => (string) $v, 'label' => $labels[(string) $v] ?? ((string) $v === '1' ? 'In stock' : 'Out of stock'), 'count' => $c, 'hidden' => false];
                }
            } else {
                $list = SearchFilters::arrange($counts, $cfg, $gc ?? []);
            }
            $values = [];
            $active = [];
            foreach ($list as $r) {
                $isActive = in_array($r['value'], $q[$param] ?? [], true);
                if ($r['hidden'] && !$isActive) {
                    continue;
                }
                $item = [
                    'label' => $r['label'], 'value' => $r['value'], 'param_name' => $param, 'count' => $r['count'], 'active' => $isActive,
                    'url_to_remove' => $isActive ? self::urlWithout($param, $r['value']) : '', 'swatch' => null, 'image' => null,
                ];
                $values[] = $item;
                if ($isActive) {
                    $active[] = $item;
                }
            }
            if (!$values) {
                continue;
            }
            // very long lists (hundreds of notes / brands) are cut: the first values + every chosen one; "Show all" brings the rest
            $total = count($values);
            if ($lean && $total > Speed::LEAN_LIMIT) {
                $values = array_values(array_filter($values, static fn(array $v, int $i): bool => $i < Speed::LEAN_LIMIT || $v['active'], ARRAY_FILTER_USE_BOTH));
            }
            $out[] = [
                'label' => $d['label'], 'param_name' => $param, 'type' => 'list', 'presentation' => 'text',
                'tm_total' => $total, 'tm_more' => $total - count($values),
                'values' => $values, 'active_values' => $active, 'url_to_remove' => self::urlWithout($param, null),
                'range_max' => 0, 'min_value' => ['param_name' => '', 'value' => null], 'max_value' => ['param_name' => '', 'value' => null],
            ];
        }
        return self::$memo[$key] = $out;
    }

    /** Number of products on the page after the filters. */
    public static function count(string $from, string $where, array $params): int
    {
        [$ex, $exPar] = self::sql();
        return (int) Database::value("SELECT COUNT(DISTINCT p.id) FROM {$from} WHERE {$where}{$ex}", array_merge($params, $exPar));
    }
}