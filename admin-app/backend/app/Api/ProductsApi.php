<?php
/** Products in the admin: list, open one, save its details, metafields and pictures, upload pictures. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Cache;
use App\Core\Database;
use App\Core\Html;
use App\Services\ImageStore;
use App\Services\ProductCsv;

final class ProductsApi
{
    private const LOW_STOCK = 10;

    private const SORTS = [
        'newest'     => 'p.created_at DESC, p.id DESC',
        'oldest'     => 'p.created_at ASC, p.id ASC',
        'title'      => 'p.title ASC',
        'best'       => 'p.units_sold DESC, p.id DESC',
        'price_asc'  => 'p.price_min ASC, p.id ASC',
        'price_desc' => 'p.price_max DESC, p.id DESC',
        'updated'    => 'p.updated_at DESC, p.id DESC',
    ];

    /**
     * Params: q, status (all|active|draft|archived), collection (id), type, sort, page, per, meta=1
     * Returns: items[], total, page, pages, counts{all,active,draft,archived}, and with meta=1 also collections[] + types[]
     */
    public function list(array $in): array
    {
        $per  = max(10, min(100, (int) ($in['per'] ?? 50)));
        $page = max(1, (int) ($in['page'] ?? 1));

        [$where, $args] = self::filters($in);

        $order = self::SORTS[(string) ($in['sort'] ?? 'newest')] ?? self::SORTS['newest'];
        $w     = $where;

        $total  = (int) Database::value("SELECT COUNT(*) FROM products p WHERE $w", $args);
        $pages  = max(1, (int) ceil($total / $per));
        $page   = min($page, $pages);
        $offset = ($page - 1) * $per;

        $rows = Database::all(
            "SELECT p.id, p.handle, p.title, p.status, p.vendor, p.product_type, p.price_min, p.price_max, p.featured_image,
                    (SELECT i.src_original FROM product_images i WHERE i.product_id = p.id AND i.media_type = 'image' ORDER BY i.position, i.id LIMIT 1) AS first_original,
                    (SELECT COUNT(*) FROM product_variants v WHERE v.product_id = p.id) AS variants,
                    (SELECT SUM(CASE WHEN v.track_inventory = 1 THEN v.inventory_qty END) FROM product_variants v WHERE v.product_id = p.id) AS stock
               FROM products p WHERE $w ORDER BY $order LIMIT " . (int) $per . ' OFFSET ' . (int) $offset,
            $args
        );

        $items = array_map(static function (array $r): array {
            return [
                'id'       => (int) $r['id'],
                'handle'   => $r['handle'],
                'title'    => $r['title'],
                'status'   => $r['status'],
                'vendor'   => $r['vendor'],
                'type'     => $r['product_type'],
                'priceMin' => (float) $r['price_min'],
                'priceMax' => (float) $r['price_max'],
                'variants' => (int) $r['variants'],
                'stock'    => $r['stock'] === null ? null : (int) $r['stock'],
                'thumb'    => self::picture($r['featured_image'] ?? null, $r['first_original'] ?? null, 160, true),
            ];
        }, $rows);

        $counts = ['all' => 0, 'active' => 0, 'draft' => 0, 'archived' => 0];
        foreach (Database::all('SELECT status, COUNT(*) c FROM products GROUP BY status') as $r) {
            $counts[$r['status']] = (int) $r['c'];
            $counts['all'] += (int) $r['c'];
        }

        $out = ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per, 'counts' => $counts];

        if (!empty($in['meta'])) {
            $out['collections'] = array_map(
                static fn($r) => ['id' => (int) $r['id'], 'title' => $r['title']],
                Database::all('SELECT id, title FROM collections ORDER BY title')
            );
            $out['types'] = array_column(
                Database::all("SELECT DISTINCT product_type FROM products WHERE product_type IS NOT NULL AND product_type <> '' ORDER BY product_type"),
                'product_type'
            );
            $out['vendors'] = array_column(
                Database::all("SELECT DISTINCT vendor FROM products WHERE vendor IS NOT NULL AND vendor <> '' ORDER BY vendor"),
                'vendor'
            );
        }
        return $out;
    }

    /**
     * The WHERE part shared by the list and the export.
     * Params: status, q, collection (id), type, vendor, tag, stock (in|low|out|untracked), ids (comma list)
     * @return array{0:string,1:array}
     */
    private static function filters(array $in): array
    {
        $where = ['1=1'];
        $args  = [];

        $status = (string) ($in['status'] ?? 'all');
        if (in_array($status, ['active', 'draft', 'archived'], true)) {
            $where[] = 'p.status = ?';
            $args[]  = $status;
        }

        $q = trim((string) ($in['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
            $where[] = '(p.title LIKE ? OR p.handle LIKE ? OR p.vendor LIKE ? OR EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND v.sku LIKE ?))';
            array_push($args, $like, $like, $like, $like);
        }

        $collection = (int) ($in['collection'] ?? 0);
        if ($collection > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM collection_products cp WHERE cp.product_id = p.id AND cp.collection_id = ?)';
            $args[]  = $collection;
        }

        foreach (['type' => 'p.product_type', 'vendor' => 'p.vendor'] as $k => $col) {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v !== '') {
                $where[] = "$col = ?";
                $args[]  = mb_substr($v, 0, 255);
            }
        }

        $tag = trim((string) ($in['tag'] ?? ''));
        if ($tag !== '') {
            $where[] = 'EXISTS (SELECT 1 FROM product_tags t WHERE t.product_id = p.id AND t.tag = ?)';
            $args[]  = mb_substr($tag, 0, 255);
        }

        // stock: counted only on variants that track stock (like the Inventory column)
        $tracked = '(SELECT SUM(v.inventory_qty) FROM product_variants v WHERE v.product_id = p.id AND v.track_inventory = 1)';
        switch ((string) ($in['stock'] ?? '')) {
            case 'in':        $where[] = "$tracked > 0"; break;
            case 'low':       $where[] = "$tracked BETWEEN 1 AND " . self::LOW_STOCK; break;
            case 'out':       $where[] = "$tracked <= 0"; break;
            case 'untracked': $where[] = "$tracked IS NULL"; break;
        }

        if (isset($in['ids']) && (string) $in['ids'] !== '') {
            $ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string) $in['ids'])), static fn($n) => $n > 0)), 0, 500);
            $where[] = $ids ? 'p.id IN (' . implode(',', $ids) . ')' : '0';
        }
        return [implode(' AND ', $where), $args];
    }

    /**
     * Products as rows of a Shopify product CSV (same columns, so the file also opens in Shopify). The page asks in parts.
     * Params: the list filters (or ids), sort, offset. Returns: header[], rows[][], total, next
     */
    public function export(array $in): array
    {
        [$w, $args] = self::filters($in);
        $order  = self::SORTS[(string) ($in['sort'] ?? 'newest')] ?? self::SORTS['newest'];
        $offset = max(0, (int) ($in['offset'] ?? 0));
        $chunk  = 100;
        $total  = (int) Database::value("SELECT COUNT(*) FROM products p WHERE $w", $args);
        $ids    = array_map('intval', array_column(Database::all("SELECT p.id FROM products p WHERE $w ORDER BY $order LIMIT $chunk OFFSET $offset", $args), 'id'));
        app_log('products.export ' . count($ids) . ' products (from ' . $offset . ') by ' . (\App\Core\Auth::user()['email'] ?? '?'));
        return [
            'header' => ProductCsv::HEADER,
            'rows'   => ProductCsv::rows($ids),
            'total'  => $total,
            'next'   => $offset + $chunk < $total ? $offset + $chunk : null,
        ];
    }

    /**
     * Import from a product CSV: the page reads the file, groups the rows by Handle and sends up to 50 products at a time.
     * Params: products [{handle, rows:[{column: value}]}], apply (false = only show what would change), overwrite
     */
    public function import(array $in): array
    {
        $list = $in['products'] ?? null;
        if (!is_array($list) || !$list || count($list) > 50) {
            throw new ApiException('Send 1 to 50 products at a time.', 422);
        }
        $apply = !empty($in['apply']);
        $out = ProductCsv::import(array_values($list), $apply, !empty($in['overwrite']));
        if ($apply) {
            app_log('products.import ' . count($list) . ' products by ' . (\App\Core\Auth::user()['email'] ?? '?'));
        }
        return ['results' => $out];
    }

    /** Params: id. Everything the product page shows (read only). */
    public function get(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        $p  = Database::one('SELECT * FROM products WHERE id = ?', [$id]);
        if (!$p) {
            throw new ApiException('Product not found.', 404);
        }

        $images = self::imageList($id);

        $options = array_column(Database::all('SELECT name FROM product_options WHERE product_id = ? ORDER BY position', [$id]), 'name');

        $variants = self::variantList($id);

        $tags = array_column(Database::all('SELECT tag FROM product_tags WHERE product_id = ? ORDER BY tag', [$id]), 'tag');

        $collections = array_map(static fn(array $c): array => ['id' => (int) $c['id'], 'title' => $c['title']],
            Database::all('SELECT c.id, c.title FROM collection_products cp JOIN collections c ON c.id = cp.collection_id WHERE cp.product_id = ? ORDER BY c.title', [$id]));

        $related = ['related' => [], 'complementary' => []];
        foreach (Database::all(
            'SELECT r.relation, x.id, x.title, x.featured_image,
                    (SELECT i.src_original FROM product_images i WHERE i.product_id = x.id AND i.media_type = \'image\' ORDER BY i.position, i.id LIMIT 1) AS first_original
               FROM product_relations r JOIN products x ON x.id = r.related_product_id
              WHERE r.product_id = ? ORDER BY r.relation, r.position', [$id]) as $r) {
            $related[$r['relation']][] = ['id' => (int) $r['id'], 'title' => $r['title'], 'thumb' => self::picture($r['featured_image'], $r['first_original'], 96, true)];
        }

        $metafields = self::metafieldList($id);

        return [
            'product' => [
                'id'          => (int) $p['id'],
                'from_shopify' => !empty($p['shopify_id']),          // "Update photos from Shopify" button on the page
                'handle'      => $p['handle'],
                'title'       => $p['title'],
                'description' => (string) ($p['description_html'] ?? ''),
                'status'      => $p['status'],
                'vendor'      => (string) ($p['vendor'] ?? ''),
                'type'        => (string) ($p['product_type'] ?? ''),
                'template'    => (string) ($p['template_suffix'] ?? ''),
                'seoTitle'    => (string) ($p['seo_title'] ?? ''),
                'seoDescription' => (string) ($p['seo_description'] ?? ''),
                'version'     => (string) $p['updated_at'],
            ],
            'choices' => [
                'collections' => array_map(static fn(array $c): array => ['id' => (int) $c['id'], 'title' => $c['title']], Database::all('SELECT id, title FROM collections ORDER BY title')),
                'types'       => array_column(Database::all("SELECT DISTINCT product_type AS v FROM products WHERE product_type IS NOT NULL AND product_type <> '' ORDER BY v"), 'v'),
                'vendors'     => array_column(Database::all("SELECT DISTINCT vendor AS v FROM products WHERE vendor IS NOT NULL AND vendor <> '' ORDER BY v"), 'v'),
                'templates'   => array_column(Database::all("SELECT DISTINCT template_suffix AS v FROM products WHERE template_suffix IS NOT NULL AND template_suffix <> '' ORDER BY v"), 'v'),
            ],
            'images' => $images, 'options' => $options, 'variants' => $variants, 'tags' => $tags,
            'optionList' => \App\Services\ProductVariantsEditor::options($id),
            'collections' => $collections, 'related' => $related['related'], 'complementary' => $related['complementary'],
            'metafields' => $metafields,
        ];
    }

    /**
     * Params: id, version, title, description, status, type, vendor, template, handle, seoTitle, seoDescription,
     *         tags[], collections[] (ids). Saves the main details, tags and collections of one product.
     */
    public function save(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);

        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 500) {
            throw new ApiException('Title is required (up to 500 characters).', 422);
        }
        $status = (string) ($in['status'] ?? '');
        if (!in_array($status, ['active', 'draft', 'archived'], true)) {
            throw new ApiException('Status must be Active, Draft or Archived.', 422);
        }
        $type   = trim((string) ($in['type'] ?? ''));
        $vendor = trim((string) ($in['vendor'] ?? ''));
        if (mb_strlen($type) > 255 || mb_strlen($vendor) > 255) {
            throw new ApiException('Type and vendor can be up to 255 characters.', 422);
        }
        $template = trim((string) ($in['template'] ?? ''));
        if ($template !== '' && !preg_match('/^[a-z0-9_\-.]{1,100}$/i', $template)) {
            throw new ApiException('Theme template name is not valid.', 422);
        }
        $handle = strtolower(trim((string) ($in['handle'] ?? '')));
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $handle) || strlen($handle) > 255) {
            throw new ApiException('URL handle can only have small letters, numbers and dashes (for example my-product).', 422);
        }
        $seoTitle = trim((string) ($in['seoTitle'] ?? ''));
        $seoDesc  = trim((string) ($in['seoDescription'] ?? ''));
        if (mb_strlen($seoTitle) > 500 || mb_strlen($seoDesc) > 5000) {
            throw new ApiException('SEO title or description is too long.', 422);
        }
        $desc = Html::clean((string) ($in['description'] ?? ''));

        // tags: trimmed, no duplicates (case-insensitive), 255 characters each
        $tags = [];
        foreach ((array) ($in['tags'] ?? []) as $t) {
            if (!is_string($t)) {
                continue;
            }
            $t = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $t) ?? '');
            if ($t === '') {
                continue;
            }
            if (mb_strlen($t) > 255) {
                throw new ApiException('A tag can be up to 255 characters.', 422);
            }
            $tags[mb_strtolower($t)] ??= $t;
        }
        $tags = array_values($tags);
        if (count($tags) > 500) {
            throw new ApiException('A product can have up to 500 tags.', 422);
        }

        $colIds = [];
        foreach ((array) ($in['collections'] ?? []) as $c) {
            $n = filter_var($c, FILTER_VALIDATE_INT);
            if ($n === false || $n < 1) {
                throw new ApiException('Invalid collection list.', 422);
            }
            $colIds[$n] = $n;
        }
        $colIds = array_values($colIds);
        if (count($colIds) > 1000) {
            throw new ApiException('Too many collections.', 422);
        }

        $version = (string) ($in['version'] ?? '');

        // optional parts: only touched when the page sends them
        $mfIn   = isset($in['metafields']) && is_array($in['metafields']) ? $in['metafields'] : null;
        $imgIn  = isset($in['images']) && is_array($in['images']) ? self::cleanImageList($in['images']) : null;
        $varIn  = isset($in['variants']) && is_array($in['variants']) ? self::cleanVariantList($in['variants']) : null;
        // the whole Variants box (options + variants: add, change, delete) when the page sends it
        $structIn = isset($in['structure']) && is_array($in['structure']) ? \App\Services\ProductVariantsEditor::clean($in['structure']) : null;
        // prices that look like a mistake: the page asks first, then sends confirmPrices (owner, 3 Dec 2026)
        if ($structIn !== null && empty($in['confirmPrices']) && ($pw = \App\Services\ProductVariantsEditor::priceWarnings($structIn))) {
            throw new ApiException('PRICE CHECK: ' . implode(' | ', array_slice($pw, 0, 8)), 422);
        }
        $toDelete = [];

        $result = Database::transaction(function () use ($id, $version, $title, $status, $type, $vendor, $template, $handle, $seoTitle, $seoDesc, $desc, $tags, $colIds, $mfIn, $imgIn, $varIn, $structIn, &$toDelete): array {
            $p = Database::one('SELECT * FROM products WHERE id = ? FOR UPDATE', [$id]);
            if (!$p) {
                throw new ApiException('Product not found.', 404);
            }
            if ($version === '' || $version !== (string) $p['updated_at']) {
                throw new ApiException('This product was changed somewhere else after you opened it. Reload the page, then make your change again.', 409);
            }

            // new handle: must be free; the old address keeps working through a 301 redirect
            if ($handle !== $p['handle']) {
                if (Database::value('SELECT id FROM products WHERE handle = ? AND id <> ?', [$handle, $id])) {
                    throw new ApiException('Another product already uses this URL handle.', 422);
                }
                Database::execute('DELETE FROM redirects WHERE from_path = ?', ['/products/' . $handle]);
                Database::execute(
                    'INSERT INTO redirects (from_path, to_path, code) VALUES (?, ?, 301) ON DUPLICATE KEY UPDATE to_path = VALUES(to_path), code = 301',
                    ['/products/' . $p['handle'], '/products/' . $handle]
                );
            }

            // tags
            Database::execute('DELETE FROM product_tags WHERE product_id = ?', [$id]);
            foreach (array_chunk($tags, 200) as $chunk) {
                $ph   = implode(',', array_fill(0, count($chunk), '(?,?)'));
                $args = [];
                foreach ($chunk as $t) {
                    array_push($args, $id, $t);
                }
                Database::execute("INSERT IGNORE INTO product_tags (product_id, tag) VALUES $ph", $args);
            }

            // collections: remove the ones taken away, add new ones at the end of their list
            $current = array_map('intval', array_column(Database::all('SELECT collection_id FROM collection_products WHERE product_id = ?', [$id]), 'collection_id'));
            $remove  = array_values(array_diff($current, $colIds));
            $add     = array_values(array_diff($colIds, $current));
            if ($add) {
                $ph    = implode(',', array_fill(0, count($add), '?'));
                $exist = array_map('intval', array_column(Database::all("SELECT id FROM collections WHERE id IN ($ph)", $add), 'id'));
                if (count($exist) !== count($add)) {
                    throw new ApiException('A selected collection no longer exists. Reload the page.', 422);
                }
            }
            foreach ($remove as $cid) {
                Database::execute('DELETE FROM collection_products WHERE collection_id = ? AND product_id = ?', [$cid, $id]);
            }
            foreach ($add as $cid) {
                Database::execute(
                    'INSERT INTO collection_products (collection_id, product_id, position)
                     SELECT ?, ?, COALESCE(MAX(position), 0) + 1 FROM collection_products WHERE collection_id = ?',
                    [$cid, $id, $cid]
                );
            }
            foreach (array_merge($remove, $add) as $cid) {
                Database::execute('UPDATE collections SET products_count = (SELECT COUNT(*) FROM collection_products WHERE collection_id = ?) WHERE id = ?', [$cid, $cid]);
            }

            if ($mfIn !== null) {
                self::applyMetafields($id, $mfIn);
            }
            if ($imgIn !== null) {
                $toDelete = self::applyImages($id, $imgIn);
            }

            if ($structIn !== null) {
                \App\Services\ProductVariantsEditor::apply($id, $structIn);
                $varIn = null;      // the full list above already has prices, SKUs and stock
            }
            // variants: price, compare-at price, SKU, stock (only rows of this product; the cached price range follows)
            if ($varIn !== null) {
                foreach ($varIn as $v) {
                    $set = ['price = ?', 'compare_at_price = ?', 'sku = ?'];
                    $args = [$v['price'], $v['compareAt'], $v['sku']];
                    if ($v['stock'] !== null) {
                        $set[] = 'inventory_qty = ?';
                        $args[] = $v['stock'];
                    }
                    $args[] = $v['id'];
                    $args[] = $id;
                    Database::execute('UPDATE product_variants SET ' . implode(', ', $set) . ' WHERE id = ? AND product_id = ?', $args);
                }
            }
            if ($varIn !== null || $structIn !== null) {
                Database::execute('UPDATE products p SET
                    price_min = COALESCE((SELECT MIN(price) FROM product_variants WHERE product_id = p.id AND channel <> \'admin\'), (SELECT MIN(price) FROM product_variants WHERE product_id = p.id), 0),
                    price_max = COALESCE((SELECT MAX(price) FROM product_variants WHERE product_id = p.id AND channel <> \'admin\'), (SELECT MAX(price) FROM product_variants WHERE product_id = p.id), 0),
                    compare_at_max = (SELECT MAX(compare_at_price) FROM product_variants WHERE product_id = p.id)
                    WHERE p.id = ?', [$id]);
            }

            // the product itself
            $publishedAt = $p['published_at'];
            if ($status === 'active' && $publishedAt === null) {
                $publishedAt = date('Y-m-d H:i:s');
            }
            Database::execute(
                'UPDATE products SET handle = ?, title = ?, description_html = ?, vendor = ?, product_type = ?, status = ?, seo_title = ?, seo_description = ?,
                        template_suffix = ?, search_text = ?, published_at = ?, updated_at = NOW() WHERE id = ?',
                [$handle, $title, $desc, $vendor !== '' ? $vendor : null, $type !== '' ? $type : null, $status,
                 $seoTitle !== '' ? $seoTitle : null, $seoDesc !== '' ? $seoDesc : null, $template !== '' ? $template : null,
                 self::searchText($id, $title, $vendor, $type, $tags), $publishedAt, $id]
            );

            return [
                'version'     => (string) Database::value('SELECT updated_at FROM products WHERE id = ?', [$id]),
                'handle'      => $handle,
                'description' => $desc,
                'handleChanged' => $handle !== $p['handle'],
                'metafields'  => self::metafieldList($id),
                'images'      => self::imageList($id),
                'variants'    => self::variantList($id),
                'optionList'  => \App\Services\ProductVariantsEditor::options($id),
            ];
        });

        self::deleteFiles($toDelete);   // pictures taken off the product are removed from the disk (after the save worked)
        Cache::flush('pages');          // the shop's saved pages are rebuilt with the new details
        return $result;
    }

    private static function variantList(int $id): array
    {
        return array_map(static fn(array $v): array => [
            'id'        => (int) $v['id'],
            'title'     => $v['title'],
            'options'   => array_values(array_filter([$v['option1'], $v['option2'], $v['option3']], static fn($x) => $x !== null)),
            'sku'       => (string) ($v['sku'] ?? ''),
            'price'     => (float) $v['price'],
            'compareAt' => $v['compare_at_price'] === null ? null : (float) $v['compare_at_price'],
            'stock'     => $v['track_inventory'] ? (int) $v['inventory_qty'] : null,
            'imageId'   => $v['image_id'] === null ? null : (int) $v['image_id'],
            'channel'   => (string) ($v['channel'] ?? 'all'),
        ], Database::all('SELECT id, title, option1, option2, option3, sku, price, compare_at_price, inventory_qty, track_inventory, image_id, channel FROM product_variants WHERE product_id = ? ORDER BY position, id', [$id]));
    }

    /** Variant rows from the page: [{id, price, compareAt, sku, stock}] checked one by one (clear messages). */
    private static function cleanVariantList(array $rows): array
    {
        if (count($rows) > 500) {
            throw new ApiException('Too many variants.', 422);
        }
        $out = [];
        foreach ($rows as $n => $v) {
            if (!is_array($v) || (int) ($v['id'] ?? 0) < 1) {
                throw new ApiException('Variant list is not valid. Reload the page.', 422);
            }
            $row = 'Variant ' . ((int) $n + 1) . ': ';
            $price = $v['price'] ?? '';
            if (!is_numeric($price) || (float) $price < 0 || (float) $price > 10000000) {
                throw new ApiException($row . 'type a price (a number like 499).', 422);
            }
            $cmp = $v['compareAt'] ?? null;
            if ($cmp === '' || $cmp === null) {
                $cmp = null;
            } elseif (!is_numeric($cmp) || (float) $cmp < 0 || (float) $cmp > 10000000) {
                throw new ApiException($row . 'the compare-at price must be a number (or empty).', 422);
            } else {
                $cmp = round((float) $cmp, 2);
            }
            $sku = trim((string) ($v['sku'] ?? ''));
            if (mb_strlen($sku) > 100) {
                throw new ApiException($row . 'SKU can be up to 100 characters.', 422);
            }
            $stock = $v['stock'] ?? null;
            if ($stock === '' || $stock === null) {
                $stock = null;
            } elseif (!is_numeric($stock) || (float) $stock != (int) $stock || abs((int) $stock) > 10000000) {
                throw new ApiException($row . 'stock must be a whole number.', 422);
            } else {
                $stock = (int) $stock;
            }
            $out[] = ['id' => (int) $v['id'], 'price' => round((float) $price, 2), 'compareAt' => $cmp, 'sku' => $sku === '' ? null : $sku, 'stock' => $stock];
        }
        return $out;
    }

    /**
     * Duplicate a product (like Shopify): a new DRAFT with the same pictures, description, variants, prices, stock,
     * tags, collections, metafields, filters and related products. SKUs are left empty (each product needs its own),
     * reviews and sales are not copied. Picture files are shared: removing a picture from the copy never deletes the original's file.
     * Params: id, title (new name). Returns the new id.
     */
    /** A free URL handle made from a name ("Oud Royale" -> oud-royale, oud-royale-2 ...). */
    private static function freeHandle(string $table, string $name, string $prefix): string
    {
        $base = substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'item', 0, 230);
        $handle = $base;
        for ($n = 2; Database::value("SELECT id FROM $table WHERE handle = ?", [$handle]) || Database::value('SELECT 1 FROM redirects WHERE from_path = ?', [$prefix . $handle]); $n++) {
            $handle = $base . '-' . $n;
        }
        return $handle;
    }

    /**
     * Products > Add product: a new product as a Draft (hidden from customers) with one size at Rs. 0, then the normal editor opens
     * for everything else (pictures, description, sizes and prices, collections, SEO). Params: title
     */
    public function create(array $in): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 500) {
            throw new ApiException('Type the product name (up to 500 characters).', 422);
        }
        $id = Database::transaction(function () use ($title): int {
            $id = Database::insert('products', ['handle' => self::freeHandle('products', $title, '/products/'), 'title' => $title, 'status' => 'draft',
                'price_min' => 0, 'price_max' => 0]);
            Database::insert('product_variants', ['product_id' => $id, 'position' => 1, 'title' => 'Default Title', 'price' => 0,
                'inventory_qty' => 0, 'inventory_policy' => 'continue', 'track_inventory' => 0, 'taxable' => 1, 'requires_shipping' => 1]);
            return $id;
        });
        app_log('Product #' . $id . ' "' . $title . '" added in the admin');
        return ['id' => $id];
    }

    /**
     * Product > Delete (owner only, 26 Nov). A product that was ever ordered or reviewed is ARCHIVED instead (hidden from the shop,
     * its old orders, reports and reviews stay right). Anything else is removed with its sizes, pictures, tags, metafields and
     * collection places. Params: id. @return array{deleted:bool, archived:bool}
     */
    public function delete(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        $p = Database::one('SELECT id, title, handle FROM products WHERE id = ?', [$id]);
        if (!$p) {
            throw new ApiException('Product not found.', 404);
        }
        $ordered = (bool) Database::value('SELECT 1 FROM order_items WHERE product_id = ? OR variant_id IN (SELECT id FROM product_variants WHERE product_id = ?) LIMIT 1', [$id, $id]);
        $reviewed = false;
        try {
            $reviewed = (bool) Database::value('SELECT 1 FROM reviews WHERE product_id = ? LIMIT 1', [$id]);
        } catch (\Throwable) {
        }
        if ($ordered || $reviewed) {
            Database::execute("UPDATE products SET status = 'archived' WHERE id = ?", [$id]);
            \App\Core\Cache::flush('data');
            \App\Core\Cache::flush('pages');
            app_log('Product #' . $id . ' "' . $p['title'] . '" archived instead of deleted (it has ' . ($ordered ? 'orders' : 'reviews') . ')');
            return ['deleted' => false, 'archived' => true, 'why' => $ordered ? 'orders' : 'reviews'];
        }
        $cols = array_map('intval', array_column(Database::all('SELECT collection_id FROM collection_products WHERE product_id = ?', [$id]), 'collection_id'));
        Database::transaction(function () use ($id, $cols): void {
            $vids = array_map('intval', array_column(Database::all('SELECT id FROM product_variants WHERE product_id = ?', [$id]), 'id'));
            if ($vids) {
                try {
                    Database::execute('DELETE FROM cart_items WHERE variant_id IN (' . implode(',', $vids) . ')');
                } catch (\Throwable) {
                }
            }
            foreach (['product_variants', 'product_images', 'product_options', 'product_tags', 'product_metafields', 'product_facets', 'collection_products'] as $t) {
                try {
                    Database::execute("DELETE FROM $t WHERE product_id = ?", [$id]);
                } catch (\Throwable) {
                }
            }
            try {
                Database::execute('DELETE FROM product_relations WHERE product_id = ? OR related_product_id = ?', [$id, $id]);
            } catch (\Throwable) {
            }
            Database::execute('DELETE FROM products WHERE id = ?', [$id]);
            foreach ($cols as $cid) {
                Database::execute('UPDATE collections SET products_count = (SELECT COUNT(*) FROM collection_products WHERE collection_id = ?) WHERE id = ?', [$cid, $cid]);
            }
        });
        \App\Core\Cache::flush('data');
        \App\Core\Cache::flush('pages');
        app_log('Product #' . $id . ' "' . $p['title'] . '" deleted in the admin');
        return ['deleted' => true, 'archived' => false];
    }

    public function duplicate(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 500) {
            throw new ApiException('Type a name for the copy (up to 500 characters).', 422);
        }
        $newId = Database::transaction(function () use ($id, $title): int {
            $p = Database::one('SELECT * FROM products WHERE id = ?', [$id]);
            if (!$p) {
                throw new ApiException('Product not found.', 404);
            }
            $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-') ?: 'product';
            $base = substr($base, 0, 230);
            $handle = $base;
            for ($n = 2; Database::value('SELECT id FROM products WHERE handle = ?', [$handle]) || Database::value('SELECT 1 FROM redirects WHERE from_path = ?', ['/products/' . $handle]); $n++) {
                $handle = $base . '-' . $n;
            }
            $row = $p;
            unset($row['id'], $row['created_at'], $row['updated_at']);
            $row = array_merge($row, ['shopify_id' => null, 'handle' => $handle, 'title' => $title, 'status' => 'draft', 'published_at' => null,
                'units_sold' => 0, 'rating' => null, 'rating_count' => 0, 'seo_title' => null]);
            $row = array_filter($row, static fn($k) => is_string($k), ARRAY_FILTER_USE_KEY);
            $newId = Database::insert('products', $row);

            $imgMap = [];
            foreach (Database::all('SELECT * FROM product_images WHERE product_id = ? ORDER BY position, id', [$id]) as $im) {
                $old = (int) $im['id'];
                unset($im['id']);
                foreach (['shopify_id', 'created_at', 'updated_at'] as $k) {
                    if (array_key_exists($k, $im)) {
                        $im[$k] = $k === 'shopify_id' ? null : $im[$k];
                    }
                }
                unset($im['created_at'], $im['updated_at']);
                $im['product_id'] = $newId;
                $imgMap[$old] = Database::insert('product_images', $im);
            }
            foreach (Database::all('SELECT * FROM product_options WHERE product_id = ? ORDER BY position', [$id]) as $o) {
                unset($o['id'], $o['shopify_id'], $o['created_at'], $o['updated_at']);
                $o['product_id'] = $newId;
                Database::insert('product_options', $o);
            }
            foreach (Database::all('SELECT * FROM product_variants WHERE product_id = ? ORDER BY position, id', [$id]) as $v) {
                unset($v['id'], $v['created_at'], $v['updated_at']);
                $v['product_id'] = $newId;
                $v['shopify_id'] = null;
                $v['sku'] = null;
                $v['barcode'] = null;
                if (!empty($v['image_id'])) {
                    $v['image_id'] = $imgMap[(int) $v['image_id']] ?? null;
                }
                Database::insert('product_variants', $v);
            }
            Database::execute('INSERT INTO product_tags (product_id, tag) SELECT ?, tag FROM product_tags WHERE product_id = ?', [$newId, $id]);
            Database::execute('INSERT INTO product_metafields (product_id, namespace, mkey, type, value) SELECT ?, namespace, mkey, type, value FROM product_metafields WHERE product_id = ?', [$newId, $id]);
            Database::execute('INSERT INTO product_relations (product_id, related_product_id, relation, position) SELECT ?, related_product_id, relation, position FROM product_relations WHERE product_id = ?', [$newId, $id]);
            Database::execute('INSERT IGNORE INTO product_facets (filter_id, value, product_id) SELECT filter_id, value, ? FROM product_facets WHERE product_id = ?', [$newId, $id]);
            Database::execute('INSERT INTO collection_products (collection_id, product_id, position)
                SELECT cp.collection_id, ?, (SELECT COALESCE(MAX(x.position), 0) + 1 FROM collection_products x WHERE x.collection_id = cp.collection_id)
                FROM collection_products cp WHERE cp.product_id = ?', [$newId, $id]);
            $tags = array_column(Database::all('SELECT tag FROM product_tags WHERE product_id = ?', [$newId]), 'tag');
            Database::execute('UPDATE products SET search_text = ? WHERE id = ?', [self::searchText($newId, $title, (string) $p['vendor'], (string) $p['product_type'], $tags), $newId]);
            return $newId;
        });
        app_log('products.duplicate #' . $id . ' -> #' . $newId);
        return ['id' => $newId];
    }

    /**
     * Adds one picture to a product right away (the page calls it once per file).
     * Form fields: id, version, file. Returns the new picture and the product's new version.
     */
    public function mediaUpload(array $in): array
    {
        $id      = (int) ($in['id'] ?? 0);
        $version = (string) ($in['version'] ?? '');

        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || is_array($f['error'] ?? null)) {
            throw new ApiException('No picture was received.', 422);
        }
        $err = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiException('This picture is bigger than the server allows (' . ini_get('upload_max_filesize') . ').', 413);
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            throw new ApiException('The picture could not be received. Please try again.', 422);
        }
        if ((int) $f['size'] > 15 * 1024 * 1024) {
            throw new ApiException('A picture can be up to 15 MB.', 422);
        }

        $cur = Database::one('SELECT updated_at FROM products WHERE id = ?', [$id]);
        if (!$cur) {
            throw new ApiException('Product not found.', 404);
        }
        if ($version === '' || $version !== (string) $cur['updated_at']) {
            throw new ApiException('This product was changed somewhere else after you opened it. Reload the page, then try again.', 409);
        }
        if ((int) Database::value('SELECT COUNT(*) FROM product_images WHERE product_id = ?', [$id]) >= 250) {
            throw new ApiException('A product can have up to 250 pictures.', 422);
        }

        $raw  = (string) file_get_contents((string) $f['tmp_name']);
        $path = (new ImageStore())->saveWebp($raw, 'products/' . $id, hash('sha256', $raw) . '|' . microtime(true) . '|' . random_int(1, PHP_INT_MAX));
        if ($path === null) {
            throw new ApiException('This file is not a usable picture. Use JPG, PNG, WEBP or GIF.', 422);
        }
        $size = @getimagesize(PUBLIC_PATH . $path) ?: [0, 0];

        try {
            $out = Database::transaction(function () use ($id, $version, $path, $size): array {
                $p = Database::one('SELECT updated_at FROM products WHERE id = ? FOR UPDATE', [$id]);
                if (!$p || $version !== (string) $p['updated_at']) {
                    throw new ApiException('This product was changed somewhere else after you opened it. Reload the page, then try again.', 409);
                }
                $pos = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM product_images WHERE product_id = ?', [$id]);
                $imgId = Database::insert('product_images', [
                    'product_id' => $id, 'position' => $pos, 'src_local' => $path, 'alt' => '',
                    'width' => $size[0] ?: null, 'height' => $size[1] ?: null, 'media_type' => 'image',
                ]);
                self::refreshFeatured($id);
                Database::execute('UPDATE products SET updated_at = NOW() WHERE id = ?', [$id]);
                return [
                    'image'   => ['id' => $imgId, 'alt' => '', 'thumb' => self::picture($path, null, 480, true), 'full' => self::picture($path, null, 1200, false)],
                    'version' => (string) Database::value('SELECT updated_at FROM products WHERE id = ?', [$id]),
                ];
            });
        } catch (\Throwable $e) {
            self::deleteFiles([$path]);     // the picture was not added, so do not leave the files behind
            throw $e;
        }
        Cache::flush('pages');
        return $out;
    }

    // ------------------------------------------------------------------
    // pictures
    // ------------------------------------------------------------------

    /** @return array<int,array{id:int,alt:string,thumb:?string,full:?string}> */
    private static function imageList(int $id): array
    {
        return array_map(static fn(array $r): array => [
            'id'    => (int) $r['id'],
            'alt'   => (string) ($r['alt'] ?? ''),
            'thumb' => self::picture($r['src_local'] ?? null, $r['src_original'] ?? null, 480, true),
            'full'  => self::picture($r['src_local'] ?? null, $r['src_original'] ?? null, 1200, false),
        ], Database::all("SELECT id, alt, src_local, src_original FROM product_images WHERE product_id = ? AND media_type = 'image' ORDER BY position, id", [$id]));
    }

    /** The page sends the pictures it wants to keep, in order, with their alt text. */
    private static function cleanImageList(array $list): array
    {
        $out = [];
        foreach ($list as $it) {
            $iid = is_array($it) ? filter_var($it['id'] ?? null, FILTER_VALIDATE_INT) : false;
            if ($iid === false || $iid < 1 || isset($out[$iid])) {
                throw new ApiException('The picture list is not valid. Reload the page.', 422);
            }
            $alt = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) ($it['alt'] ?? '')) ?? '');
            if (mb_strlen($alt) > 500) {
                throw new ApiException('Picture description (alt text) can be up to 500 characters.', 422);
            }
            $out[$iid] = $alt;
        }
        if (count($out) > 250) {
            throw new ApiException('A product can have up to 250 pictures.', 422);
        }
        return $out;      // id => alt, in order
    }

    /** @return string[] files that are no longer used by any picture (to delete after the save) */
    private static function applyImages(int $id, array $wanted): array
    {
        $cur = [];
        foreach (Database::all("SELECT id, src_local FROM product_images WHERE product_id = ? AND media_type = 'image'", [$id]) as $r) {
            $cur[(int) $r['id']] = (string) $r['src_local'];
        }
        foreach (array_keys($wanted) as $iid) {
            if (!isset($cur[$iid])) {
                throw new ApiException('A picture was changed somewhere else. Reload the page, then make your change again.', 409);
            }
        }
        $files = [];
        foreach ($cur as $iid => $src) {
            if (!isset($wanted[$iid])) {
                Database::execute('DELETE FROM product_images WHERE id = ? AND product_id = ?', [$iid, $id]);
                if ($src !== '') {
                    $files[] = $src;
                }
            }
        }
        $pos = 0;
        foreach ($wanted as $iid => $alt) {
            $pos++;
            Database::execute('UPDATE product_images SET position = ?, alt = ? WHERE id = ? AND product_id = ?', [$pos, $alt !== '' ? $alt : null, $iid, $id]);
        }
        self::refreshFeatured($id);
        return $files;
    }

    private static function refreshFeatured(int $id): void
    {
        Database::execute(
            "UPDATE products SET featured_image = (SELECT src_local FROM product_images
                 WHERE product_id = ? AND media_type = 'image' AND src_local IS NOT NULL AND src_local <> '' ORDER BY position, id LIMIT 1) WHERE id = ?",
            [$id, $id]
        );
    }

    /** Remove picture files (and their small copy) when nothing else uses them. Never touches anything outside /uploads. */
    private static function deleteFiles(array $paths): void
    {
        foreach (array_unique($paths) as $p) {
            if (!preg_match('#^/uploads/[a-z0-9/_-]+\.webp$#i', $p) || str_contains($p, '..')) {
                continue;
            }
            if ((int) Database::value('SELECT COUNT(*) FROM product_images WHERE src_local = ?', [$p]) > 0) {
                continue;
            }
            @unlink(PUBLIC_PATH . $p);
            @unlink(PUBLIC_PATH . preg_replace('/\.webp$/', '-480.webp', $p));
        }
    }

    // ------------------------------------------------------------------
    // metafields
    // ------------------------------------------------------------------

    /** Field types the page can edit, and the kind of input used for each. */
    private const META_KIND = [
        'single_line_text_field' => 'text', 'url' => 'text', 'color' => 'text', 'date' => 'text', 'date_time' => 'text',
        'multi_line_text_field' => 'textarea',
        'number_integer' => 'number', 'number_decimal' => 'number',
        'boolean' => 'bool',
        'list.single_line_text_field' => 'list',
        'json' => 'json', 'rating' => 'json',
    ];
    /** Types allowed when adding a brand new field. */
    private const META_NEW = ['single_line_text_field', 'multi_line_text_field', 'number_integer', 'number_decimal', 'boolean', 'list.single_line_text_field', 'url', 'color', 'date', 'json',
        'file_reference', 'list.file_reference', 'metaobject_reference', 'list.metaobject_reference', 'product_reference', 'list.product_reference'];

    /** Linked-item fields (files, entries like perfume notes, products): edited with a picker. */
    private static function refKind(string $type): ?string
    {
        $k = \App\Services\CustomData::KIND[$type] ?? null;
        return in_array($k, ['file', 'object', 'product'], true) ? $k : null;
    }

    /** @return array<int,array<string,mixed>> */
    private static function metafieldList(int $id): array
    {
        $rows = Database::all('SELECT namespace, mkey, type, value FROM product_metafields WHERE product_id = ? ORDER BY namespace, mkey', [$id]);

        // names for linked items (files, metaobjects, products), looked up in one go
        $gids = [];
        foreach ($rows as $r) {
            if (!isset(self::META_KIND[$r['type']])) {
                foreach (self::gidsIn((string) $r['value']) as $g) {
                    $gids[$g] = true;
                }
            }
        }
        $names = \App\Services\CustomData::describe(array_keys($gids));

        $out = [];
        foreach ($rows as $r) {
            $type = (string) $r['type'];
            $raw  = (string) ($r['value'] ?? '');
            $kind = self::META_KIND[$type] ?? null;
            $item = ['key' => $r['namespace'] . '.' . $r['mkey'], 'type' => $type, 'kind' => $kind ?? 'ref'];
            $rk = $kind === null ? self::refKind($type) : null;
            if ($rk !== null) {
                // linked items: the ids to save + name / picture of each to show
                $g = \App\Services\CustomData::gidsIn($raw);
                $item['kind']  = $rk;
                $item['multi'] = str_starts_with($type, 'list.');
                $item['value'] = $g;
                $item['refs']  = array_map(static fn($x) => ['gid' => $x] + ($names[$x] ?? ['name' => 'Missing item', 'thumb' => null, 'url' => null, 'kind' => $rk]), $g);
                $item['otype'] = '';
                foreach ($item['refs'] as $ref) {
                    if (!empty($ref['type'])) {
                        $item['otype'] = $ref['type'];      // entries of this field come from this type (the picker shows it)
                        break;
                    }
                }
            } elseif ($kind === 'list') {
                $j = json_decode($raw, true);
                $item['value'] = is_array($j) ? array_values(array_map(static fn($x) => is_scalar($x) ? (string) $x : '', $j)) : ($raw !== '' ? [$raw] : []);
            } elseif ($kind === 'bool') {
                $item['value'] = $raw === 'true';
            } elseif ($kind === 'json') {
                $j = json_decode($raw);
                $item['value'] = $j === null && $raw !== 'null' ? $raw : json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif ($kind !== null) {
                $item['value'] = $raw;
            } else {
                $show = [];
                $thumbs = [];
                foreach (self::gidsIn($raw) as $g) {
                    $n = $names[$g] ?? null;
                    $show[] = $n['name'] ?? $g;
                    if (!empty($n['thumb'])) {
                        $thumbs[] = $n['thumb'];
                    }
                }
                if (!$show) {
                    $show[] = $raw;
                }
                $text = implode(', ', $show);
                $item['value']  = mb_strlen($text) > 300 ? mb_substr($text, 0, 300) . ' ...' : $text;
                $item['thumbs'] = array_slice($thumbs, 0, 4);
            }
            $out[] = $item;
        }
        return self::withAllFields($out);
    }

    /**
     * Every known product field, like Shopify: filled ones keep their value, the others come empty (an "Add" box).
     * Order: Shopify's pinned fields first (its order), then other filled fields, then other empty fields (by name).
     */
    private static function withAllFields(array $filled): array
    {
        $defs = \App\Services\ProductFieldDefs::all();
        $have = [];
        foreach ($filled as $i => $item) {
            $d = $defs[$item['key']] ?? null;
            $filled[$i]['name']   = $d['name'] ?? '';
            $filled[$i]['pinned'] = $d['pinned'] ?? null;
            $filled[$i]['empty']  = false;
            if (($item['kind'] ?? '') === 'object' && ($item['otype'] ?? '') === '' && !empty($d['otype'])) {
                $filled[$i]['otype'] = $d['otype'];
            }
            $have[$item['key']] = true;
        }
        $empty = [];
        foreach ($defs as $k => $d) {
            if (isset($have[$k]) || !preg_match('/^[a-zA-Z0-9_-]{2,100}\.[a-zA-Z0-9_-]{1,64}$/', $k)) {
                continue;
            }
            $type = $d['type'];
            $kind = self::META_KIND[$type] ?? self::refKind($type) ?? 'ref';
            $item = ['key' => $k, 'type' => $type, 'kind' => $kind, 'name' => $d['name'], 'pinned' => $d['pinned'], 'empty' => true];
            if (in_array($kind, ['file', 'object', 'product'], true)) {
                $item['multi'] = str_starts_with($type, 'list.');
                $item['value'] = [];
                $item['refs']  = [];
                $item['otype'] = $kind === 'object' ? ($d['otype'] !== '' ? $d['otype'] : \App\Services\ProductFieldDefs::entryTypeFromValues($k)) : '';
            } elseif ($kind === 'list') {
                $item['value'] = [];
            } elseif ($kind === 'bool') {
                $item['value'] = false;
            } else {
                $item['value'] = '';
            }
            $empty[] = $item;
        }
        $all = array_merge($filled, $empty);
        usort($all, static function (array $a, array $b): int {
            $pa = $a['pinned'] ?? null;
            $pb = $b['pinned'] ?? null;
            if ($pa !== null || $pb !== null) {
                if ($pa === null) {
                    return 1;
                }
                if ($pb === null) {
                    return -1;
                }
                return $pa <=> $pb;
            }
            if ($a['empty'] !== $b['empty']) {
                return $a['empty'] ? 1 : -1;
            }
            return strcasecmp($a['name'] !== '' ? $a['name'] : $a['key'], $b['name'] !== '' ? $b['name'] : $b['key']);
        });
        return $all;
    }

    /** @return string[] Shopify ids (gid://shopify/...) found in a stored value (one id, or a JSON list of ids) */
    private static function gidsIn(string $raw): array
    {
        $j = json_decode($raw, true);
        $items = is_array($j) ? $j : [$raw];
        $out = [];
        foreach ($items as $x) {
            if (is_string($x) && preg_match(\App\Services\CustomData::GID, $x)) {
                $out[] = $x;
            }
        }
        return $out;
    }

    /** Page sends: set {"custom.notes": value}, add [{key,type,value}], remove ["custom.old"]. Only changed fields are sent. */
    private static function applyMetafields(int $id, array $mf): void
    {
        $cur = [];
        foreach (Database::all('SELECT id, namespace, mkey, type FROM product_metafields WHERE product_id = ?', [$id]) as $r) {
            $cur[$r['namespace'] . '.' . $r['mkey']] = $r;
        }

        $remove = [];
        foreach ((array) ($mf['remove'] ?? []) as $k) {
            if (is_string($k) && isset($cur[$k])) {
                Database::execute('DELETE FROM product_metafields WHERE id = ?', [(int) $cur[$k]['id']]);
                $remove[$k] = true;
                unset($cur[$k]);
            }
        }

        foreach ((array) ($mf['set'] ?? []) as $k => $v) {
            $k = (string) $k;
            if (isset($remove[$k])) {
                continue;
            }
            if (!isset($cur[$k])) {
                throw new ApiException('Field "' . $k . '" no longer exists. Reload the page.', 409);
            }
            $type = (string) $cur[$k]['type'];
            if (self::refKind($type) !== null) {
                $val = \App\Services\CustomData::normalize($k, $type, $v);
            } elseif (!isset(self::META_KIND[$type])) {
                throw new ApiException('Field "' . $k . '" (' . $type . ') cannot be edited here yet.', 422);
            } else {
                $val = self::normalizeMeta($k, $type, $v);
            }
            if ($val === null) {
                Database::execute('DELETE FROM product_metafields WHERE id = ?', [(int) $cur[$k]['id']]);
                unset($cur[$k]);
            } else {
                Database::execute('UPDATE product_metafields SET value = ? WHERE id = ?', [$val, (int) $cur[$k]['id']]);
            }
        }

        foreach ((array) ($mf['add'] ?? []) as $n) {
            $key  = is_array($n) ? (string) ($n['key'] ?? '') : '';
            $type = is_array($n) ? (string) ($n['type'] ?? '') : '';
            if (!preg_match('/^([a-zA-Z0-9_-]{2,100})\.([a-zA-Z0-9_-]{1,64})$/', $key, $m)) {
                throw new ApiException('Field name "' . $key . '" is not valid. Use letters, numbers, dashes or underscores like custom.notes.', 422);
            }
            if (!in_array($type, self::META_NEW, true) && !isset(self::META_KIND[$type]) && self::refKind($type) === null) {
                throw new ApiException('This field type cannot be added here.', 422);
            }
            if (isset($cur[$key])) {
                throw new ApiException('Field "' . $key . '" already exists.', 422);
            }
            $val = self::refKind($type) !== null ? \App\Services\CustomData::normalize($key, $type, $n['value'] ?? null) : self::normalizeMeta($key, $type, $n['value'] ?? null);
            if ($val === null) {
                continue;
            }
            if (count($cur) >= 250) {
                throw new ApiException('A product can have up to 250 fields.', 422);
            }
            Database::execute('INSERT INTO product_metafields (product_id, namespace, mkey, type, value) VALUES (?,?,?,?,?)', [$id, $m[1], $m[2], $type, $val]);
            $cur[$key] = ['id' => 0, 'type' => $type];
        }
    }

    /** Checks one field value for its type and returns the text to store; null means "empty, remove it". */
    private static function normalizeMeta(string $key, string $type, mixed $v): ?string
    {
        $bad = static fn(string $why): ApiException => new ApiException('Field "' . $key . '": ' . $why, 422);
        $kind = self::META_KIND[$type] ?? null;

        if ($kind === 'list') {
            if (!is_array($v)) {
                throw $bad('expected a list.');
            }
            $out = [];
            foreach ($v as $x) {
                if (!is_scalar($x)) {
                    throw $bad('expected a list of text.');
                }
                $x = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) $x) ?? '');
                if ($x === '') {
                    continue;
                }
                if (mb_strlen($x) > 255) {
                    throw $bad('each item can be up to 255 characters.');
                }
                $out[$x] = $x;
            }
            if (count($out) > 200) {
                throw $bad('up to 200 items.');
            }
            return $out ? json_encode(array_values($out), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        }
        if ($kind === 'bool') {
            if ($v === true || $v === 'true' || $v === 1 || $v === '1') {
                return 'true';
            }
            if ($v === false || $v === 'false' || $v === 0 || $v === '0') {
                return 'false';
            }
            throw $bad('choose Yes or No.');
        }
        if (!is_scalar($v) && $v !== null) {
            throw $bad('invalid value.');
        }
        $s = (string) ($v ?? '');
        // text that contains HTML tags: keep safe formatting only (no scripts, no on...= handlers, no javascript: links),
        // because old theme pages print metafields as they are
        if (preg_match('~<\s*[a-z!/]~i', $s)) {
            $s = \App\Core\Html::clean($s);
        }

        if ($kind === 'textarea') {
            $s = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $s));
            if (mb_strlen($s) > 60000) {
                throw $bad('too long (up to 60000 characters).');
            }
            return $s === '' ? null : $s;
        }
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        switch ($type) {
            case 'single_line_text_field':
                $s = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $s) ?? '');
                if (mb_strlen($s) > 1000) {
                    throw $bad('too long (up to 1000 characters).');
                }
                return $s;
            case 'url':
                if (strlen($s) > 2048 || !preg_match('#^(https?://|/|mailto:|tel:)\S+$#i', $s)) {
                    throw $bad('enter a link starting with https:// or /.');
                }
                return $s;
            case 'color':
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', $s)) {
                    throw $bad('use a colour like #1a2b3c.');
                }
                return strtolower($s);
            case 'date':
                $d = \DateTime::createFromFormat('!Y-m-d', $s);
                if (!$d || $d->format('Y-m-d') !== $s) {
                    throw $bad('use a date like 2026-12-31.');
                }
                return $s;
            case 'date_time':
                if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:\d{2})?$/', $s)) {
                    throw $bad('use a date and time like 2026-12-31T18:30:00.');
                }
                return $s;
            case 'number_integer':
                if (!preg_match('/^-?\d{1,15}$/', $s)) {
                    throw $bad('enter a whole number.');
                }
                return (string) (int) $s;
            case 'number_decimal':
                if (!preg_match('/^-?\d{1,15}(\.\d{1,10})?$/', $s)) {
                    throw $bad('enter a number like 12.5.');
                }
                return $s;
            case 'json':
            case 'rating':
                if (strlen($s) > 100000) {
                    throw $bad('too long.');
                }
                $j = json_decode($s, true, 32);
                if ($j === null && strtolower($s) !== 'null') {
                    throw $bad('this is not valid JSON.');
                }
                if ($type === 'rating' && !is_array($j)) {
                    throw $bad('a rating must be a JSON object like {"scale_min":"1.0","scale_max":"5.0","value":"4.8"}.');
                }
                return json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        throw $bad('this type cannot be edited here.');
    }

    /** Same words the importer puts in search_text: title, vendor, type, tags and a few key fields. */
    private static function searchText(int $id, string $title, string $vendor, string $type, array $tags): string
    {
        $bits = [$title, $vendor, $type, implode(' ', $tags)];
        foreach (Database::all(
            "SELECT namespace, mkey, value FROM product_metafields WHERE product_id = ?
                AND CONCAT(namespace, '.', mkey) IN ('custom.inspiredby','custom.perfumename','custom.brand_name','custom.inspired_brand','custom.niche_name')", [$id]) as $m) {
            $v = (string) $m['value'];
            $j = json_decode($v, true);
            $bits[] = is_array($j) ? implode(' ', array_map('strval', $j)) : $v;
        }
        return mb_substr(trim(preg_replace('/\s+/u', ' ', implode(' ', $bits)) ?? ''), 0, 20000);
    }

    /**
     * Picture address: our own copy when we have it, otherwise the original Shopify picture
     * (only from cdn.shopify.com, only until the image import has copied it).
     */
    private static function picture(?string $local, ?string $original, int $width, bool $small): ?string
    {
        $local = (string) $local;
        if ($local !== '' && $local[0] === '/') {
            return $small ? preg_replace('/\.webp$/', '-480.webp', $local) : $local;
        }
        $original = (string) $original;
        if (preg_match('#^https://cdn\.shopify\.com/#', $original)) {
            return $original . (str_contains($original, '?') ? '&' : '?') . 'width=' . $width;
        }
        return null;
    }
}