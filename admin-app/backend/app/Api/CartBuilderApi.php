<?php
/** Online Store > Cart Builder: your own cart drawer. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;
use App\Services\CartDrawer;
use App\Theme\CartDrawerFront;

final class CartBuilderApi
{
    /** Everything the builder screen needs when it opens. */
    public function get(array $in): array
    {
        $row = CartDrawer::load();
        return [
            'enabled'     => $row['enabled'],
            'version'     => $row['version'],
            'config'      => $row['config'],
            'defaults'    => CartDrawer::defaults(),
            'fonts'       => array_keys(CartDrawer::FONTS),
            'collections' => array_map(static fn($r) => ['handle' => $r['handle'], 'title' => $r['title']],
                Database::all('SELECT handle, title FROM collections WHERE is_published = 1 ORDER BY title')),
            'engine_ready' => is_file(dirname(__DIR__) . '/Theme/cart-drawer.js'),
        ];
    }

    /**
     * Save, then the website shows it (the page cache and Varnish are cleared by the Dispatcher after every save).
     * Params: enabled, config {..}
     */
    public function save(array $in): array
    {
        $config = CartDrawer::clean(is_array($in['config'] ?? null) ? $in['config'] : [], true);
        $enabled = !empty($in['enabled']);
        if ($enabled && !is_file(dirname(__DIR__) . '/Theme/cart-drawer.js')) {
            throw new ApiException('The file backend/app/Theme/cart-drawer.js is missing on the server. Upload it first, then save again.', 422);
        }
        CartDrawer::save($enabled, $config);
        app_log('cartbuilder.save enabled=' . ($enabled ? 'yes' : 'no'));
        return $this->get([]);
    }

    /** Back to the starting design (does not change on/off). */
    public function reset(array $in): array
    {
        $row = CartDrawer::load();
        CartDrawer::save($row['enabled'], CartDrawer::clean([], false));
        return $this->get([]);
    }

    /**
     * A believable cart for the preview: two real products from your store, plus the suggested products the draft settings would show.
     * Params: config {..} (the draft, optional), empty (1 = show the empty cart)
     */
    public function sample(array $in): array
    {
        $cfg = CartDrawer::clean(is_array($in['config'] ?? null) ? $in['config'] : [], false);
        $empty = !empty($in['empty']);
        $items = [];
        $ids = [];
        if (!$empty) {
            $rows = [];
            foreach (Database::all("SELECT p.id AS pid, p.handle, p.title, p.featured_image FROM products p WHERE p.status = 'active' ORDER BY p.units_sold DESC, p.id LIMIT 12") as $p) {
                $v = Database::one('SELECT id AS vid, title AS vtitle, price FROM product_variants WHERE product_id = ? AND price > 0 ORDER BY position, id LIMIT 1', [(int) $p['pid']]);
                if ($v) {
                    $rows[] = $p + $v;
                }
                if (count($rows) >= 2) {
                    break;
                }
            }
            foreach ($rows as $i => $r) {
                $img = (string) $r['featured_image'];
                if ($img === '' || $img[0] !== '/') {
                    $o = Database::value("SELECT src_original FROM product_images WHERE product_id = ? AND media_type = 'image' ORDER BY position, id LIMIT 1", [(int) $r['pid']]);
                    $img = is_string($o) && preg_match('#^https://cdn\.shopify\.com/#', $o) ? $o . (str_contains($o, '?') ? '&' : '?') . 'width=240' : '';
                }
                $price = (int) round((float) $r['price'] * 100);
                $qty = $i === 0 ? 1 : 2;
                $ids[] = (int) $r['pid'];
                $items[] = [
                    'key' => $r['vid'] . ':sample', 'id' => (int) $r['vid'], 'variant_id' => (int) $r['vid'], 'product_id' => (int) $r['pid'],
                    'product_title' => (string) $r['title'], 'title' => (string) $r['title'], 'variant_title' => $r['vtitle'] !== 'Default Title' ? (string) $r['vtitle'] : null,
                    'image' => $img !== '' ? $img : null, 'url' => '/products/' . $r['handle'], 'quantity' => $qty,
                    'final_price' => $price, 'final_line_price' => $price * $qty,
                    'properties' => $i === 1 ? ['Box' => '6 x 20 ml'] : new \stdClass(),
                ];
            }
        }
        $total = array_sum(array_column($items, 'final_line_price'));
        // a pretend "add 1 more" for the first combo deal, so the preview shows the combo push
        $deals = array_map(static fn(array $d) => ['id' => (int) $d['id'], 'title' => \App\Services\Bundles::title($d)], array_slice(\App\Services\Bundles::active(), 0, 6));
        $hint = $deals && $items ? ['deal_id' => $deals[0]['id'], 'title' => $deals[0]['title'], 'missing' => 1, 'need' => 4, 'have' => 3, 'noun' => 'perfume', 'saving_est' => 50000] : null;
        return [
            'deals'  => $deals,
            'cart'   => ['items' => $items, 'item_count' => array_sum(array_column($items, 'quantity')), 'total_price' => $total, 'original_total_price' => $total, 'total_discount' => 0, 'currency' => 'INR', 'note' => null,
                'tm_bundle' => ['saving' => 0, 'applied' => [], 'hint' => $hint, 'coupon' => null]],
            'upsell' => $cfg['upsell']['on'] || $empty ? CartDrawerFront::upsell($cfg, $ids, $empty) : [],
        ];
    }

    /** Product search for the "pick products" list. Params: q */
    public function products(array $in): array
    {
        $q = trim((string) ($in['q'] ?? ''));
        $args = [];
        $where = "p.status = 'active'";
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 80), '%_\\') . '%';
            $where .= ' AND (p.title LIKE ? OR p.vendor LIKE ?)';
            array_push($args, $like, $like);
        }
        $rows = Database::all("SELECT p.id, p.title, p.featured_image, p.price_min FROM products p WHERE $where ORDER BY p.units_sold DESC, p.id LIMIT 30", $args);
        return ['products' => array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => (string) $r['title'], 'price' => (float) $r['price_min'],
            'thumb' => $r['featured_image'] ? preg_replace('/\.webp$/', '-480.webp', (string) $r['featured_image']) : null,
        ], $rows)];
    }

    /** Titles of products by id (to show the picked ones). Params: ids [..] */
    public function productNames(array $in): array
    {
        $raw = $in['ids'] ?? [];
        $raw = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = array_values(array_unique(array_filter(array_map('intval', $raw), static fn($x) => $x > 0)));
        if (!$ids) {
            return ['products' => []];
        }
        $list = implode(',', array_slice($ids, 0, 24));
        $rows = Database::all("SELECT id, title, featured_image FROM products WHERE id IN ($list) ORDER BY FIELD(id, $list)");
        return ['products' => array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => (string) $r['title'],
            'thumb' => $r['featured_image'] ? preg_replace('/\.webp$/', '-480.webp', (string) $r['featured_image']) : null,
        ], $rows)];
    }

    /** Your discount codes, to build the offers list from. */
    public function discounts(array $in): array
    {
        $rows = Database::all("SELECT code, type, value, min_subtotal FROM discounts WHERE is_active = 1 AND (ends_at IS NULL OR ends_at > NOW()) ORDER BY code LIMIT 100");
        return ['discounts' => array_map(static fn($r) => [
            'code' => (string) $r['code'], 'type' => (string) $r['type'], 'value' => (float) $r['value'],
            'min' => $r['min_subtotal'] === null ? null : (float) $r['min_subtotal'],
        ], $rows)];
    }
}