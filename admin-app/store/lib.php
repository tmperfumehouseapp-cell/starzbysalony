<?php
/**
 * Store data: what the HTML store pages show (products, collections, search, the product page).
 * Used by store/api.php (JSON for the pages) and by the server when it sends a product page
 * (the product's data goes inside the page, so the page does not have to ask again).
 * Loaded after backend/app/bootstrap.php; opened on its own it does nothing.
 */

declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

use App\Core\Cache;
use App\Core\Database;

/** Picture address, resized by the server (/cdn/img/... makes and keeps the small copy). */
function store_img(?string $src, int $width): string
{
    $src = (string) $src;
    if (str_starts_with($src, '/uploads/')) {
        return '/cdn/img/' . substr($src, 9) . '?width=' . $width;
    }
    return $src;
}

/** "Azz The Most Desired - LG Inspired perfume | TMPerfumehouse" -> without the shop name at the end. */
function store_title(string $t): string
{
    return trim((string) preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', $t));
}

/**
 * Product rows with first picture, first variant and lowest price.
 * $soldExpr: how "units sold" is worked out; $orderParams: values for placeholders inside $order.
 */
function store_products(string $where, array $params, string $order, int $limit, string $soldExpr = 'p.units_sold', array $orderParams = []): array
{
    $rows = Database::all(
        "SELECT p.id, p.handle, p.title, $soldExpr AS units_sold, p.price_min,
                (SELECT COALESCE(NULLIF(i.src_local, ''), i.src_original) FROM product_images i WHERE i.product_id = p.id ORDER BY i.position, i.id LIMIT 1) AS img,
                (SELECT v.id FROM product_variants v WHERE v.product_id = p.id AND v.channel <> 'admin' ORDER BY REPLACE(LOWER(v.option1), ' ', '') = '50ml' DESC, v.position, v.id LIMIT 1) AS variant_id,
                (SELECT v.price FROM product_variants v WHERE v.product_id = p.id AND v.channel <> 'admin' ORDER BY REPLACE(LOWER(v.option1), ' ', '') = '50ml' DESC, v.position, v.id LIMIT 1) AS variant_price,
                (SELECT COUNT(*) FROM product_variants v WHERE v.product_id = p.id AND v.channel <> 'admin') AS variants
         FROM products p WHERE p.status = 'active' AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')   -- a product with only admin sizes (10 ml) is never on the website
           AND $where ORDER BY $order LIMIT " . (int) $limit,
        array_merge($params, $orderParams)
    );
    return array_map(static fn(array $r): array => [
        'title' => store_title((string) $r['title']),
        'name' => (string) $r['title'],
        'url' => '/products/' . $r['handle'],
        'img' => store_img($r['img'], 160),
        'sold' => (int) $r['units_sold'],
        'price' => $r['variant_price'] !== null ? (float) $r['variant_price'] : (float) $r['price_min'],     // the 50 ml price when there is a 50 ml (owner, 30 Nov 2026)
        'variant_id' => (int) $r['variant_id'],
        'options' => (int) $r['variants'] > 1,
    ], $rows);
}

/**
 * The Top 20 best sellers, the SAME list the old theme shows:
 *  1) your own list saved from Shopify (shop metafield custom.top20_handles), in your order;
 *  2) otherwise perfumes / attars / solid perfumes by units sold (jewellery and free gifts left out).
 * "sold" = the product's units_sold metafield when it has one, else its units_sold number.
 */
function store_top20(): array
{
    $handles = json_decode((string) Database::value("SELECT svalue FROM site_settings WHERE skey = 'shop.metafield.custom.top20_handles'"), true);
    $sold = "COALESCE((SELECT CAST(m.value AS UNSIGNED) FROM product_metafields m WHERE m.product_id = p.id AND m.namespace = 'custom' AND m.mkey = 'units_sold' LIMIT 1), p.units_sold)";
    if (is_array($handles) && $handles) {
        $handles = array_values(array_slice(array_map('strval', $handles), 0, 20));
        $in = implode(',', array_fill(0, count($handles), '?'));
        // FIELD() keeps your order; it needs the handles a second time
        return store_products("p.handle IN ($in)", $handles, "FIELD(p.handle, $in)", 20, $sold, $handles);
    }
    return store_products(
        "p.product_type IN ('Perfume', 'Attar', 'Solidperfume') AND p.handle NOT LIKE 'complimentary%'",
        [],
        $sold . ' DESC, p.id',
        20,
        $sold
    );
}

/** Sort orders, the same choices as the theme. */
function store_sort(string $sort, bool $manual): string
{
    return match ($sort) {
        'price-ascending' => 'p.price_min ASC, p.id',
        'price-descending' => 'p.price_min DESC, p.id',
        'title-ascending' => 'p.title ASC',
        'title-descending' => 'p.title DESC',
        'created-ascending' => 'p.created_at ASC',
        'created-descending' => 'p.created_at DESC',
        'best-selling' => 'p.units_sold DESC, p.id',
        default => $manual ? 'cp.position, p.id' : 'p.units_sold DESC, p.id',
    };
}

/**
 * One page of a collection for the HTML collection page: products (with the badges the cards show),
 * the filters with their counts, and paging. $raw = the query string (filters, sort_by, page).
 */
function store_collection(string $handle, string $raw): array
{
    \App\Theme\Facets::$raw = $raw;
    $_GET['tm_full_filters'] = '1';   // the drawer lists every brand, like Shopify
    $per = 24;
    $page = max(1, min(200, (int) ($_GET['page'] ?? 1)));
    $sort = (string) ($_GET['sort_by'] ?? '');

    if ($handle === 'all' || $handle === '') {
        $col = ['id' => 0, 'title' => 'Products', 'handle' => 'all'];
        $from = 'products p';
        $where = "p.status = 'active' AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')";      // only admin sizes (10 ml): not on the website
        $params = [];
        $order = store_sort($sort !== '' ? $sort : 'best-selling', false);
    } else {
        $col = Database::one('SELECT id, title, handle FROM collections WHERE handle = ? AND is_published = 1', [$handle]);
        if (!$col) {
            return ['error' => 'not_found'];
        }
        $from = 'products p JOIN collection_products cp ON cp.product_id = p.id';
        $where = "cp.collection_id = ? AND p.status = 'active' AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')";
        $params = [(int) $col['id']];
        $order = store_sort($sort, true);
    }

    [$ex, $exPar] = \App\Theme\Facets::sql();
    // All Perfume: the Analytics top 30 first, same order (Services/AllTop30.php); only in the normal order, no filter
    if ($sort === '' && $ex === '' && (string) ($col['handle'] ?? '') === \App\Services\AllTop30::COLLECTION) {
        $top = \App\Services\AllTop30::ids();
        if ($top) {
            $list = implode(',', $top);
            $order = "FIELD(p.id, {$list}) = 0, FIELD(p.id, {$list}), " . $order;
        }
    }
    $count = (int) Database::value("SELECT COUNT(DISTINCT p.id) FROM {$from} WHERE {$where}{$ex}", array_merge($params, $exPar));
    $rows = Database::all(
        "SELECT p.id, p.handle, p.title, p.units_sold, p.rating, p.rating_count, p.price_min FROM {$from} WHERE {$where}{$ex} ORDER BY {$order} LIMIT {$per} OFFSET " . (($page - 1) * $per),
        array_merge($params, $exPar)
    );

    $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
    $imgs = $first = $meta = $awards = [];
    if ($ids) {
        $in = implode(',', $ids);
        foreach (Database::all("SELECT i.product_id, COALESCE(NULLIF(i.src_local, ''), i.src_original) src FROM product_images i WHERE i.product_id IN ($in)
                AND NOT (EXISTS (SELECT 1 FROM product_variants av WHERE av.image_id = i.id AND av.channel = 'admin') AND NOT EXISTS (SELECT 1 FROM product_variants wv WHERE wv.image_id = i.id AND wv.channel <> 'admin')) ORDER BY i.product_id, i.position, i.id") as $r) {     // no 10 ml (admin-only) photos
            if (count($imgs[$r['product_id']] ?? []) < 5) {
                $imgs[$r['product_id']][] = store_img($r['src'], 500);
            }
        }
        // the card shows the 50 ml (owner, 30 Nov 2026: sizes are now stored 10 / 20 / 50 / 100, so "the first size" became 10 ml at Rs 99)
        foreach (Database::all("SELECT product_id, id, price FROM product_variants WHERE product_id IN ($in) AND channel <> 'admin'
                ORDER BY product_id, REPLACE(LOWER(option1), ' ', '') = '50ml' DESC, position, id") as $r) {
            $first[$r['product_id']] ??= ['id' => (int) $r['id'], 'price' => (float) $r['price']];
        }
        foreach (Database::all("SELECT product_id, mkey, value FROM product_metafields WHERE product_id IN ($in) AND namespace = 'custom' AND mkey IN ('units_sold', 'dark_light_green', 'green_long_lasting')") as $r) {
            $meta[$r['product_id']][$r['mkey']] = trim((string) $r['value']);
        }
        // award names = the values of the product's "award" option (3rd option), in variant order
        foreach (Database::all(
            "SELECT v.product_id, o.position, v.option1, v.option2, v.option3 FROM product_variants v
             JOIN product_options o ON o.product_id = v.product_id AND (o.name LIKE '%award%' OR o.position = 3)
             WHERE v.product_id IN ($in) AND v.channel <> 'admin' ORDER BY v.product_id, v.position, v.id"
        ) as $r) {
            $val = trim((string) ($r['option' . max(1, min(3, (int) $r['position']))] ?? ''));
            if ($val !== '' && !in_array($val, $awards[$r['product_id']] ?? [], true)) {
                $awards[$r['product_id']][] = $val;
            }
        }
    }

    $products = array_map(static function (array $r) use ($imgs, $first, $meta, $awards): array {
        $id = (int) $r['id'];
        $m = $meta[$id] ?? [];
        return [
            'title' => (string) $r['title'],
            'url' => '/products/' . $r['handle'],
            'imgs' => $imgs[$id] ?? [],
            'price' => $first[$id]['price'] ?? (float) $r['price_min'],
            'variant_id' => $first[$id]['id'] ?? 0,
            'rating' => round((float) $r['rating'], 1),
            'reviews' => (int) $r['rating_count'],
            'sold' => isset($m['units_sold']) && $m['units_sold'] !== '' ? (int) $m['units_sold'] : (int) $r['units_sold'],
            'match' => strtolower($m['dark_light_green'] ?? ''),
            'star' => ($m['green_long_lasting'] ?? '') !== '',
            'awards' => $awards[$id] ?? [],
        ];
    }, $rows);

    $filters = array_map(static fn(array $f): array => [
        'label' => $f['label'],
        'param' => $f['param_name'],
        'type' => $f['type'],
        'values' => array_map(static fn(array $v): array => ['label' => $v['label'], 'value' => $v['value'], 'count' => $v['count'], 'active' => $v['active']], $f['values']),
        'min' => $f['min_value'], 'max' => $f['max_value'], 'range_max' => $f['range_max'],
    ], \App\Theme\Facets::filters($from, $where, $params));

    return [
        'title' => (string) $col['title'],
        'handle' => (string) $col['handle'],
        'count' => $count,
        'page' => $page,
        'pages' => (int) max(1, ceil($count / $per)),
        'products' => $products,
        'filters' => $filters,
        'sort' => \App\Theme\Facets::sortOptions(),
        'sort_by' => $sort,
    ];
}

/**
 * "Brand shelves" for the All Perfume page (owner, 5 Dec 2026): first "Our Most Sold" (top 16 = two rows of 8), then "New Arrivals" (12 newest), then one shelf per brand,
 * the brand that sells most first, and inside it the perfume that sells most first (up to 16: a second row after 8).
 * The brand names are the stored Brand option values (already masked, e.g. Guc*i).
 * Any problem gives an empty list: the page then simply shows the normal grid.
 */
function store_brand_shelves(): array
{
    try {
        $f = Database::one("SELECT id FROM search_filters WHERE source = 'option' AND source_key = 'Brand' ORDER BY id LIMIT 1");
        if (!$f) {
            return ['top' => [], 'brands' => []];
        }
        $fid = (int) $f['id'];
        $param = \App\Services\SearchFilters::param(['id' => $fid, 'source' => 'option', 'source_key' => 'Brand']);
        // only perfumes sold in 50 ml (owner, 5 Dec 2026): attars, gels and other things have no 50 ml size, so they stay out
        $live = "p.status = 'active' AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin' AND REPLACE(LOWER(wv.option1), ' ', '') = '50ml')";

        $rows = Database::all("SELECT pf.value brand, p.id, p.handle, p.title, p.units_sold, p.rating, p.rating_count, p.price_min
            FROM product_facets pf JOIN products p ON p.id = pf.product_id
            WHERE pf.filter_id = ? AND {$live} ORDER BY p.units_sold DESC, p.id", [$fid]);
        $by = [];
        foreach ($rows as $r) {
            $b = trim((string) $r['brand']);
            if ($b === '') {
                continue;
            }
            $by[$b]['total'] = ($by[$b]['total'] ?? 0) + (int) $r['units_sold'];
            $by[$b]['rows'][] = $r;
        }
        uasort($by, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);

        // top 10 of the whole shop: the same "Analytics top" order All Perfume already uses, else by units sold
        $topIds = [];
        try {
            $topIds = array_slice(\App\Services\AllTop30::ids(), 0, 16);
        } catch (\Throwable $e) {
            $topIds = [];
        }
        $top = [];
        if ($topIds) {
            $in = implode(',', array_map('intval', $topIds));
            $byId = [];
            foreach (Database::all("SELECT p.id, p.handle, p.title, p.units_sold, p.rating, p.rating_count, p.price_min FROM products p WHERE p.id IN ($in) AND {$live}") as $r) {
                $byId[(int) $r['id']] = $r;
            }
            foreach ($topIds as $id) {
                if (isset($byId[(int) $id])) {
                    $top[] = $byId[(int) $id];
                }
            }
        }
        if (count($top) < 16) {
            $top = Database::all("SELECT p.id, p.handle, p.title, p.units_sold, p.rating, p.rating_count, p.price_min FROM products p WHERE {$live} ORDER BY p.units_sold DESC, p.id LIMIT 16");
        }

        // New Arrivals: the same order the home page uses (published date, newest first)
        $new = Database::all("SELECT p.id, p.handle, p.title, p.units_sold, p.rating, p.rating_count, p.price_min FROM products p WHERE {$live} ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC LIMIT 12");

        $need = array_map(static fn(array $r): int => (int) $r['id'], array_merge($top, $new));
        foreach ($by as $g) {
            foreach (array_slice($g['rows'], 0, 16) as $r) {
                $need[] = (int) $r['id'];
            }
        }
        $need = array_values(array_unique($need));
        $img = $price = [];
        if ($need) {
            $in = implode(',', $need);
            foreach (Database::all("SELECT i.product_id, COALESCE(NULLIF(i.src_local, ''), i.src_original) src FROM product_images i WHERE i.product_id IN ($in)
                    AND NOT (EXISTS (SELECT 1 FROM product_variants av WHERE av.image_id = i.id AND av.channel = 'admin') AND NOT EXISTS (SELECT 1 FROM product_variants wv WHERE wv.image_id = i.id AND wv.channel <> 'admin')) ORDER BY i.product_id, i.position, i.id") as $r) {
                $img[$r['product_id']] ??= store_img($r['src'], 300);
            }
            foreach (Database::all("SELECT product_id, price FROM product_variants WHERE product_id IN ($in) AND channel <> 'admin'
                    ORDER BY product_id, REPLACE(LOWER(option1), ' ', '') = '50ml' DESC, position, id") as $r) {
                $price[$r['product_id']] ??= (float) $r['price'];
            }
        }
        $card = static fn(array $r): array => [
            'title' => (string) $r['title'],
            'url' => '/products/' . $r['handle'],
            'img' => $img[$r['id']] ?? '',
            'price' => $price[$r['id']] ?? (float) $r['price_min'],
            'sold' => (int) $r['units_sold'],
            'rating' => round((float) $r['rating'], 1),
            'reviews' => (int) $r['rating_count'],
        ];
        $brands = [];
        foreach ($by as $name => $g) {
            $brands[] = [
                'name' => (string) $name,
                'count' => count($g['rows']),
                'url' => '/collections/tmperfumehouse-full-collection?' . rawurlencode($param) . '=' . rawurlencode((string) $name),
                'items' => array_map($card, array_slice($g['rows'], 0, 16)),
            ];
        }
        return ['top' => array_map($card, $top), 'new' => array_map($card, $new), 'brands' => $brands, 'brand_total' => count($brands)];
    } catch (\Throwable $e) {
        return ['top' => [], 'brands' => []];
    }
}

/** A voice note / video file (gid) -> its address: the copy on this server, else Shopify's address until it is copied. */
function store_media(string $gid): string
{
    $r = Database::one('SELECT path, original_url FROM media_files WHERE shopify_gid = ?', [trim($gid)]);
    if (!$r) {
        return '';
    }
    $p = (string) $r['path'];
    if ($p !== '' && $p[0] === '/' && preg_match('#^/uploads/[a-z0-9/_-]+\.(mp3|m4a|aac|wav|ogg|mp4|webm)$#i', $p)) {
        return $p;
    }
    $u = (string) $r['original_url'];
    return preg_match('#^https://cdn\.shopify\.com/[^\s"\'<>]+\.(mp3|m4a|aac|wav|ogg|mp4|webm)(\?[^\s"\'<>]*)?$#i', $u) ? $u : '';
}

/** A Shopify file (gid://shopify/MediaImage/..) -> picture address on this server. */
function store_file(string $gid, int $width = 0): string
{
    static $memo = [];
    $gid = trim($gid);
    if (!array_key_exists($gid, $memo)) {
        $r = Database::one('SELECT filename, path, original_url FROM media_files WHERE shopify_gid = ?', [$gid]);
        $memo[$gid] = !$r ? '' : (str_starts_with((string) $r['path'], '/') ? store_img((string) $r['path'], 0) : ($r['filename'] !== '' ? '/cdn/shop/files/' . $r['filename'] : (string) $r['original_url']));
    }
    $u = $memo[$gid];
    if ($u === '' || $width <= 0) {
        return preg_replace('/\?width=0$/', '', $u);
    }
    return preg_replace('/\?width=\d+$/', '', $u) . '?width=' . $width;
}

/**
 * Everything the product page shows for one product: pictures, sizes/variants, ratings, units sold,
 * the scent profile fields, and "More from <brand>".
 */
function store_product(string $handle): array
{
    $p = Database::one("SELECT id, handle, title, product_type, units_sold, rating, rating_count FROM products p WHERE handle = ? AND status = 'active'
        AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')", [$handle]);      // only admin sizes (10 ml): not on the website
    if (!$p) {
        return ['error' => 'not_found'];
    }
    $id = (int) $p['id'];
    // a photo used only by an admin-only size (the 10 ml bottle) is not shown on the website (owner, 3 Dec 2026)
    $imgRows = Database::all("SELECT i.id, COALESCE(NULLIF(i.src_local, ''), i.src_original) src, i.alt FROM product_images i WHERE i.product_id = ? AND i.media_type = 'image'
        AND NOT (EXISTS (SELECT 1 FROM product_variants av WHERE av.image_id = i.id AND av.channel = 'admin') AND NOT EXISTS (SELECT 1 FROM product_variants wv WHERE wv.image_id = i.id AND wv.channel <> 'admin')) ORDER BY i.position, i.id", [$id]);
    $imgs = array_map(static fn(array $r): array => [
        'src' => store_img($r['src'], 1100),
        'thumb' => store_img($r['src'], 200),
        'alt' => (string) $r['alt'],
    ], $imgRows);
    $slideOf = array_flip(array_map('intval', array_column($imgRows, 'id')));        // photo id -> its place in the gallery

    $options = array_map(static fn(array $r): array => ['name' => (string) $r['name'], 'position' => (int) $r['position']],
        Database::all('SELECT name, position FROM product_options WHERE product_id = ? ORDER BY position, id', [$id]));
    $variants = array_map(static fn(array $r): array => [
        'id' => (int) $r['id'],
        'title' => (string) $r['title'],
        'options' => array_values(array_filter([(string) $r['option1'], (string) $r['option2'], (string) $r['option3']], static fn($x) => $x !== '')),
        'price' => (float) $r['price'],
        'compare' => (float) ($r['compare_at_price'] ?? 0),
        'available' => !((int) $r['track_inventory'] === 1 && (int) $r['inventory_qty'] <= 0 && (string) $r['inventory_policy'] !== 'continue'),
        'img' => $slideOf[(int) $r['image_id']] ?? -1,          // tap this size -> show this photo (-1 = no photo of its own)
    ], Database::all('SELECT id, title, option1, option2, option3, price, compare_at_price, track_inventory, inventory_qty, inventory_policy, image_id FROM product_variants WHERE product_id = ? AND channel <> \'admin\' ORDER BY position, id', [$id]));      // admin-only sizes (10 ml) are sold by the sales team, never shown here

    $mf = [];
    foreach (Database::all("SELECT mkey, type, value FROM product_metafields WHERE product_id = ? AND namespace = 'custom'", [$id]) as $r) {
        $v = (string) $r['value'];
        $t = (string) $r['type'];
        if (str_starts_with($t, 'list.') && !str_contains($t, 'reference')) {
            $d = json_decode($v, true);
            $v = is_array($d) ? array_values(array_map('strval', $d)) : [$v];
        }
        $mf[$r['mkey']] = ['type' => $t, 'value' => $v];
    }
    $val = static fn(string $k) => $mf[$k]['value'] ?? '';

    // perfume notes: note entries (metaobjects with note_name + note_image) linked from the product, like the theme block:
    // custom.perfume_note = one row; custom.top_notes / middle_notes / base_notes = Top / Middle / Base rows
    $noteList = static function (string $key) use ($mf): array {
        $refs = json_decode((string) ($mf[$key]['value'] ?? '[]'), true);
        $out = [];
        foreach (is_array($refs) ? $refs : [] as $gid) {
            $o = Database::one('SELECT display, fields_json FROM metaobjects WHERE shopify_gid = ?', [(string) $gid]);
            if (!$o) {
                continue;
            }
            $f = [];
            foreach (json_decode((string) $o['fields_json'], true) ?: [] as $k => $x) {
                $kk = is_array($x) ? (string) ($x['key'] ?? $k) : (string) $k;
                $f[$kk] = is_array($x) ? (string) ($x['value'] ?? '') : (string) $x;
            }
            $img = $f['note_image'] ?? ($f['image'] ?? '');
            $out[] = [
                'name' => $f['note_name'] ?? ($f['name'] ?? ($f['title'] ?? (string) $o['display'])),
                'img' => $img !== '' ? store_file($img, 120) : '',
            ];
        }
        return $out;
    };
    $notes = $noteList('perfume_note');
    $tiers = ['top' => $noteList('top_notes'), 'mid' => $noteList('middle_notes'), 'base' => $noteList('base_notes')];
    // until the note entries are imported from Shopify: the plain notes text (custom.notes) gives the names
    $notesFromText = false;
    if (!$notes && !$tiers['top'] && !$tiers['mid'] && !$tiers['base'] && !empty($mf['notes']['value'])) {
        foreach ((array) $mf['notes']['value'] as $n) {
            foreach (preg_split('/\s*,\s*/', trim((string) $n)) ?: [] as $one) {
                if ($one !== '' && count($notes) < 8) {
                    $notes[] = ['name' => $one, 'img' => ''];
                }
            }
        }
        $notesFromText = $notes !== [];
    }

    // "More from <brand>": the collection named like the brand option (same rules as the theme)
    $brand = '';
    foreach ($options as $o) {
        if ($o['name'] === 'Brand') {
            $brand = (string) ($variants[0]['options'][$o['position'] - 1] ?? '');
        }
    }
    $more = [];
    if ($brand !== '') {
        $lc = mb_strtolower(trim($brand));
        $cid = (int) (Database::value('SELECT id FROM collections WHERE is_published = 1 AND LOWER(TRIM(title)) = ? LIMIT 1', [$lc])
            ?: Database::value('SELECT id FROM collections WHERE is_published = 1 AND LOWER(title) LIKE ? ORDER BY id LIMIT 1', ['%' . $lc . '%'])
            ?: Database::value('SELECT id FROM collections WHERE is_published = 1 AND handle = ? LIMIT 1', [trim((string) preg_replace('/[^a-z0-9]+/', '-', $lc), '-')]));
        if ($cid) {
            $seen = [];
            foreach (Database::all(
                "SELECT p.handle, p.title, (SELECT COALESCE(NULLIF(i.src_local, ''), i.src_original) FROM product_images i WHERE i.product_id = p.id ORDER BY i.position, i.id LIMIT 1) img
                 FROM collection_products cp JOIN products p ON p.id = cp.product_id WHERE cp.collection_id = ? AND p.status = 'active'
                   AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin') ORDER BY cp.position, p.id LIMIT 60",
                [$cid]
            ) as $r) {
                $name = mb_strtolower(trim(explode('-', explode('|', (string) $r['title'])[0])[0]));
                if ($r['handle'] === $handle || isset($seen[$name]) || count($more) >= 8) {
                    continue;
                }
                $seen[$name] = true;
                $more[] = ['url' => '/products/' . $r['handle'], 'title' => (string) $r['title'], 'name' => $name, 'img' => store_img($r['img'], 400)];
            }
        }
    }

    // reviews kept on this server (published only): the newest 20 + how many of each star.
    // Website reviews show "Priya S." (the full name and the mobile number are only in Admin > Reviews).
    \App\Services\Reviews::ensure();
    $reviews = array_map(static fn(array $r): array => [
        'author' => (string) ($r['phone'] ?? '') !== '' ? \App\Services\Reviews::shortName((string) $r['author']) : (string) $r['author'],
        'rating' => (int) $r['rating'],
        'title' => (string) $r['title'],
        'body' => (string) $r['body'],
        'date' => substr((string) $r['created_at'], 0, 10),
        'verified' => (bool) $r['is_verified'],
        'photos' => \App\Services\Reviews::photoUrls($r['photos_json'] ?? null),
        'reply' => (string) ($r['reply'] ?? ''),
    ], Database::all("SELECT author, phone, rating, title, body, created_at, is_verified, photos_json, reply FROM reviews WHERE product_id = ? AND status = 'published' ORDER BY created_at DESC, id DESC LIMIT 20", [$id]));
    $dist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
    foreach (Database::all("SELECT rating, COUNT(*) c FROM reviews WHERE product_id = ? AND status = 'published' GROUP BY rating", [$id]) as $r) {
        $dist[max(1, min(5, (int) $r['rating']))] += (int) $r['c'];
    }

    $sold = $mf['units_sold']['value'] ?? '';
    return [
        'id' => $id,
        'handle' => (string) $p['handle'],
        'title' => (string) $p['title'],
        'type' => (string) $p['product_type'],
        'url' => '/products/' . $p['handle'],
        'images' => $imgs,
        'options' => $options,
        'variants' => $variants,
        'rating' => round((float) $p['rating'], 2),
        'reviews' => (int) $p['rating_count'],
        'sold' => $sold !== '' ? (int) $sold : (int) $p['units_sold'],
        'brand' => $brand,
        'more' => $more,
        'review_list' => $reviews,
        'review_form' => \App\Services\Reviews::formOn(),        // "Write a review" button
        'review_dist' => $dist,
        // "Hear about this perfume" voice note (custom.voice_note)
        'voice' => isset($mf['voice_note']) ? store_media((string) $mf['voice_note']['value']) : '',
        'sp' => [
            'notes' => $notes,
            'tiers' => $tiers,
            'notes_from_text' => $notesFromText,
            'gender' => $val('gender'),
            'longevity' => $val('longevity'),
            'best_for' => $val('best_for'),
            'similarity' => $val('similarity') ?: $val('popup_similarity'),
            'scent_family' => $val('scent_family'),
            'occasion' => $val('occasion'),
            'projection' => $val('projection'),
            'strength' => $val('strength'),
            'wear_time' => $val('wear_time'),
            'seasons' => $val('seasons'),
            'note_layers' => $val('note_layers'),
            'original_img' => isset($mf['popup_original_image']) ? store_file((string) $mf['popup_original_image']['value'], 300) : '',
            'original_name' => $val('popup_original_name'),
            'original_price' => $val('popup_original_price'),
            'original_ml' => $val('popup_original_ml'),
            'inspired_by' => $val('inspiredby'),
            'our_img' => isset($mf['popup_our_image']) ? store_file((string) $mf['popup_our_image']['value'], 240) : '',
            'og_img' => isset($mf['og_image']) ? store_file((string) $mf['og_image']['value'], 240) : '',
            'popup_similarity' => $val('popup_similarity'),
            'notes_text' => $val('notes'),
            'long_lasting' => strtolower(trim((string) $val('green_long_lasting'))),
            // 0-10 scores used for "best for" in the popup
            'scores' => array_map(static fn(string $k): int => (int) $val($k), ['date' => 'date', 'party' => 'party', 'wedding' => 'wedding', 'travel' => 'travel', 'office' => 'office', 'daily_use' => 'daily_use', 'gym' => 'gym']),
            'match' => strtolower((string) $val('dark_light_green')),
            'star' => $val('green_long_lasting') !== '',
        ],
    ];
}

/**
 * Memory match game: a pool of perfumes with a picture (best sellers first), each with the original it is inspired by
 * (custom.popup_original_name, else custom.perfumename). The page picks 6 at random each game.
 * @return list<array{id:int,title:string,url:string,img:string,original:string}>
 */
function store_game_pool(int $limit = 40): array
{
    $rows = Database::all(
        "SELECT p.id, p.handle, p.title,
                (SELECT COALESCE(NULLIF(i.src_local, ''), i.src_original) FROM product_images i WHERE i.product_id = p.id AND i.media_type = 'image' ORDER BY i.position, i.id LIMIT 1) AS img,
                (SELECT m.value FROM product_metafields m WHERE m.product_id = p.id AND m.namespace = 'custom' AND m.mkey = 'popup_original_name' LIMIT 1) AS orig,
                (SELECT m.value FROM product_metafields m WHERE m.product_id = p.id AND m.namespace = 'custom' AND m.mkey = 'perfumename' LIMIT 1) AS pname
         FROM products p
         WHERE p.status = 'active' AND EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id AND i.media_type = 'image')
           AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')
           AND (p.product_type LIKE '%perfume%' OR p.title LIKE '%perfume%' OR p.title LIKE '%attar%')     -- perfumes only (no chains, gifts)
           AND p.price_min > 0 AND p.title NOT LIKE '%complimentary%' AND p.title NOT LIKE '%free%' AND p.title NOT LIKE '%sample%'
         ORDER BY p.units_sold DESC, p.id DESC LIMIT " . (int) $limit
    );
    $out = [];
    foreach ($rows as $r) {
        $orig = trim((string) ($r['orig'] ?: ''));
        if ($orig === '' && trim((string) $r['pname']) !== '') {
            $orig = 'Original ' . ucwords(strtolower(trim((string) $r['pname'])));
        }
        $out[] = ['id' => (int) $r['id'], 'title' => store_title((string) $r['title']), 'url' => '/products/' . $r['handle'],
            'img' => store_img($r['img'], 240), 'original' => $orig];
    }
    return $out;
}
