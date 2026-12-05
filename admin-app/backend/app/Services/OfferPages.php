<?php
/**
 * OfferPages: "build your gift box" offer pages (festival sale, stock clearance, new arrivals ...), made in
 * Admin > Discounts > Offer pages and shown at /pages/<address> (e.g. /pages/navratri_combo).
 *
 * One page = its own top part (HTML + CSS the owner pastes, changed any time), box sizes, the perfumes it offers
 * (a collection) and story circles (more collections, used as filters on the page).
 * A box size = bottle size (20ml ...), how many bottles, and the bundle deal that prices it (Discounts > Bundle deals).
 * The customer picks the bottles; they go into the cart as normal items and the bundle deal gives the box price,
 * the same way the cart, the checkout and Create order always price bundles.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Cache;
use App\Core\Database;

final class OfferPages
{
    private static bool $ready = false;

    /** The top part of a new page (same look as the Shopify page). The owner replaces it with their own code. */
    public const DEFAULT_HERO = '<div class="nvc-hero">
  <div class="nvc-kick">Special Discount</div>
  <h1>Build your gift box</h1>
  <p id="nvc-heroSub">Pick your fragrances · one box · special price</p>
</div>';

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Database::execute('CREATE TABLE IF NOT EXISTS offer_pages (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            handle VARCHAR(120) NOT NULL,
            title VARCHAR(200) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 0,
            hero_html MEDIUMTEXT NULL,
            custom_css MEDIUMTEXT NULL,
            tiers_json TEXT NOT NULL,
            collection_id INT UNSIGNED NULL,
            stories_json TEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_offer_handle (handle)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        // story circles: "menu" = the same circles as Online Store > Menu circles (one place for every page), "own" = this page's list
        if (Orders::get('offerpages.schema', '') !== '2') {
            if (!Database::value("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'offer_pages' AND column_name = 'stories_source'")) {
                Database::execute("ALTER TABLE offer_pages ADD COLUMN stories_source VARCHAR(10) NOT NULL DEFAULT 'menu' AFTER stories_json");
            }
            Orders::set('offerpages.schema', '2');
        }
        self::$ready = true;
    }

    // ------------------------------------------------------------------ admin

    public static function all(): array
    {
        self::ensure();
        return array_map(static fn($r) => [
            'id' => (int) $r['id'], 'handle' => (string) $r['handle'], 'title' => (string) $r['title'], 'on' => (bool) $r['is_active'],
            'url' => '/pages/' . $r['handle'], 'updated' => (string) $r['updated_at'], 'sizes' => count(json_decode((string) $r['tiers_json'], true) ?: []),
        ], Database::all('SELECT * FROM offer_pages ORDER BY is_active DESC, updated_at DESC'));
    }

    public static function get(int $id): array
    {
        self::ensure();
        if ($id <= 0) {
            return ['id' => 0, 'handle' => '', 'title' => '', 'on' => false, 'hero_html' => self::DEFAULT_HERO, 'custom_css' => '',
                'tiers' => [], 'collection_id' => 0, 'stories' => [], 'stories_source' => 'menu'];
        }
        $r = Database::one('SELECT * FROM offer_pages WHERE id = ?', [$id]);
        if (!$r) {
            throw new ApiException('This offer page was not found.', 404);
        }
        return self::shape($r);
    }

    private static function shape(array $r): array
    {
        return ['id' => (int) $r['id'], 'handle' => (string) $r['handle'], 'title' => (string) $r['title'], 'on' => (bool) $r['is_active'],
            'hero_html' => (string) ($r['hero_html'] ?? ''), 'custom_css' => (string) ($r['custom_css'] ?? ''),
            'tiers' => json_decode((string) $r['tiers_json'], true) ?: [], 'collection_id' => (int) ($r['collection_id'] ?? 0),
            'stories' => json_decode((string) $r['stories_json'], true) ?: [],
            'stories_source' => ($r['stories_source'] ?? 'menu') === 'own' ? 'own' : 'menu'];
    }

    /** Lists the admin page needs: collections, bundle deals (with their box price), bottle sizes. */
    public static function meta(): array
    {
        self::ensure();
        $deals = array_map(static fn($d) => ['id' => (int) $d['id'], 'name' => (string) $d['name'], 'on' => (bool) ($d['is_active'] ?? true),
            'price' => ($d['price_type'] ?? '') === 'fixed' ? (int) round((float) $d['price_value']) : null, 'qty' => (int) ($d['size'] ?? 0),
            'box' => self::box($d), 'auto' => ($d['mode'] ?? '') === 'automatic', 'sizes' => array_values(array_unique(array_merge(...array_map(static fn($sl) => (array) ($sl['sizes'] ?? []), $d['slots'] ?: [[]]))))], Bundles::all());
        $sizes = [];
        foreach (Database::all("SELECT option1 o, COUNT(*) c FROM product_variants WHERE option1 IS NOT NULL AND option1 <> '' GROUP BY option1") as $r) {
            $k = Bundles::sizeKey($r['o']);
            if ($k !== '') {
                $sizes[$k] = ($sizes[$k] ?? 0) + (int) $r['c'];
            }
        }
        arsort($sizes);
        return [
            'collections' => array_map(static fn($c) => ['id' => (int) $c['id'], 'title' => (string) $c['title'], 'handle' => (string) $c['handle'], 'count' => (int) $c['n']],
                Database::all('SELECT c.id, c.title, c.handle, (SELECT COUNT(*) FROM collection_products cp WHERE cp.collection_id = c.id) n FROM collections c ORDER BY c.title')),
            'deals' => $deals,
            'sizes' => array_slice(array_keys($sizes), 0, 14),
        ];
    }

    public static function save(array $in): array
    {
        self::ensure();
        $id = (int) ($in['id'] ?? 0);
        $title = trim(mb_substr((string) ($in['title'] ?? ''), 0, 200));
        if ($title === '') {
            throw new ApiException('Give the offer page a name.', 422);
        }
        $handle = strtolower(trim(preg_replace('/[^a-z0-9_-]+/i', '-', (string) ($in['handle'] ?? '')) ?? '', '-'));
        if ($handle === '' || strlen($handle) > 100) {
            throw new ApiException('Type the page address, like navratri_combo (letters, numbers, - and _).', 422);
        }
        if (Database::value('SELECT id FROM offer_pages WHERE handle = ? AND id <> ?', [$handle, $id])) {
            throw new ApiException('Another offer page already uses /pages/' . $handle . '.', 422);
        }
        $hero = (string) ($in['hero_html'] ?? '');
        $css = (string) ($in['custom_css'] ?? '');
        if (strlen($hero) > 200000 || strlen($css) > 200000) {
            throw new ApiException('The pasted code is too long (200 KB at most).', 422);
        }
        if (stripos($css, '</style') !== false) {
            throw new ApiException('The style (CSS) box must not contain </style>.', 422);
        }

        $deals = [];
        foreach (Bundles::all() as $d) {
            $deals[(int) $d['id']] = $d;
        }
        $tiers = [];
        // each box = one bundle deal: its bottle size and number of bottles come from the deal itself
        foreach (array_slice((array) ($in['tiers'] ?? []), 0, 10) as $t) {
            $deal = is_array($t) ? (int) ($t['bundle_id'] ?? 0) : (int) $t;
            if (!isset($deals[$deal])) {
                throw new ApiException('A bundle deal on this page no longer exists. Reload the page.', 422);
            }
            $box = self::box($deals[$deal]);
            if ($box === null) {
                throw new ApiException('The bundle deal "' . $deals[$deal]['name'] . '" cannot be a box: it must apply automatically, have a fixed price and be for one bottle size (like 6 × 20ml).', 422);
            }
            if (in_array($deal, array_column($tiers, 'bundle_id'), true)) {
                continue;
            }
            $tiers[] = ['size' => $box['size'], 'qty' => $box['qty'], 'bundle_id' => $deal, 'mrp' => 0];
        }
        if (!$tiers) {
            throw new ApiException('Add at least one bundle to this page.', 422);
        }
        $col = (int) ($in['collection_id'] ?? 0);
        if ($col <= 0 || !Database::value('SELECT 1 FROM collections WHERE id = ?', [$col])) {
            throw new ApiException('Choose the collection with the perfumes of this offer.', 422);
        }
        $stories = [];
        foreach (array_slice((array) ($in['stories'] ?? []), 0, 30) as $s) {
            $cid = is_array($s) ? (int) ($s['collection_id'] ?? 0) : 0;
            if ($cid <= 0 || !Database::value('SELECT 1 FROM collections WHERE id = ?', [$cid])) {
                continue;
            }
            $label = trim(mb_substr((string) ($s['label'] ?? ''), 0, 40));
            $img = trim((string) ($s['img'] ?? ''));
            if ($img !== '' && !preg_match('#^(/[^/\s"\'<>][^\s"\'<>]*|https://[^\s"\'<>]+)$#', $img)) {
                $img = '';
            }
            $stories[] = ['collection_id' => $cid, 'label' => $label, 'img' => mb_substr($img, 0, 500)];
        }
        $row = [
            'handle' => $handle, 'title' => $title, 'is_active' => !empty($in['on']) ? 1 : 0, 'hero_html' => $hero, 'custom_css' => $css,
            'tiers_json' => json_encode($tiers), 'collection_id' => $col, 'stories_json' => json_encode($stories, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'stories_source' => ($in['stories_source'] ?? 'menu') === 'own' ? 'own' : 'menu',
        ];
        if ($id > 0) {
            if (!Database::value('SELECT 1 FROM offer_pages WHERE id = ?', [$id])) {
                throw new ApiException('This offer page was not found.', 404);
            }
            $set = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
            Database::execute("UPDATE offer_pages SET $set WHERE id = ?", [...array_values($row), $id]);
        } else {
            $id = Database::insert('offer_pages', $row);
        }
        Cache::forget('offerpage.' . $handle);
        return self::get($id);
    }

    /** A bundle deal that can be a box on an offer page: automatic, fixed price, one bottle size. Returns size + bottles + price. */
    public static function box(array $d): ?array
    {
        if (($d['mode'] ?? '') !== 'automatic' || ($d['price_type'] ?? '') !== 'fixed' || (float) $d['price_value'] <= 0 || (int) ($d['size'] ?? 0) < 1) {
            return null;
        }
        $sizes = [];
        foreach ((array) ($d['slots'] ?? []) as $sl) {
            foreach ((array) ($sl['sizes'] ?? []) as $z) {
                $sizes[$z] = true;
            }
        }
        if (count($sizes) !== 1) {
            return null;
        }
        return ['size' => (string) array_key_first($sizes), 'qty' => (int) $d['size'], 'price' => (int) round((float) $d['price_value'])];
    }

    public static function delete(int $id): void
    {
        self::ensure();
        Database::execute('DELETE FROM offer_pages WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------------ website

    /** The page row for an address, or null. Switched-off pages only for logged-in staff (preview). */
    public static function find(string $handle, bool $staff): ?array
    {
        self::ensure();
        $r = Database::one('SELECT * FROM offer_pages WHERE handle = ?', [strtolower($handle)]);
        if (!$r || (!$r['is_active'] && !$staff)) {
            return null;
        }
        return self::shape($r);
    }

    /** What the page script needs: box sizes (with the price of their bundle deal), stories with their perfumes, texts. */
    public static function pageData(array $page): array
    {
        $deals = [];
        foreach (Bundles::all() as $d) {
            $deals[(int) $d['id']] = $d;
        }
        $tiers = [];
        foreach ($page['tiers'] as $t) {
            $d = $deals[(int) $t['bundle_id']] ?? null;
            $price = $d && ($d['price_type'] ?? '') === 'fixed' ? (int) round((float) $d['price_value']) : 0;
            if (!$d || !($d['is_active'] ?? true) || ($d['mode'] ?? '') !== 'automatic' || $price <= 0) {
                continue;                 // a box whose bundle deal is off or has no fixed price is not offered
            }
            // bottles and size come from the bundle deal as it is now (the page kept the numbers from when it was saved:
            // a deal changed from 6 to 8 bottles must show 8 here too)
            $box = self::box($d);
            if ($box !== null) {
                $t['size'] = $box['size'];
                $t['qty'] = $box['qty'];
            }
            $mrp = (int) ($d['compare_price'] ?? 0) ?: (int) $t['mrp'];
            if ($mrp <= $price) {          // "saved Rs X" needs the normal price: bottles x the usual price of that size
                $mrp = (int) $t['qty'] * self::usualPrice((string) $t['size']);
            }
            $tiers[] = ['size' => $t['size'], 'qty' => (int) $t['qty'], 'price' => $price, 'mrp' => max($mrp, $price), 'gift' => self::gift((int) ($d['gift_variant_id'] ?? 0))];
        }
        $sizes = array_values(array_unique(array_column($tiers, 'size')));

        $all = self::products((int) $page['collection_id'], $sizes);
        $byId = [];
        foreach ($all as $p) {
            $byId[$p['id']] = $p;
        }
        // the first circle holds every perfume of the offer. Owner, 4 Dec 2026: it is called "All Perfume" (no separate "All"),
        // with the picture of the menu's "All Perfume" circle when there is one; that menu circle is then not repeated.
        $first = ['label' => 'All Perfume', 'img' => self::collectionImg((int) $page['collection_id']), 'products' => $all];
        $isAll = static fn(array $c): bool => (bool) preg_match('/^\s*all\s+perfumes?\s*$/i', (string) ($c['label'] ?? ''));
        $stories = [$first];
        if (($page['stories_source'] ?? 'menu') !== 'own') {
            // the same circles as the store menu and the collection page: name, picture and the perfumes of its collection (with its filters)
            foreach (MenuCircles::forShop() as $c) {
                if ($isAll($c)) {
                    if ((string) ($c['img'] ?? '') !== '') {
                        $stories[0]['img'] = (string) $c['img'];
                    }
                    continue;
                }
                $ids = self::circleProductIds((string) $c['url']);
                $list = [];
                foreach ($ids as $pid) {
                    if (isset($byId[$pid])) {
                        $list[] = $byId[$pid];
                    }
                }
                if ($list && count($list) < count($all)) {     // a circle with every perfume of the offer would only repeat "All"
                    $stories[] = ['label' => (string) $c['label'], 'img' => (string) $c['img'], 'products' => $list];
                }
            }
            return ['tiers' => $tiers, 'stories' => $stories];
        }
        foreach ($page['stories'] as $s) {
            $ids = array_map('intval', array_column(Database::all('SELECT product_id FROM collection_products WHERE collection_id = ? ORDER BY position', [(int) $s['collection_id']]), 'product_id'));
            $list = [];
            foreach ($ids as $pid) {
                if (isset($byId[$pid])) {
                    $list[] = $byId[$pid];
                }
            }
            if (!$list) {
                continue;
            }
            $label = $s['label'] !== '' ? $s['label'] : (string) Database::value('SELECT title FROM collections WHERE id = ?', [(int) $s['collection_id']]);
            $img = $s['img'] !== '' ? $s['img'] : self::collectionImg((int) $s['collection_id']);
            $stories[] = ['label' => $label, 'img' => $img, 'products' => $list];
        }
        return ['tiers' => $tiers, 'stories' => $stories];
    }

    /**
     * The perfumes a menu circle opens: /collections/<handle> with its filters (e.g. ?filter.p.m.custom.shoy_by_category=Everyday),
     * in the collection's order. Circles that open something else (like /pages/og) have none.
     * @return int[]
     */
    public static function circleProductIds(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !preg_match('#^/collections/([a-z0-9][a-z0-9_-]*)/?$#i', (string) ($parts['path'] ?? ''), $m)) {
            return [];
        }
        $col = Database::one('SELECT id FROM collections WHERE handle = ?', [strtolower($m[1])]);
        if (!$col) {
            return [];
        }
        $old = \App\Theme\Facets::$raw;
        try {
            \App\Theme\Facets::$raw = (string) ($parts['query'] ?? '');
            [$ex, $exPar] = \App\Theme\Facets::sql();
        } catch (\Throwable $e) {
            app_log('offer page circle filters ' . $url . ': ' . $e->getMessage());
            [$ex, $exPar] = ['', []];
        } finally {
            \App\Theme\Facets::$raw = $old;
        }
        return array_map('intval', array_column(Database::all(
            "SELECT p.id FROM products p JOIN collection_products cp ON cp.product_id = p.id WHERE cp.collection_id = ? AND p.status = 'active'{$ex} GROUP BY p.id ORDER BY MIN(cp.position)",
            array_merge([(int) $col['id']], $exPar)
        ), 'id'));
    }

    /** The combo item of a box (shown as a wrapped gift in the wheel, added to the cart with the box): variant, name, picture. */
    public static function gift(int $variantId): ?array
    {
        if ($variantId <= 0) {
            return null;
        }
        $r = Database::one("SELECT v.id, p.title, p.status, (SELECT COALESCE(NULLIF(i.src_local, ''), i.src_original) FROM product_images i WHERE i.product_id = p.id ORDER BY i.position, i.id LIMIT 1) img
            FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?", [$variantId]);
        if (!$r || $r['status'] !== 'active') {
            return null;
        }
        return ['variantId' => (int) $r['id'], 'name' => trim((string) preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', (string) $r['title'])), 'img' => self::img($r['img'], 200)];
    }

    /** The most common price of a bottle size (e.g. 20ml -> 499). */
    public static function usualPrice(string $size): int
    {
        $best = [0, 0];
        foreach (Database::all("SELECT option1, price, COUNT(*) c FROM product_variants WHERE option1 LIKE ? GROUP BY option1, price", [preg_replace('/\D/', '', $size) . '%']) as $r) {
            if (Bundles::sizeKey((string) $r['option1']) === $size && (int) $r['c'] > $best[1]) {
                $best = [(int) round((float) $r['price']), (int) $r['c']];
            }
        }
        return $best[0];
    }

    private static function collectionImg(int $id): string
    {
        $r = Database::one('SELECT image_local, image_original FROM collections WHERE id = ?', [$id]);
        if (!$r) {
            return '';
        }
        $l = (string) ($r['image_local'] ?? '');
        if ($l !== '' && $l[0] === '/') {
            return self::img($l, 200);
        }
        return '';
    }

    private static function img(?string $src, int $w): string
    {
        $src = (string) $src;
        if (str_starts_with($src, '/uploads/')) {
            return '/cdn/img/' . substr($src, 9) . '?width=' . $w;
        }
        return $src;
    }

    /**
     * The perfumes of the offer collection that have a bottle of one of the box sizes, in the collection's order, with
     * what each row shows (name, our bottle, the original bottle, gender, longevity, occasion, match dot) and the
     * variant to put in the cart for each size.
     */
    public static function products(int $collectionId, array $sizes): array
    {
        if (!$sizes) {
            return [];
        }
        $rows = Database::all(
            "SELECT p.id, p.handle, p.title,
                    (SELECT COALESCE(NULLIF(i.src_local, ''), i.src_original) FROM product_images i WHERE i.product_id = p.id ORDER BY i.position, i.id LIMIT 1) AS img
             FROM collection_products cp JOIN products p ON p.id = cp.product_id
             WHERE cp.collection_id = ? AND p.status = 'active' ORDER BY cp.position, p.id LIMIT 1500",
            [$collectionId]
        );
        if (!$rows) {
            return [];
        }
        $ids = array_map(static fn($r) => (int) $r['id'], $rows);
        $in = implode(',', $ids);
        $vars = [];
        foreach (Database::all("SELECT id, product_id, option1, inventory_qty, inventory_policy, track_inventory FROM product_variants WHERE product_id IN ($in) ORDER BY position, id") as $v) {
            $k = Bundles::sizeKey((string) $v['option1']);
            if ($k === '' || !in_array($k, $sizes, true) || isset($vars[(int) $v['product_id']][$k])) {
                continue;
            }
            if ((int) $v['track_inventory'] === 1 && (int) $v['inventory_qty'] <= 0 && (string) $v['inventory_policy'] !== 'continue') {
                continue;            // sold out in this size
            }
            $vars[(int) $v['product_id']][$k] = (int) $v['id'];
        }
        $mf = [];
        foreach (Database::all("SELECT product_id, mkey, value FROM product_metafields WHERE namespace = 'custom' AND product_id IN ($in)
                AND mkey IN ('perfumename','projection','longevity','weight','gender','green_long_lasting','dark_light_green','og_image','popup_original_image','popup_original_name','inspiredby')") as $m) {
            $mf[(int) $m['product_id']][(string) $m['mkey']] = (string) $m['value'];
        }
        $files = [];
        foreach ($mf as $f) {
            foreach (['og_image', 'popup_original_image'] as $k) {
                if (!empty($f[$k])) {
                    $files[$f[$k]] = true;
                }
            }
        }
        $fileUrl = [];
        if ($files) {
            $g = array_keys($files);
            $ph = implode(',', array_fill(0, count($g), '?'));
            foreach (Database::all("SELECT shopify_gid, path, filename FROM media_files WHERE shopify_gid IN ($ph)", $g) as $r) {
                $p = (string) $r['path'];
                $fileUrl[$r['shopify_gid']] = $p !== '' && $p[0] === '/' ? self::img($p, 200) : ((string) $r['filename'] !== '' ? '/cdn/shop/files/' . $r['filename'] . '?width=200' : '');
            }
        }
        $first = static function (string $raw): string {
            $j = json_decode($raw, true);
            $v = is_array($j) ? (string) ($j[0] ?? '') : $raw;
            return trim(preg_replace('/\s+/', ' ', $v) ?? '');
        };
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            if (empty($vars[$id])) {
                continue;
            }
            $f = $mf[$id] ?? [];
            $g = strtolower($first($f['gender'] ?? ''));
            [$gender, $gClass] = str_starts_with($g, 'male') || $g === 'men' || $g === 'man' ? ['For Men', 'male']
                : (str_starts_with($g, 'female') || $g === 'women' || $g === 'woman' ? ['For Women', 'female'] : ['Unisex', 'unisex']);
            $occ = '';
            $j = json_decode((string) ($f['weight'] ?? ''), true);
            if (is_array($j)) {
                $occ = implode(',', array_map(static fn($x) => trim((string) $x), $j));
            }
            $name = trim((string) ($f['perfumename'] ?? ''));
            $out[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : trim((string) preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', (string) $r['title'])),
                'img' => self::img($r['img'], 200),
                'ogImg' => isset($f['og_image']) ? ($fileUrl[$f['og_image']] ?? '') : '',
                'originalImg' => isset($f['popup_original_image']) ? ($fileUrl[$f['popup_original_image']] ?? '') : '',
                'ogName' => trim((string) ($f['popup_original_name'] ?? ($f['inspiredby'] ?? ''))),
                'url' => '/products/' . $r['handle'],
                'longevity' => trim((string) ($f['projection'] ?? '')) !== '' ? trim((string) $f['projection']) : $first($f['longevity'] ?? ''),
                'occasion' => $occ,
                'gender' => $gender,
                'genderClass' => $gClass,
                'isStar' => strtolower(trim((string) ($f['green_long_lasting'] ?? ''))) === 'yes',
                'dotVariant' => strtolower(trim((string) ($f['dark_light_green'] ?? ''))),
                'hasVariant' => false,
                'v' => $vars[$id],
            ];
        }
        return $out;
    }
}
