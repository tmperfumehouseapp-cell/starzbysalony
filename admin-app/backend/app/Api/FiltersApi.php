<?php
/** Online Store > Search & Discovery > Filters. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Cache;
use App\Core\Database;
use App\Services\SearchFilters;

final class FiltersApi
{
    private const SHOW_ON = ['all', 'collections', 'search'];

    /** The table: every filter with how many products it reaches and a few values. */
    public function list(array $in): array
    {
        SearchFilters::ensureTables();
        $out = [];
        foreach (SearchFilters::rows(true) as $f) {
            $v = SearchFilters::values($f);
            $f['param'] = SearchFilters::param($f);
            $f['type'] = $f['source'] === 'price' ? 'Price range' : 'List';
            $f['source_name'] = SearchFilters::SOURCES[$f['source']] ?? $f['source'];
            $f['products'] = $v['with'];
            $f['total'] = $v['total'];
            $f['value_count'] = count($v['values']);
            $f['missing'] = in_array($f['source'], SearchFilters::INDEXED, true) ? max(0, $v['total'] - $v['with']) : 0;
            $f['used_once'] = count(array_filter($v['values'], fn($x) => $x['count'] === 1));
            $f['sample'] = array_slice(array_map(fn($x) => $x['label'], array_filter($v['values'], fn($x) => !$x['hidden'])), 0, 4);
            $out[] = $f;
        }
        return ['filters' => $out, 'sources' => SearchFilters::SOURCES, 'indexed_at' => SearchFilters::indexedAt()];
    }

    /** One filter with its values and the quality check. Param: id */
    public function get(array $in): array
    {
        $f = $this->need($in);
        $f['param'] = SearchFilters::param($f);
        $f['source_name'] = SearchFilters::SOURCES[$f['source']] ?? $f['source'];
        $v = SearchFilters::values($f);
        return ['filter' => $f, 'values' => $v['values'], 'raw' => $v['raw'], 'groups' => $v['groups'], 'health' => SearchFilters::health($f), 'indexed_at' => SearchFilters::indexedAt()];
    }

    /** What a new filter can be made from. */
    public function sources(array $in): array
    {
        $taken = [];
        foreach (SearchFilters::rows(true) as $f) {
            $taken[] = $f['source'] . '|' . strtolower($f['source_key']);
        }
        return ['sources' => SearchFilters::discover(), 'taken' => $taken, 'kinds' => SearchFilters::SOURCES];
    }

    /**
     * Create or change a filter.
     * Params: id (empty for new), label, source, source_key, show_on, enabled, config {sort, order, hide, rename, tags}
     */
    public function save(array $in): array
    {
        SearchFilters::ensureTables();
        $id = (int) ($in['id'] ?? 0);
        $old = $id ? SearchFilters::find($id) : null;
        if ($id && !$old) {
            throw new ApiException('This filter no longer exists. Reload the page.', 409);
        }

        $label = trim((string) preg_replace('/[\x00-\x1f\x7f\s]+/u', ' ', (string) ($in['label'] ?? '')));
        if ($label === '' || mb_strlen($label) > 60) {
            throw new ApiException('Give the filter a name of 1 to 60 characters.', 422);
        }
        $source = (string) ($old['source'] ?? $in['source'] ?? '');
        if (!isset(SearchFilters::SOURCES[$source])) {
            throw new ApiException('Choose where the filter gets its values.', 422);
        }
        $key = trim((string) ($old['source_key'] ?? $in['source_key'] ?? ''));
        $showOn = (string) ($in['show_on'] ?? 'all');
        if (!in_array($showOn, self::SHOW_ON, true)) {
            throw new ApiException('Choose where the filter is shown.', 422);
        }

        if ($source === 'metafield') {
            [$ns, $mk] = array_pad(explode('.', $key, 2), 2, '');
            if ($ns === '' || $mk === '' || !Database::value('SELECT 1 FROM product_metafields WHERE namespace = ? AND mkey = ? LIMIT 1', [$ns, $mk])) {
                throw new ApiException('No product has the metafield "' . $key . '".', 422);
            }
        } elseif ($source === 'option') {
            if ($key === '' || !Database::value('SELECT 1 FROM product_options WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1', [$key])) {
                throw new ApiException('No product has the option "' . $key . '".', 422);
            }
        } else {
            $key = '';
        }

        // the same source twice makes two filters that do the same thing
        foreach (SearchFilters::rows(true) as $o) {
            if ($o['id'] !== $id && $o['source'] === $source && strtolower($o['source_key']) === strtolower($key) && $source !== 'tag') {
                throw new ApiException('There is already a filter for ' . strtolower(SearchFilters::SOURCES[$source]) . ($key !== '' ? ' "' . $key . '"' : '') . ': "' . $o['label'] . '".', 422);
            }
        }

        $cfg = $this->cleanConfig(is_array($in['config'] ?? null) ? $in['config'] : [], $source);
        $enabled = array_key_exists('enabled', $in) ? (int) !empty($in['enabled']) : (int) ($old['enabled'] ?? true);
        $json = json_encode($cfg, JSON_UNESCAPED_UNICODE);

        if ($old) {
            Database::execute('UPDATE search_filters SET label = ?, show_on = ?, enabled = ?, config = ? WHERE id = ?', [$label, $showOn, $enabled, $json, $id]);
            $again = $source === 'tag' && $old['config']['tags'] !== $cfg['tags'];
        } else {
            $pos = (int) Database::value('SELECT COALESCE(MAX(position), 0) FROM search_filters') + 1;
            $id = Database::insert('search_filters', ['label' => $label, 'source' => $source, 'source_key' => $key, 'position' => $pos, 'enabled' => $enabled, 'show_on' => $showOn, 'config' => $json]);
            $again = true;
        }
        if ($again && in_array($source, SearchFilters::INDEXED, true)) {
            SearchFilters::reindex($id);
        }
        SearchFilters::rows(true);
        Cache::flush('pages');
        app_log('filters.save #' . $id . ' ' . $label);
        return $this->get(['id' => $id]);
    }

    /** New order. Param: ids [..] (all filters, first to last) */
    public function reorder(array $in): array
    {
        $ids = array_values(array_unique(array_map('intval', (array) ($in['ids'] ?? []))));
        if (!$ids) {
            throw new ApiException('Nothing to order.', 422);
        }
        Database::transaction(function () use ($ids): void {
            foreach ($ids as $i => $id) {
                Database::execute('UPDATE search_filters SET position = ? WHERE id = ?', [$i + 1, $id]);
            }
        });
        SearchFilters::rows(true);
        Cache::flush('pages');
        return $this->list([]);
    }

    /** Switch a filter on or off. Params: id, enabled */
    public function toggle(array $in): array
    {
        $f = $this->need($in);
        Database::execute('UPDATE search_filters SET enabled = ? WHERE id = ?', [empty($in['enabled']) ? 0 : 1, $f['id']]);
        SearchFilters::rows(true);
        Cache::flush('pages');
        return $this->list([]);
    }

    public function delete(array $in): array
    {
        $f = $this->need($in);
        Database::transaction(function () use ($f): void {
            Database::execute('DELETE FROM product_facets WHERE filter_id = ?', [$f['id']]);
            Database::execute('DELETE FROM search_filters WHERE id = ?', [$f['id']]);
        });
        SearchFilters::rows(true);
        Cache::flush('pages');
        app_log('filters.delete #' . $f['id'] . ' ' . $f['label']);
        return $this->list([]);
    }

    /** Read the products again (after an import or when values were changed in products). Param: id (optional) */
    public function reindex(array $in): array
    {
        SearchFilters::ensureTables();
        $id = (int) ($in['id'] ?? 0);
        if ($id) {
            $this->need($in);
        }
        SearchFilters::reindex($id ?: null);
        return $id ? $this->get(['id' => $id]) : $this->list([]);
    }

    // ------------------------------------------------------------------

    private function need(array $in): array
    {
        SearchFilters::ensureTables();
        $f = SearchFilters::find((int) ($in['id'] ?? 0));
        if (!$f) {
            throw new ApiException('This filter no longer exists. Reload the page.', 404);
        }
        return $f;
    }

    private function cleanConfig(array $c, string $source): array
    {
        $list = function ($v, int $max): array {
            $o = [];
            foreach ((array) $v as $x) {
                $x = trim((string) $x);
                if ($x !== '' && mb_strlen($x) <= 190) {
                    $o[$x] = true;
                }
                if (count($o) >= $max) {
                    break;
                }
            }
            return array_map('strval', array_keys($o));
        };
        $rename = [];
        foreach ((array) ($c['rename'] ?? []) as $k => $v) {
            $k = trim((string) $k);
            $v = trim((string) preg_replace('/\s+/u', ' ', (string) $v));
            if ($k !== '' && $v !== '' && $v !== $k) {
                $rename[$k] = mb_substr($v, 0, 100);
            }
        }
        $tags = $list($c['tags'] ?? [], 100);
        if ($source === 'tag' && !$tags) {
            throw new ApiException('Choose at least one tag for this filter.', 422);
        }
        $groups = [];
        $used = [];
        $ids = [];
        foreach ((array) ($c['groups'] ?? []) as $g) {
            if (!is_array($g)) {
                continue;
            }
            $gl = trim((string) preg_replace('/\s+/u', ' ', (string) ($g['label'] ?? '')));
            $gv = [];
            foreach ($list($g['values'] ?? [], 500) as $v) {
                if (!isset($used[$v])) {          // a value can sit in one group only
                    $gv[] = $v;
                    $used[$v] = true;
                }
            }
            $alias = trim((string) ($g['alias'] ?? ''));
            if ($alias !== '' && !preg_match('~^[A-Za-z0-9_:/.\-]{1,150}$~', $alias)) {
                throw new ApiException('The old link id of group "' . $gl . '" has letters, numbers and : / . - _ only.', 422);
            }
            if ($gl === '' || !$gv) {
                continue;
            }
            if (mb_strlen($gl) > 60) {
                throw new ApiException('A group name is up to 60 characters.', 422);
            }
            $gid = preg_replace('/[^a-z0-9]/i', '', (string) ($g['id'] ?? '')) ?: substr(md5($gl . microtime()), 0, 8);
            if (isset($ids[$gid]) || ($alias !== '' && isset($ids[$alias]))) {
                throw new ApiException('Two groups use the same id. Remove one of them.', 422);
            }
            $ids[$gid] = $ids[$alias] = true;
            $groups[] = ['id' => $gid, 'label' => $gl, 'values' => $gv, 'alias' => $alias];
        }
        return [
            'groups' => in_array($source, SearchFilters::INDEXED, true) ? $groups : [],
            'sort'   => in_array($c['sort'] ?? '', ['alpha', 'count', 'custom'], true) ? $c['sort'] : 'alpha',
            'order'  => $list($c['order'] ?? [], 1000),
            'hide'   => $list($c['hide'] ?? [], 1000),
            'rename' => $rename,
            'tags'   => $source === 'tag' ? $tags : [],
        ];
    }
}