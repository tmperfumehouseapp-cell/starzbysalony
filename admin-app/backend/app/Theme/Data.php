<?php
/**
 * Data: turns database rows into the objects the theme reads (product, collection, linklist, page, shop ...).
 * Names and shapes follow Shopify exactly ({{ product.price }} is in paise, 217000 = Rs. 2,170.00) so the theme
 * code needs no changes. Heavy parts (all variants, all images, a collection's products) are loaded only when used.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Database;

final class Data
{
    public static string $currentPath = '/';

    // ------------------------------------------------------------------ helpers

    public static function cents(mixed $v): int
    {
        return (int) round(((float) $v) * 100);
    }

    /** URL of the best copy of a picture */
    public static function imgSrc(array $r): string
    {
        $l = (string) ($r['src_local'] ?? '');
        return $l !== '' ? $l : (string) ($r['src_original'] ?? '');
    }

    public static function image(array $r, ?int $productId = null): array
    {
        $w = (int) ($r['width'] ?? 0);
        $h = (int) ($r['height'] ?? 0);
        $img = [
            'id' => (int) ($r['id'] ?? 0),
            'src' => self::imgSrc($r),
            'alt' => ($r['alt'] ?? '') !== '' ? (string) $r['alt'] : null,
            'width' => $w ?: null,
            'height' => $h ?: null,
            'aspect_ratio' => $w && $h ? round($w / $h, 6) : null,
            'position' => (int) ($r['position'] ?? 1),
            'media_type' => 'image',
            'product_id' => $productId,
        ];
        $img['preview_image'] = fn() => $img;
        return $img;
    }

    public static function shopFile(string $ref): ?array
    {
        // shopify://shop_images/NAME.png  ->  /cdn/shop/files/NAME.png
        if (!preg_match('#^shopify://(shop_images|files)/(.+)$#', $ref, $m)) {
            return str_starts_with($ref, '/') || str_starts_with($ref, 'http') ? ['src' => $ref, 'alt' => null, 'width' => null, 'height' => null, 'aspect_ratio' => null, 'media_type' => 'image'] : null;
        }
        $name = $m[2];
        $row = null;
        try {
            $row = Database::one('SELECT * FROM shop_files WHERE name = ?', [$name]);
            // theme settings write videos as shopify://files/videos/NAME.mp4; the file itself is saved as NAME.mp4
            if (!$row && str_starts_with($name, 'videos/')) {
                $row = Database::one('SELECT * FROM shop_files WHERE name = ?', [substr($name, 7)]);
            }
        } catch (\Throwable) {
        }
        $w = (int) ($row['width'] ?? 0);
        $h = (int) ($row['height'] ?? 0);
        $src = '/cdn/shop/' . ($m[1] === 'files' ? 'files/' : 'files/') . $name;
        if ($row && !empty($row['url'])) {
            $src = (string) $row['url'];
        }
        // a theme video we do not keep ourselves (e.g. the "Our OG" page): its address on Shopify's video CDN, looked up once a day
        if ((!$row || empty($row['url'])) && preg_match('/\.(mp4|mov|webm)$/i', $name)) {
            $v = self::shopifyVideo(basename($name));
            if ($v !== '') {
                $src = $v;
            }
        }
        $img = [
            'id' => (int) ($row['id'] ?? crc32($name)),
            'src' => $src,
            'url' => $src,
            'alt' => $row['alt'] ?? null,
            'width' => $w ?: null,
            'height' => $h ?: null,
            'aspect_ratio' => $w && $h ? round($w / $h, 6) : null,
            'media_type' => str_contains($name, '.mp4') ? 'video' : 'image',
        ];
        $img['preview_image'] = fn() => $img;
        if ($img['media_type'] === 'video') {
            $img['sources'] = [['url' => $src, 'mime_type' => 'video/mp4', 'format' => 'mp4', 'width' => $w, 'height' => $h]];
        }
        return $img;
    }

    /** The Shopify CDN address of a video file in Shopify > Content > Files, by its file name ('' when unknown). */
    private static function shopifyVideo(string $file): string
    {
        try {
            return (string) \App\Core\Cache::remember('shopify.video.' . md5($file), 86400, static function () use ($file): string {
                $api = new \App\Services\ShopifyClient();
                if (!$api->isConfigured()) {
                    return '';
                }
                $d = $api->graphql('query($q:String){ files(first: 5, query: $q){ nodes{ ... on Video { filename originalSource { url } } } } }', ['q' => 'filename:"' . str_replace('"', '', $file) . '"']);
                foreach ($d['files']['nodes'] ?? [] as $n) {
                    $u = (string) ($n['originalSource']['url'] ?? '');
                    if (($n['filename'] ?? '') === $file && str_starts_with($u, 'https://cdn.shopify.com/')) {
                        return $u;
                    }
                }
                return '';
            });
        } catch (\Throwable $e) {
            app_log('shopify video ' . $file . ': ' . $e->getMessage());
            return '';
        }
    }

    /**
     * A file that a product field points to (file_reference metafield, value "gid://shopify/MediaImage/123").
     * We use our own copy when the picture is saved (media_files.path starts with "/"), else the Shopify address it came from.
     */
    public static function fileByGid(string $gid): ?array
    {
        static $memo = [];
        $gid = trim($gid);
        if (!preg_match('#^gid://shopify/(MediaImage|GenericFile|Video)/\d+$#', $gid)) {
            return null;
        }
        if (array_key_exists($gid, $memo)) {
            return $memo[$gid];
        }
        $row = null;
        try {
            $row = Database::one('SELECT id, filename, path, original_url, width, height, alt FROM media_files WHERE shopify_gid = ?', [$gid]);
        } catch (\Throwable) {
        }
        if (!$row) {
            return $memo[$gid] = null;
        }
        $p = (string) $row['path'];
        $src = $p !== '' && $p[0] === '/' ? $p : (string) ($row['original_url'] ?? '');
        if ($src === '') {
            return $memo[$gid] = null;
        }
        $w = (int) ($row['width'] ?? 0);
        $h = (int) ($row['height'] ?? 0);
        $img = [
            'id' => (int) $row['id'], 'src' => $src, 'url' => $src, 'alt' => $row['alt'] ?: null,
            'width' => $w ?: null, 'height' => $h ?: null, 'aspect_ratio' => $w && $h ? round($w / $h, 6) : null,
            'media_type' => preg_match('/\.(mp4|webm|mov)(\?|$)/i', $src) ? 'video' : 'image',
        ];
        $img['preview_image'] = fn() => $img;
        return $memo[$gid] = $img;
    }

    /** A metaobject entry (perfume note ...) by its Shopify id, as read from a metaobject_reference field. */
    public static function metaobject(string $gid): ?Metaobject
    {
        static $memo = [];
        $gid = trim($gid);
        if (!preg_match('#^gid://shopify/Metaobject/\d+$#', $gid)) {
            return null;
        }
        if (array_key_exists($gid, $memo)) {
            return $memo[$gid];
        }
        $row = null;
        try {
            $row = Database::one('SELECT shopify_gid, type, handle, display, fields_json FROM metaobjects WHERE shopify_gid = ?', [$gid]);
        } catch (\Throwable) {
        }
        if (!$row) {
            return $memo[$gid] = null;
        }
        $fields = json_decode((string) $row['fields_json'], true);
        return $memo[$gid] = new Metaobject($gid, (string) $row['type'], (string) $row['handle'], (string) ($row['display'] ?? ''), is_array($fields) ? $fields : []);
    }

    // ------------------------------------------------------------------ products

    public static function productByHandle(string $handle): ?array
    {
        $r = Database::one("SELECT * FROM products p WHERE handle = ? AND status = 'active' AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')", [$handle]);   // only admin sizes (10 ml): not on the website
        return $r ? self::product($r) : null;
    }

    public static function product(array $r): array
    {
        $id = (int) $r['id'];
        $handle = (string) $r['handle'];
        $cache = [];
        $load = function (string $k, \Closure $fn) use (&$cache) {
            return $cache[$k] ??= $fn();
        };
        $images = fn() => $load('images', fn() => array_map(
            fn($i) => self::image($i, $id),
            Database::all("SELECT i.* FROM product_images i WHERE i.product_id = ? AND i.media_type = 'image' AND NOT (EXISTS (SELECT 1 FROM product_variants av WHERE av.image_id = i.id AND av.channel = 'admin') AND NOT EXISTS (SELECT 1 FROM product_variants wv WHERE wv.image_id = i.id AND wv.channel <> 'admin')) ORDER BY i.position, i.id", [$id])   // no 10 ml (admin-only) photos
        ));
        $variants = fn() => $load('variants', function () use ($id, $handle, $images, &$cache) {
            $imgs = [];
            foreach ($images() as $im) {
                $imgs[$im['id']] = $im;
            }
            $sel = (int) ($_GET['variant'] ?? 0);
            $rows = Database::all("SELECT * FROM product_variants WHERE product_id = ? AND channel <> 'admin' ORDER BY position, id", [$id]);
            $out = [];
            foreach ($rows as $v) {
                $vid = (int) $v['id'];
                $avail = $v['inventory_policy'] === 'continue' || !$v['track_inventory'] || (int) $v['inventory_qty'] > 0;
                $img = $v['image_id'] ? ($imgs[(int) $v['image_id']] ?? null) : null;
                $opts = array_values(array_filter([$v['option1'], $v['option2'], $v['option3']], fn($x) => $x !== null && $x !== ''));
                $out[] = [
                    'id' => $vid,
                    'title' => (string) $v['title'],
                    'option1' => $v['option1'],
                    'option2' => $v['option2'],
                    'option3' => $v['option3'],
                    'options' => $opts,
                    'sku' => $v['sku'] !== '' ? $v['sku'] : null,
                    'barcode' => $v['barcode'] !== '' ? $v['barcode'] : null,
                    'price' => self::cents($v['price']),
                    'compare_at_price' => $v['compare_at_price'] !== null && (float) $v['compare_at_price'] > (float) $v['price'] ? self::cents($v['compare_at_price']) : null,
                    'available' => $avail,
                    'inventory_quantity' => (int) $v['inventory_qty'],
                    'inventory_management' => $v['track_inventory'] ? 'shopify' : null,
                    'inventory_policy' => (string) $v['inventory_policy'],
                    'weight' => (int) $v['weight_grams'],
                    'weight_unit' => 'g',
                    'weight_in_unit' => (float) $v['weight_grams'],
                    'taxable' => (bool) $v['taxable'],
                    'requires_shipping' => (bool) $v['requires_shipping'],
                    'url' => '/products/' . $handle . '?variant=' . $vid,
                    'featured_image' => $img,
                    'image' => $img,
                    'selected' => $sel === $vid,
                    'unit_price' => null,
                    'unit_price_measurement' => null,
                    'selling_plan_allocations' => [],
                    'requires_selling_plan' => false,
                    'quantity_rule' => ['min' => 1, 'max' => null, 'increment' => 1],
                    'incoming' => false,
                    'next_incoming_date' => null,
                    'store_availabilities' => [],
                ];
            }
            return $out;
        });
        $options = fn() => $load('options', fn() => array_column(Database::all('SELECT name FROM product_options WHERE product_id = ? ORDER BY position', [$id]), 'name'));
        $firstAvail = function () use ($variants) {
            $vs = $variants();
            foreach ($vs as $v) {
                if ($v['available']) {
                    return $v;
                }
            }
            return null;
        };
        $selected = function () use ($variants) {
            $sel = (int) ($_GET['variant'] ?? 0);
            if ($sel) {
                foreach ($variants() as $v) {
                    if ($v['id'] === $sel) {
                        return $v;
                    }
                }
            }
            return null;
        };
        $selOrFirst = function () use ($variants, $selected, $firstAvail) {
            return $selected() ?? $firstAvail() ?? ($variants()[0] ?? null);
        };
        $priceMin = self::cents($r['price_min']);
        $priceMax = self::cents($r['price_max']);
        $cmpMax = $r['compare_at_max'] !== null ? self::cents($r['compare_at_max']) : 0;
        $descHtml = (string) ($r['description_html'] ?? '');
        $p = [
            'id' => $id,
            'title' => (string) $r['title'],
            'handle' => $handle,
            'object_type' => 'product',
            'url' => '/products/' . $handle,
            'vendor' => (string) ($r['vendor'] ?? ''),
            'type' => (string) ($r['product_type'] ?? ''),
            'description' => $descHtml,
            'content' => $descHtml,
            'excerpt' => '',
            'price' => $priceMin,
            'price_min' => $priceMin,
            'price_max' => $priceMax,
            'price_varies' => $priceMin !== $priceMax,
            'compare_at_price' => $cmpMax > $priceMin ? $cmpMax : null,
            'compare_at_price_min' => $cmpMax > $priceMin ? $cmpMax : 0,
            'compare_at_price_max' => $cmpMax > $priceMin ? $cmpMax : 0,
            'compare_at_price_varies' => false,
            'available' => fn() => (bool) $firstAvail() || count($variants()) === 0,
            'featured_image' => fn() => ($images()[0] ?? null),
            'featured_media' => fn() => ($images()[0] ?? null),
            'images' => $images,
            'media' => $images,
            'variants' => $variants,
            'options' => $options,
            'options_with_values' => fn() => $load('owv', function () use ($options, $variants, $selOrFirst) {
                $out = [];
                $sv = $selOrFirst();
                foreach ($options() as $i => $name) {
                    $vals = [];
                    foreach ($variants() as $v) {
                        $x = $v['option' . ($i + 1)];
                        if ($x !== null && !in_array($x, $vals, true)) {
                            $vals[] = $x;
                        }
                    }
                    $out[] = ['name' => $name, 'position' => $i + 1, 'values' => $vals, 'selected_value' => $sv['option' . ($i + 1)] ?? ($vals[0] ?? null)];
                }
                return $out;
            }),
            'has_only_default_variant' => fn() => count($options()) === 0 || (count($options()) === 1 && ($options()[0] ?? '') === 'Title'),
            'first_available_variant' => $firstAvail,
            'selected_variant' => $selected,
            'selected_or_first_available_variant' => $selOrFirst,
            'requires_selling_plan' => false,
            'selling_plan_groups' => [],
            'tags' => fn() => $load('tags', fn() => array_column(Database::all('SELECT tag FROM product_tags WHERE product_id = ? ORDER BY tag', [$id]), 'tag')),
            'template_suffix' => ($r['template_suffix'] ?? '') !== '' ? (string) $r['template_suffix'] : null,
            'published_at' => (string) ($r['published_at'] ?? $r['created_at'] ?? ''),
            'created_at' => (string) ($r['created_at'] ?? ''),
            'gift_card?' => false,
            'is_gift_card' => false,
            'collections' => fn() => array_map([self::class, 'collection'], Database::all('SELECT c.* FROM collection_products cp JOIN collections c ON c.id = cp.collection_id WHERE cp.product_id = ? AND c.is_published = 1', [$id])),
            'metafields' => new Keyed(fn(string $ns) => new Keyed(fn(string $k) => self::metafield($r, $ns, $k))),
            'quantity_price_breaks_configured?' => false,
            'units_sold' => (int) ($r['units_sold'] ?? 0),
            'seo' => ['title' => (string) ($r['seo_title'] ?? ''), 'description' => (string) ($r['seo_description'] ?? '')],
        ];
        return $p;
    }

    public static function metafield(array $prod, string $ns, string $key): ?Metafield
    {
        $id = (int) $prod['id'];
        if ($ns === 'reviews') {
            if ($key === 'rating' && $prod['rating'] !== null) {
                return new Metafield('rating', json_encode(['value' => (string) $prod['rating'], 'scale_min' => '1.0', 'scale_max' => '5.0']));
            }
            if ($key === 'rating_count') {
                return new Metafield('number_integer', (string) (int) $prod['rating_count']);
            }
        }
        $row = Database::one('SELECT type, value FROM product_metafields WHERE product_id = ? AND namespace = ? AND mkey = ?', [$id, $ns, $key]);
        if ($row) {
            return new Metafield((string) $row['type'], (string) $row['value']);
        }
        if ($ns === 'custom' && $key === 'units_sold') {
            return new Metafield('number_integer', (string) (int) ($prod['units_sold'] ?? 0));
        }
        return null;
    }

    /**
     * shop.metafields.NAMESPACE.KEY. The numbers that Shopify kept as shop metafields are worked out from our own
     * data (best sellers, bottles sold); anything else can be stored in site_settings as "shop.metafield.NAMESPACE.KEY".
     */
    public static function shopMetafield(string $ns, string $key): ?Metafield
    {
        $home = $ns === 'custom' && ($key === 'total_units_sold' || $key === 'top20_handles');
        $read = function () use ($ns, $key): ?string {
            try {
                $v = Database::value('SELECT svalue FROM site_settings WHERE skey = ?', ['shop.metafield.' . $ns . '.' . $key]);
            } catch (\Throwable) {
                return null;
            }
            return $v === null || $v === false || $v === '' ? null : (string) $v;
        };
        $mk = fn(string $v): Metafield => match (true) {
            $key === 'total_units_sold' => new Metafield('number_integer', (string) (int) $v),
            $key === 'top20_handles'    => new Metafield('list.single_line_text_field', $v),
            default                     => new Metafield('single_line_text_field', $v),
        };

        // 1) a value saved in the database (copied from Shopify once, or typed in by hand)
        $v = $read();
        if ($v === null && $home) {
            \App\Services\ContentImporter::ensureShopMetafields();
            $v = $read();
        }
        if ($v !== null) {
            return $mk($v);
        }
        // 2) worked out from our own product numbers (only perfume-type products count: jewellery and free gifts carry placeholder numbers)
        if ($key === 'total_units_sold' && $home) {
            $n = \App\Core\Cache::remember('shopmeta.units', 3600, fn() => (int) Database::value("SELECT COALESCE(SUM(units_sold), 0) FROM products WHERE status = 'active' AND product_type IN ('Perfume', 'Attar', 'Solidperfume') AND handle NOT LIKE 'complimentary%'"));
            return $mk((string) (int) $n);
        }
        if ($key === 'top20_handles' && $home) {
            $h = \App\Core\Cache::remember('shopmeta.top20', 3600, fn() => array_map(
                'strval',
                array_column(Database::all("SELECT p.handle FROM products p LEFT JOIN product_metafields m ON m.product_id = p.id AND m.namespace = 'custom' AND m.mkey = 'units_sold' WHERE p.status = 'active' AND p.product_type IN ('Perfume', 'Attar', 'Solidperfume') AND p.handle NOT LIKE 'complimentary%' ORDER BY COALESCE(CAST(m.value AS UNSIGNED), p.units_sold) DESC, p.id LIMIT 20"), 'handle')
            ));
            return $mk(json_encode(array_values((array) $h)));
        }
        return null;
    }

    // ------------------------------------------------------------------ collections

    public static function collectionByHandle(string $handle): ?array
    {
        if ($handle === 'all') {
            return self::allCollection();
        }
        $r = Database::one('SELECT * FROM collections WHERE handle = ? AND is_published = 1', [$handle]);
        return $r ? self::collection($r) : null;
    }

    private static function sortSql(?string $sort, bool $manual): string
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

    public static function allCollection(): array
    {
        $from = 'products p';
        $where = "p.status = 'active' AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')"; 
        $total = fn() => (int) Database::value("SELECT COUNT(*) FROM products WHERE status = 'active'");
        $count = fn() => Facets::count($from, $where, []);
        $list = new PagedList(
            function (int $off, int $lim) use ($from, $where) {
                [$ex, $par] = Facets::sql();
                return array_map([self::class, 'product'], Database::all("SELECT p.* FROM {$from} WHERE {$where}{$ex} ORDER BY " . self::sortSql($_GET['sort_by'] ?? 'best-selling', false) . " LIMIT {$lim} OFFSET {$off}", $par));
            },
            $count
        );
        return [
            'id' => 0, 'handle' => 'all', 'title' => 'Products', 'url' => '/collections/all', 'description' => '', 'products' => $list,
            'products_count' => $count, 'all_products_count' => $total, 'image' => null, 'featured_image' => null, 'template_suffix' => null,
            'sort_by' => $_GET['sort_by'] ?? 'best-selling', 'default_sort_by' => 'best-selling', 'sort_options' => Facets::sortOptions(),
            'filters' => fn() => Facets::filters($from, $where, [], 'collection'), 'tags' => [], 'all_tags' => [], 'metafields' => new Keyed(fn() => null),
        ];
    }

    /** Search results for the words in ?q= (every word must be in the title, handle or search text of the product). */
    public static function search(string $terms): array
    {
        $terms = trim(mb_substr($terms, 0, 120));
        $words = self::searchWords($terms);
        $from = 'products p';
        [$where, $params] = self::wordsWhere($words);
        $rank = implode(' ', $words);
        $sort = (string) ($_GET['sort_by'] ?? 'relevance');
        $count = fn() => Facets::count($from, $where, $params);
        $list = new PagedList(
            function (int $off, int $lim) use ($from, $where, $params, $sort, $rank) {
                [$ex, $par] = Facets::sql();
                $order = $sort === 'relevance' || $sort === 'manual'
                    ? '(p.title LIKE ?) DESC, p.units_sold DESC, p.id'
                    : self::sortSql($sort, false);
                $p = array_merge($params, $par);
                if ($sort === 'relevance' || $sort === 'manual') {
                    $p[] = '%' . addcslashes($rank, '%_\\') . '%';
                }
                return array_map([self::class, 'product'], Database::all("SELECT p.* FROM {$from} WHERE {$where}{$ex} ORDER BY {$order} LIMIT {$lim} OFFSET {$off}", $p));
            },
            $count
        );
        return [
            'performed' => $terms !== '', 'terms' => $terms, 'results' => $list, 'results_count' => $count,
            'sort_by' => $sort, 'default_sort_by' => 'relevance', 'sort_options' => Facets::sortOptions(true),
            'filters' => fn() => Facets::filters($from, $where, $params, 'search'), 'types' => ['product'],
        ];
    }

    /** All the words must appear (title, handle or search text). No words = nothing. @return array{0:string,1:array} */
    private static function wordsWhere(array $words): array
    {
        $where = $words ? "p.status = 'active' AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')" : '1 = 0';
        $params = [];
        foreach ($words as $w) {
            $like = '%' . addcslashes($w, '%_\\') . '%';
            $where .= ' AND (p.title LIKE ? OR p.handle LIKE ? OR p.search_text LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        return [$where, $params];
    }

    private static function wordsFind(array $words): bool
    {
        [$where, $params] = self::wordsWhere($words);
        return $words && Database::value("SELECT 1 FROM products p WHERE {$where} LIMIT 1", $params) !== null;
    }

    /**
     * The words to search for, forgiving small mistakes, like a customer types them:
     *   "Aj*mal" -> ajmal (stray symbols inside a word are dropped), "dior-sauvage" -> dior sauvage,
     *   "ajmall" / "suvage" -> ajmal / sauvage (closest word from the product names, 1-2 letters off),
     *   a word that matches nothing at all is left out when the other words still find perfumes.
     */
    public static function searchWords(string $terms): array
    {
        $t = mb_strtolower(trim(mb_substr($terms, 0, 120)));
        $t = preg_replace('/[\s\-_\/,;:|+]+/u', ' ', $t) ?? $t;
        $t = preg_replace('/[^\p{L}\p{N}\s&]+/u', '', $t) ?? $t;          // * . ' " ( ) ! ? ...
        $words = array_slice(preg_split('/\s+/u', trim($t), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6);
        if (!$words || self::wordsFind($words)) {
            return $words;
        }
        // fix each word that finds nothing by itself with the closest word from the product names
        $vocab = self::searchVocab();
        $fixed = [];
        foreach ($words as $w) {
            if (mb_strlen($w) < 3 || preg_match('/\d/', $w) || isset($vocab[$w]) || self::wordsFind([$w])) {      // sizes like 10ml are never changed
                $fixed[] = $w;
                continue;
            }
            $best = null;
            $bestD = mb_strlen($w) <= 4 ? 1 : (mb_strlen($w) <= 7 ? 2 : 3);
            foreach ($vocab as $v => $n) {
                $v = (string) $v;                                   // "100" comes back from the array as a number
                if (abs(strlen($v) - strlen($w)) > $bestD) {
                    continue;
                }
                $d = levenshtein($w, $v);
                if ($d < $bestD || ($d === $bestD && ($best === null || $n > $vocab[$best]))) {      // closest; same distance: the more common word
                    $best = $v;
                    $bestD = $d;
                }
            }
            $fixed[] = $best ?? $w;
        }
        if (self::wordsFind($fixed)) {
            return $fixed;
        }
        // a real word, but the wrong one together ("savage dior" -> sauvage dior): try the near words, one word at a time
        foreach ($fixed as $i => $w) {
            if (mb_strlen($w) < 4 || preg_match('/\d/', $w)) {
                continue;
            }
            $near = [];
            foreach ($vocab as $v => $n) {
                $v = (string) $v;
                if ($v !== $w && abs(strlen($v) - strlen($w)) <= 2 && ($d = levenshtein($w, $v)) <= (mb_strlen($w) <= 5 ? 1 : 2)) {
                    $near[$v] = $d * 100000 - $n;
                }
            }
            asort($near);
            foreach (array_slice(array_keys($near), 0, 5) as $v) {
                $try = $fixed;
                $try[$i] = (string) $v;
                if (self::wordsFind($try)) {
                    return $try;
                }
            }
        }
        // still nothing: keep only the words that find something
        $keep = array_values(array_filter($fixed, static fn($w) => self::wordsFind([$w])));
        return $keep && self::wordsFind($keep) ? $keep : $fixed;
    }

    /** Every word of the active product names (word => how many products have it), kept 10 minutes. */
    private static function searchVocab(): array
    {
        return \App\Core\Cache::remember('search.vocab', 600, static function (): array {
            $v = [];
            foreach (Database::all("SELECT title FROM products WHERE status = 'active'") as $r) {
                $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $r['title'])) ?? '';
                foreach (array_unique(preg_split('/\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: []) as $w) {
                    if (mb_strlen($w) >= 3 && preg_match('/^[a-z0-9]+$/', $w)) {
                        $v[$w] = ($v[$w] ?? 0) + 1;
                    }
                }
            }
            return $v;
        });
    }

    /** What the search box shows while typing: products and collections that match (the "predictive_search" object). */
    public static function predictive(string $terms, int $limit = 10): array
    {
        $terms = trim(mb_substr($terms, 0, 120));
        $limit = max(1, min(20, $limit));
        $products = [];
        $collections = [];
        if ($terms !== '') {
            $words = self::searchWords($terms);
            [$where, $par] = self::wordsWhere($words);
            $par[] = '%' . addcslashes(implode(' ', $words), '%_\\') . '%';
            $products = array_map([self::class, 'product'], Database::all("SELECT p.* FROM products p WHERE {$where} ORDER BY (p.title LIKE ?) DESC, p.units_sold DESC, p.id LIMIT {$limit}", $par));
            $cl = '%' . addcslashes($terms, '%_\\') . '%';
            $collections = array_map([self::class, 'collection'], Database::all("SELECT * FROM collections WHERE is_published = 1 AND title LIKE ? ORDER BY title LIMIT 4", [$cl]));
        }
        return [
            'performed' => $terms !== '', 'terms' => $terms,
            'resources' => ['products' => $products, 'collections' => $collections, 'pages' => [], 'articles' => [], 'queries' => []],
        ];
    }

    public static function collection(array $r): array
    {
        $id = (int) $r['id'];
        $handle = (string) $r['handle'];
        $from = 'products p JOIN collection_products cp ON cp.product_id = p.id';
        $where = "cp.collection_id = ? AND p.status = 'active' AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')";
        $total = fn() => (int) Database::value("SELECT COUNT(*) FROM collection_products cp JOIN products p ON p.id = cp.product_id WHERE cp.collection_id = ? AND p.status = 'active'", [$id]);
        $count = fn() => Facets::count($from, $where, [$id]);
        $list = new PagedList(
            function (int $off, int $lim) use ($from, $where, $id) {
                [$ex, $par] = Facets::sql();
                return array_map([self::class, 'product'], Database::all(
                    "SELECT p.* FROM {$from} WHERE {$where}{$ex} ORDER BY " . self::sortSql($_GET['sort_by'] ?? null, true) . " LIMIT {$lim} OFFSET {$off}",
                    array_merge([$id], $par)
                ));
            },
            $count
        );
        $imgSrc = (string) ($r['image_local'] ?: $r['image_original']);
        $img = $imgSrc !== '' ? ['id' => $id, 'src' => $imgSrc, 'alt' => (string) $r['title'], 'width' => null, 'height' => null, 'aspect_ratio' => null, 'media_type' => 'image'] : null;
        $meta = json_decode((string) ($r['metafields_json'] ?? ''), true);
        $meta = is_array($meta) ? $meta : [];
        return [
            'id' => $id,
            'handle' => $handle,
            'title' => (string) $r['title'],
            'url' => '/collections/' . $handle,
            'description' => (string) ($r['description_html'] ?? ''),
            'seo' => ['title' => (string) ($r['seo_title'] ?? ''), 'description' => (string) ($r['seo_description'] ?? '')],
            'products' => $list,
            'products_count' => $count,
            'all_products_count' => $total,
            'image' => $img,
            'featured_image' => $img,
            'template_suffix' => ($r['template_suffix'] ?? '') !== '' ? (string) $r['template_suffix'] : null,
            'sort_by' => $_GET['sort_by'] ?? ($r['sort_order'] ?: 'manual'),
            'default_sort_by' => 'manual',
            'sort_options' => Facets::sortOptions(),
            'filters' => fn() => Facets::filters($from, $where, [$id], 'collection'),
            'tags' => [],
            'all_tags' => [],
            'published_at' => (string) ($r['created_at'] ?? ''),
            'metafields' => new Keyed(fn(string $ns) => new Keyed(function (string $k) use ($meta, $ns) {
                $v = $meta[$ns][$k] ?? ($meta[$ns . '.' . $k] ?? null);
                if ($v === null) {
                    return null;
                }
                return new Metafield(is_array($v) ? (string) ($v['type'] ?? 'single_line_text_field') : 'single_line_text_field', is_array($v) ? (string) ($v['value'] ?? '') : (string) $v);
            })),
        ];
    }

    // ------------------------------------------------------------------ pages and menus

    public static function pageByHandle(string $handle): ?array
    {
        $r = Database::one('SELECT * FROM pages WHERE handle = ? AND is_published = 1', [$handle]);
        if (!$r) {
            return null;
        }
        return [
            'id' => (int) $r['id'], 'handle' => (string) $r['handle'], 'title' => (string) $r['title'], 'url' => '/pages/' . $r['handle'],
            'content' => (string) $r['body_html'], 'template_suffix' => ($r['template'] ?? '') !== '' ? (string) $r['template'] : null,
            'author' => '', 'published_at' => (string) $r['created_at'], 'metafields' => new Keyed(fn() => null),
        ];
    }

    public static function linklist(string $handle): ?array
    {
        $m = Database::one('SELECT * FROM menus WHERE handle = ?', [$handle]);
        if (!$m && in_array($handle, ['main-menu', 'footer'], true)) {
            // first visit on a fresh database: add the two standard menus once, then look again
            try {
                \App\Services\ThemeSeeder::seedMenus();
            } catch (\Throwable $e) {
            }
            $m = Database::one('SELECT * FROM menus WHERE handle = ?', [$handle]);
        }
        if (!$m) {
            return null;
        }
        $rows = Database::all('SELECT * FROM menu_items WHERE menu_id = ? ORDER BY position, id', [(int) $m['id']]);
        $by = [];
        foreach ($rows as $r) {
            $by[(int) ($r['parent_id'] ?? 0)][] = $r;
        }
        $build = function (int $parent) use (&$build, $by): array {
            $out = [];
            foreach ($by[$parent] ?? [] as $r) {
                $out[] = self::link($r, $build((int) $r['id']));
            }
            return $out;
        };
        $links = $build(0);
        $levels = 0;
        foreach ($links as $l) {
            $levels = max($levels, 1 + $l['levels']);
        }
        return ['handle' => (string) $m['handle'], 'title' => (string) $m['title'], 'links' => $links, 'levels' => $levels];
    }

    private static function link(array $r, array $children): array
    {
        $url = (string) $r['url'];
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $type = 'http_link';
        $handle = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtolower(trim((string) $r['title']))), '-');
        $obj = null;
        if ($url === '/' || $path === '') {
            $type = 'frontpage_link';
        } elseif (preg_match('#^/collections/all$#', $path)) {
            $type = 'catalog_link';
        } elseif (preg_match('#^/collections/([^/]+)$#', $path, $m)) {
            $type = 'collection_link';
            $obj = fn() => self::collectionByHandle($m[1]);
        } elseif ($path === '/collections') {
            $type = 'collections_link';
        } elseif (preg_match('#^/products/([^/]+)$#', $path, $m)) {
            $type = 'product_link';
            $obj = fn() => self::productByHandle($m[1]);
        } elseif (preg_match('#^/pages/([^/]+)$#', $path, $m)) {
            $type = 'page_link';
            $obj = fn() => self::pageByHandle($m[1]);
        } elseif ($path === '/search') {
            $type = 'search_link';
        } elseif (preg_match('#^/blogs/#', $path)) {
            $type = 'blog_link';
        }
        $isLocal = !preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url) && !str_starts_with($url, '//');
        $cur = self::$currentPath;
        $current = $isLocal && ($path === '' ? '/' : $path) === $cur;
        $active = $isLocal && ($current || ($path !== '' && $path !== '/' && str_starts_with($cur, rtrim($path, '/') . '/')));
        $childActive = false;
        $childCurrent = false;
        foreach ($children as $c) {
            if ($c['active'] || $c['child_active']) {
                $childActive = true;
            }
            if ($c['current'] || $c['child_current']) {
                $childCurrent = true;
            }
        }
        $levels = 0;
        foreach ($children as $c) {
            $levels = max($levels, 1 + $c['levels']);
        }
        return [
            'title' => (string) $r['title'], 'url' => $url, 'type' => $type, 'handle' => $handle, 'object' => $obj,
            'active' => $active, 'child_active' => $childActive, 'current' => $current, 'child_current' => $childCurrent,
            'links' => $children, 'levels' => $levels,
        ];
    }
}