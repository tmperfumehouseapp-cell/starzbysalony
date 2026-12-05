<?php
/**
 * Public product feed for the website (same domain, so no key in the browser and no CORS):
 *     GET /backend/catalog.php        ->  {"ok":true,"products":[ ... ]}
 * Only products that are "active" in the admin and only fields that are meant to be public. Kept for 30 seconds.
 * (The private /api/v1 stays for other software; it needs a key and sends no CORS headers on purpose.)
 */

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

use App\Core\Database;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');            // Varnish must not keep it; we keep our own 30 s copy below
header('X-Content-Type-Options: nosniff');

$dir = __DIR__ . '/storage/cache';
$file = $dir . '/catalog.json';
if (is_file($file) && (time() - (int) filemtime($file)) < 30) {
    readfile($file);
    exit;
}

try {
    $rows = Database::all("SELECT id, handle, title, description_html, product_type, price_min, compare_at_max, featured_image, rating, rating_count, created_at
                           FROM products WHERE status = 'active' AND (published_at IS NULL OR published_at <= NOW()) ORDER BY id DESC LIMIT 500");
    $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
    $vars = $imgs = $tags = $meta = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (Database::all("SELECT product_id, title, price, compare_at_price, inventory_qty, inventory_policy, track_inventory, sku FROM product_variants WHERE product_id IN ($in) ORDER BY product_id, position, id", $ids) as $v) {
            $vars[(int) $v['product_id']][] = $v;
        }
        foreach (Database::all("SELECT product_id, src_local, src_original FROM product_images WHERE media_type = 'image' AND product_id IN ($in) ORDER BY product_id, position, id", $ids) as $i) {
            $imgs[(int) $i['product_id']][] = (string) ($i['src_local'] ?: $i['src_original']);
        }
        foreach (Database::all("SELECT product_id, tag FROM product_tags WHERE product_id IN ($in)", $ids) as $t) {
            $tags[(int) $t['product_id']][] = (string) $t['tag'];
        }
        try {
            foreach (Database::all("SELECT product_id, mkey, type, value FROM product_metafields WHERE product_id IN ($in) AND type NOT LIKE 'list.%' ORDER BY namespace, mkey", $ids) as $m) {
                $v = trim((string) $m['value']);
                if ($v !== '' && mb_strlen($v) <= 120) {
                    $meta[(int) $m['product_id']][ucfirst(str_replace('_', ' ', (string) $m['mkey']))] = $v;
                }
            }
        } catch (Throwable) {
        }
    }
    $out = [];
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        $vs = $vars[$id] ?? [];
        $stock = false;
        foreach ($vs as $v) {
            if ((int) $v['track_inventory'] === 0 || $v['inventory_policy'] === 'continue' || (int) $v['inventory_qty'] > 0) {
                $stock = true;
            }
        }
        $pics = array_values(array_filter($imgs[$id] ?? [] ?: [(string) $r['featured_image']]));
        $price = (float) $r['price_min'];
        $cmp = (float) ($r['compare_at_max'] ?? 0);
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $r['description_html']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        $tg = $tags[$id] ?? [];
        $out[] = [
            'id' => (string) $r['handle'],
            'title' => (string) $r['title'],
            'category' => (string) ($r['product_type'] ?: 'Jewellery'),
            'price' => $price,
            'comparePrice' => $cmp > $price ? $cmp : 0,
            'images' => $pics,
            'description' => $text,
            'specs' => $meta[$id] ?? new stdClass(),
            'inStock' => $vs ? $stock : true,
            'featured' => in_array('featured', array_map('strtolower', $tg), true),
            'tags' => $tg,
            'createdAt' => (string) $r['created_at'],
        ];
    }
    $json = json_encode(['ok' => true, 'products' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'products' => []]);
    exit;
}
if (!is_dir($dir)) {
    @mkdir($dir, 0775, true);
}
@file_put_contents($file, $json, LOCK_EX);
echo $json;
