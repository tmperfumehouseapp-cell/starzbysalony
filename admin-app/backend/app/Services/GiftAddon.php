<?php
/**
 * GiftAddon: the "complimentary perfume" a customer gets on a payment link.
 *
 *   When a customer opens /pay/TOKEN, we pick ONE more perfume that matches their taste (the perfumes in their order) in the
 *   same size they bought, and add it at a small fixed price (default 20 ml Rs. 140, 50 ml Rs. 270, 100 ml Rs. 420).
 *   It is ticked by default; the customer can remove it, or swap it for one of two other picks.
 *   The order itself only changes when the customer pays (PayLinks::settle adds the line inside the payment transaction).
 *
 * "Matches their taste" = a score from what the shop already knows about each perfume:
 *   related products (Shopify recommendations), scent profile, notes, occasion / season, gender, tags, collections,
 *   product type, and how well it sells. Products already in the order, out of stock, or not dearer than the gift price are skipped.
 *
 * Settings (Settings > Order numbers & staff): gift.on, gift.p20, gift.p50, gift.p100 (rupees).
 * Money in this file: PAISE (integers), like PayLinks.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class GiftAddon
{
    public const SIZES = [20 => 140, 50 => 270, 100 => 420];       // ml => default price in rupees
    private const PICKS = 8;                                        // perfumes shown; the customer may take up to settings()['max'] of them
    // perfumes never offered as the gift (owner, 3 Dec 2026: the "Dress to impress" TM Originals cannot be sold at the gift price)
    private const NEVER = ['%dress to impress%'];
    private const META = ['scent_profile' => 3.0, 'notes' => 1.5, 'perfume_note' => 1.5, 'occasion' => 1.0, 'seasons' => 0.8];

    /** @var array<int, array<string,mixed>|null> */
    private static array $memo = [];

    /** @return array{on:bool, prices:array<int,int>} prices in rupees by ml */
    public static function settings(): array
    {
        if (Orders::get('gift.prices_v', '') !== '2') {          // owner, 24 Nov: prices up by about Rs. 20 — an old saved price (130 / 249 / 250 / 399) moves to the new one; a price the owner typed stays
            $old = [20 => ['130'], 50 => ['249', '250'], 100 => ['399']];
            foreach (self::SIZES as $ml => $def) {
                if (in_array(Orders::get('gift.p' . $ml, ''), $old[$ml], true)) {
                    Orders::set('gift.p' . $ml, (string) $def);
                }
            }
            Orders::set('gift.prices_v', '2');
        }
        $p = [];
        foreach (self::SIZES as $ml => $def) {
            $v = (int) Orders::get('gift.p' . $ml, (string) $def);
            $p[$ml] = $v > 0 ? $v : $def;
        }
        return ['on' => Orders::get('gift.on', '1') === '1', 'prices' => $p,
            'max' => max(1, min(self::PICKS, (int) Orders::get('gift.max', '3'))),                 // how many gifts one customer may take (each at the gift price)
            'min_bottles' => max(1, (int) Orders::get('gift.min_bottles', '2')),          // a smaller order (e.g. one perfume) gets no gift offer
            'min_total' => max(0, (int) Orders::get('gift.min_total', '0'))];            // and an order below this subtotal (Rs.) neither
    }

    public static function saveSettings(array $in): void
    {
        Orders::set('gift.on', !empty($in['gift_on']) ? '1' : '0');
        foreach (['gift_max' => [1, 8], 'gift_min_bottles' => [1, 50], 'gift_min_total' => [0, 1000000]] as $k => [$lo, $hi]) {
            if (array_key_exists($k, $in) && trim((string) $in[$k]) !== '') {
                $v = (int) round((float) $in[$k]);
                if ($v < $lo || $v > $hi) {
                    throw new \App\Api\ApiException('Gift setting "' . str_replace('gift_', '', $k) . '" must be between ' . $lo . ' and ' . $hi . '.', 422);
                }
                Orders::set('gift.' . substr($k, 5), (string) $v);
            }
        }
        foreach (self::SIZES as $ml => $def) {
            if (!array_key_exists('gift_p' . $ml, $in)) {
                continue;
            }
            $v = (int) round((float) $in['gift_p' . $ml]);
            if ($v < 1 || $v > 100000) {
                throw new \App\Api\ApiException('The gift price for ' . $ml . ' ml must be between Rs. 1 and Rs. 1,00,000.', 422);
            }
            Orders::set('gift.p' . $ml, (string) $v);
        }
    }

    /**
     * Gift report: how many customers kept / removed the gift, and the money from gifts. For Settings > Order numbers & staff.
     * @return array{periods:list<array<string,mixed>>, recent:list<array<string,mixed>>}
     */
    public static function report(): array
    {
        $periods = [];
        foreach (['Today' => 'CURDATE()', 'Last 7 days' => 'CURDATE() - INTERVAL 6 DAY', 'Last 30 days' => 'CURDATE() - INTERVAL 29 DAY', 'All time' => "'2000-01-01'"] as $label => $from) {
            $r = Database::one("SELECT COUNT(DISTINCT CASE WHEN detail LIKE 'Customer kept%' THEN order_id END) AS kept, COUNT(DISTINCT CASE WHEN detail LIKE 'Customer removed%' THEN order_id END) AS removed
                FROM order_events WHERE event = 'gift' AND created_at >= $from") ?? [];
            $money = (float) Database::value("SELECT COALESCE(SUM(oi.price * oi.quantity), 0) FROM order_items oi WHERE oi.properties_json LIKE '%\"gift\":true%'
                AND oi.order_id IN (SELECT e.order_id FROM order_events e WHERE e.event = 'gift' AND e.detail LIKE 'Customer kept%' AND e.created_at >= $from)");
            $kept = (int) ($r['kept'] ?? 0);
            $removed = (int) ($r['removed'] ?? 0);
            $periods[] = ['label' => $label, 'kept' => $kept, 'removed' => $removed, 'rate' => $kept + $removed > 0 ? (int) round($kept * 100 / ($kept + $removed)) : null, 'money' => $money];
        }
        $recent = Database::all("SELECT o.id, o.order_number, e.detail, e.created_at FROM order_events e JOIN orders o ON o.id = e.order_id
            WHERE e.event = 'gift' ORDER BY e.id DESC LIMIT 20");
        return ['periods' => $periods, 'recent' => array_map(static fn($r) => [
            'id' => (int) $r['id'], 'number' => (string) $r['order_number'], 'kept' => str_starts_with((string) $r['detail'], 'Customer kept'),
            'detail' => (string) $r['detail'], 'when' => date('j M, g:i a', strtotime((string) $r['created_at']) ?: time()),
        ], $recent)];
    }

    /**
     * Gift numbers between two times (for HRMS Sales > Live): customers who kept / removed the gift, the gift money, and the order numbers that kept it.
     * @return array{kept:int, removed:int, money:float, orders:list<string>}
     */
    public static function stats(string $from, string $to): array
    {
        $r = Database::one("SELECT COUNT(DISTINCT CASE WHEN detail LIKE 'Customer kept%' THEN order_id END) AS kept, COUNT(DISTINCT CASE WHEN detail LIKE 'Customer removed%' THEN order_id END) AS removed
            FROM order_events WHERE event = 'gift' AND created_at >= ? AND created_at < ?", [$from, $to]) ?? [];
        $rows = Database::all("SELECT o.order_number, COALESCE(SUM(oi.price * oi.quantity), 0) AS amt, COUNT(*) AS n FROM orders o JOIN order_items oi ON oi.order_id = o.id AND oi.properties_json LIKE '%\"gift\":true%'
            WHERE o.id IN (SELECT e.order_id FROM order_events e WHERE e.event = 'gift' AND e.detail LIKE 'Customer kept%' AND e.created_at >= ? AND e.created_at < ?) GROUP BY o.id, o.order_number", [$from, $to]);
        return ['kept' => (int) ($r['kept'] ?? 0), 'removed' => (int) ($r['removed'] ?? 0), 'bottles' => array_sum(array_map(static fn($x) => (int) $x['n'], $rows)),
            'money' => round(array_sum(array_map(static fn($x) => (float) $x['amt'], $rows)), 2), 'orders' => array_map(static fn($x) => (string) $x['order_number'], $rows)];
    }

    /** The bottle size in ml of a variant ("50 ml", "50ml / Brand / ..."), or 0. Boxes like "6 x 20 ml" are not one bottle: 0. */
    public static function ml(string $s): int
    {
        if (preg_match('/\d\s*[x×*]\s*\d+\s*ml/i', $s)) {
            return 0;
        }
        return preg_match('/(?<![\d.])(\d{2,3})\s*ml\b/i', $s, $m) ? (int) $m[1] : 0;
    }

    /**
     * The gift offer for an order, or null when there is none.
     * @return array{ml:int, price:int, picks:list<array<string,mixed>>}|null
     */
    public static function offer(int $orderId): ?array
    {
        if (array_key_exists($orderId, self::$memo)) {
            return self::$memo[$orderId];
        }
        return self::$memo[$orderId] = self::build($orderId);
    }

    /** The pick the customer chose, checked against the offer (so a price can never be sent from the browser). */
    public static function pick(int $orderId, int $variantId): ?array
    {
        $o = self::offer($orderId);
        foreach ($o['picks'] ?? [] as $p) {
            if ((int) $p['variant_id'] === $variantId) {
                return $p;
            }
        }
        return null;
    }

    /**
     * Several picks at once (the customer may take up to 'max' gifts), each checked against the offer. null = one of them is not offered any more.
     * @param list<int> $variantIds
     * @return list<array<string,mixed>>|null
     */
    public static function pickMany(int $orderId, array $variantIds): ?array
    {
        $o = self::offer($orderId);
        $ids = array_values(array_unique(array_filter(array_map('intval', $variantIds), static fn($x) => $x > 0)));
        if (!$ids) {
            return [];
        }
        if (!$o || count($ids) > (int) $o['max']) {
            return null;
        }
        $out = [];
        foreach ($ids as $id) {
            $p = self::pick($orderId, $id);
            if ($p === null) {
                return null;
            }
            $out[] = $p;
        }
        return $out;
    }

    private static function build(int $orderId): ?array
    {
        $items = Database::all('SELECT oi.product_id, oi.variant_id, oi.variant_title, oi.quantity, oi.properties_json, p.title, p.product_type
            FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? ORDER BY oi.id', [$orderId]);
        return self::buildFrom($items, (float) Database::value('SELECT subtotal FROM orders WHERE id = ?', [$orderId]));
    }

    /**
     * The gift offer for a CART (the checkout of a link sent from the WhatsApp chat). Same rules as for an order.
     * @param list<array{product_id:int, variant_title:string, quantity:int, title:string}> $lines   the cart's own lines (no gift lines)
     * @param int $goodsPaise what the cart's perfumes cost
     */
    public static function offerForCart(array $lines, int $goodsPaise): ?array
    {
        $key = 'cart:' . md5(json_encode([$lines, $goodsPaise]) ?: '');
        if (array_key_exists($key, self::$cartMemo)) {
            return self::$cartMemo[$key];
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn($l) => (int) ($l['product_id'] ?? 0), $lines))));
        $types = [];
        if ($ids) {
            foreach (Database::all('SELECT id, product_type FROM products WHERE id IN (' . implode(',', $ids) . ')') as $r) {
                $types[(int) $r['id']] = (string) $r['product_type'];
            }
        }
        // the cart leaves the size out of a one-option perfume ("50 ml"): read it from the variant itself
        foreach ($lines as $k => $l) {
            if (self::ml((string) ($l['variant_title'] ?? '')) === 0 && (int) ($l['variant_id'] ?? 0) > 0) {
                $v = Database::one('SELECT title, option1 FROM product_variants WHERE id = ?', [(int) $l['variant_id']]);
                $lines[$k]['variant_title'] = $v ? ((self::ml((string) $v['option1']) ? (string) $v['option1'] : (string) $v['title'])) : '';
            }
        }
        $items = array_map(static fn($l) => ['product_id' => (int) $l['product_id'], 'variant_title' => (string) $l['variant_title'], 'quantity' => (int) $l['quantity'],
            'properties_json' => null, 'title' => (string) $l['title'], 'product_type' => $types[(int) $l['product_id']] ?? ''], $lines);
        return self::$cartMemo[$key] = self::buildFrom($items, $goodsPaise / 100);
    }

    /** @var array<string, array<string,mixed>|null> */
    private static array $cartMemo = [];

    /** The chosen picks of a cart offer (variant ids checked against the offer, up to its max; unknown ones are dropped). */
    public static function chosen(?array $offer, array $variantIds): array
    {
        if (!$offer) {
            return [];
        }
        $by = [];
        foreach ($offer['picks'] as $p) {
            $by[(int) $p['variant_id']] = $p;
        }
        $out = [];
        foreach (array_values(array_unique(array_map('intval', $variantIds))) as $id) {
            if (isset($by[$id]) && count($out) < (int) $offer['max']) {
                $out[] = $by[$id];
            }
        }
        return $out;
    }

    /** The order history line for a gift kept at checkout (the order line itself is written by the checkout). */
    public static function logKept(int $orderId, array $g): void
    {
        Orders::event($orderId, 'gift', 'Customer kept the gift perfume: ' . $g['title'] . ' (' . (int) $g['ml'] . ' ml) for ' . Orders::inr((int) $g['charge'] / 100)
            . ' (normal price ' . Orders::inr((int) $g['mrp'] / 100) . ').', ['name' => 'Customer']);
    }

    /** @param list<array<string,mixed>> $items */
    private static function buildFrom(array $items, float $sub): ?array
    {
        $st = self::settings();
        if (!$st['on']) {
            return null;
        }
        $qtyBy = [];
        $src = [];          // the ordered perfumes: product id => title
        $types = [];
        foreach ($items as $i) {
            $props = json_decode((string) ($i['properties_json'] ?? ''), true);
            if (is_array($props) && !empty($props['gift'])) {
                return null;                                    // already has its gift
            }
            $ml = self::ml((string) ($i['variant_title'] ?? ''));
            if (!isset(self::SIZES[$ml]) || (int) $i['product_id'] <= 0) {
                continue;
            }
            $qtyBy[$ml] = ($qtyBy[$ml] ?? 0) + max(1, (int) $i['quantity']);
            $src[(int) $i['product_id']] = (string) $i['title'];
            if (trim((string) $i['product_type']) !== '') {
                $types[mb_strtolower(trim((string) $i['product_type']))] = true;
            }
        }
        if (!$qtyBy) {
            return null;
        }
        // a small order (e.g. one perfume, nothing added in the chat) gets no gift offer
        $bottles = 0;
        foreach ($items as $i) {
            $bottles += max(1, (int) $i['quantity']);
        }
        if ($bottles < $st['min_bottles'] || $sub < $st['min_total']) {
            return null;
        }
        // the size most bought (a tie goes to the bigger bottle)
        uksort($qtyBy, static fn($a, $b) => [$qtyBy[$b], $b] <=> [$qtyBy[$a], $a]);
        $ml = (int) array_key_first($qtyBy);
        $price = $st['prices'][$ml] * 100;

        // candidates: active perfumes with a bottle of that size, dearer than the gift price, in stock
        $rows = Database::all("SELECT v.id AS vid, v.product_id AS pid, v.title AS vtitle, v.option1, v.sku, v.price, v.compare_at_price,
                v.inventory_policy, v.track_inventory, v.inventory_qty, p.title, p.product_type, p.featured_image, p.units_sold
            FROM product_variants v JOIN products p ON p.id = v.product_id
            WHERE p.status = 'active' AND v.price > ? AND (v.option1 LIKE ? OR v.title LIKE ?)
              " . str_repeat(' AND p.title NOT LIKE ?', count(self::NEVER)) . "
            ORDER BY p.units_sold DESC, p.id LIMIT 800", [$price / 100, '%' . $ml . '%ml%', '%' . $ml . '%ml%', ...self::NEVER]);
        $cand = [];
        foreach ($rows as $r) {
            $pid = (int) $r['pid'];
            if (isset($src[$pid]) || isset($cand[$pid])) {
                continue;
            }
            $size = self::ml((string) ($r['option1'] ?? '')) ?: self::ml((string) $r['vtitle']);
            if ($size !== $ml) {
                continue;
            }
            if ((int) $r['track_inventory'] && $r['inventory_policy'] === 'deny' && (int) $r['inventory_qty'] < 1) {
                continue;
            }
            $cand[$pid] = $r;
        }
        if (!$cand) {
            return null;
        }

        $all = array_merge(array_keys($src), array_keys($cand));
        $f = self::features($all);
        $rel = [];
        $in = implode(',', array_map('intval', array_keys($src)));
        foreach (Database::all("SELECT product_id, related_product_id, position FROM product_relations WHERE product_id IN ($in)") as $r) {
            $rel[(int) $r['product_id']][(int) $r['related_product_id']] = (int) $r['position'];
        }

        // men / women of the order: a perfume of the other side is never offered (unisex always fits)
        $srcG = [];
        foreach (array_keys($src) as $sid) {
            $srcG += $f[$sid]['gender'] ?? [];
        }
        $scored = [];
        foreach ($cand as $pid => $r) {
            $cg = $f[$pid]['gender'] ?? [];
            if ($srcG && $cg && !isset($srcG['unisex']) && !isset($cg['unisex']) && !array_intersect_key($srcG, $cg)) {
                continue;
            }
            $best = -INF;
            $because = '';
            $sum = 0.0;
            foreach ($src as $sid => $stitle) {
                $s = self::pair($f[$sid] ?? [], $f[$pid] ?? []);
                if (isset($rel[$sid][$pid])) {
                    $s += 8.0 / (1 + $rel[$sid][$pid] / 4);
                }
                $sum += $s;
                if ($s > $best) {
                    $best = $s;
                    $because = $stitle;
                }
            }
            $type = mb_strtolower(trim((string) $r['product_type']));
            if ($types && $type !== '') {
                $sum += isset($types[$type]) ? 2.0 : -4.0;
            }
            $sum += 0.35 * log(1 + max(0, (int) $r['units_sold']));
            $scored[] = ['pid' => $pid, 'score' => $sum, 'because' => $because];
        }
        usort($scored, static fn($a, $b) => [$b['score'], $a['pid']] <=> [$a['score'], $b['pid']]);

        $gst = Gst::config();
        $picks = [];
        foreach (array_slice($scored, 0, self::PICKS) as $s) {
            $r = $cand[$s['pid']];
            $g = Gst::lines([['product_id' => $s['pid'], 'amount' => $price]]);
            $tax = (int) $g['total'];
            $mrp = (int) round(max((float) $r['price'], (float) ($r['compare_at_price'] ?? 0)) * 100);
            $picks[] = [
                'variant_id' => (int) $r['vid'], 'product_id' => $s['pid'], 'title' => (string) $r['title'],
                'variant_title' => (string) $r['vtitle'], 'sku' => (string) ($r['sku'] ?? ''), 'ml' => $ml,
                'price' => $price, 'tax' => $tax, 'charge' => $price + ($g['on'] && !$gst['included'] ? $tax : 0),
                'hsn' => (string) $g['lines'][0]['hsn'], 'gst_rate' => (float) $g['lines'][0]['rate'],
                'mrp' => $mrp, 'thumb' => self::thumb((int) $s['pid'], (string) ($r['featured_image'] ?? '')), 'because' => $s['because'],
            ];
        }
        return $picks ? ['ml' => $ml, 'price' => $price, 'picks' => $picks, 'max' => min($st['max'], count($picks))] : null;
    }

    /** How alike two perfumes are, from what the shop knows about each. */
    private static function pair(array $a, array $b): float
    {
        $s = 0.0;
        foreach (self::META as $k => $w) {
            $s += $w * count(array_intersect_key($a[$k] ?? [], $b[$k] ?? []));
        }
        $s += 0.5 * min(6, count(array_intersect_key($a['tags'] ?? [], $b['tags'] ?? [])));
        $s += 0.3 * min(5, count(array_intersect_key($a['col'] ?? [], $b['col'] ?? [])));
        $ga = $a['gender'] ?? [];
        $gb = $b['gender'] ?? [];
        if ($ga && $gb) {
            if (array_intersect_key($ga, $gb)) {
                $s += 3.0;
            } elseif (!isset($ga['unisex']) && !isset($gb['unisex'])) {
                $s -= 6.0;                                      // never a women's perfume for a men's order (or the other way)
            }
        }
        return $s;
    }

    /**
     * Words that describe each product: [pid => [feature => [word => true]]].
     * @param list<int> $ids
     */
    private static function features(array $ids): array
    {
        $out = [];
        if (!$ids) {
            return $out;
        }
        $in = implode(',', array_map('intval', array_unique($ids)));
        $keys = array_merge(array_keys(self::META), ['gender']);
        $ph = implode(',', array_fill(0, count($keys), '?'));
        foreach (Database::all("SELECT product_id, mkey, value FROM product_metafields WHERE product_id IN ($in) AND namespace = 'custom' AND mkey IN ($ph)", $keys) as $m) {
            foreach (self::words((string) $m['value'], $m['mkey'] === 'gender') as $w) {
                $out[(int) $m['product_id']][(string) $m['mkey']][$w] = true;
            }
        }
        foreach (Database::all("SELECT product_id, tag FROM product_tags WHERE product_id IN ($in)") as $t) {
            $w = mb_strtolower(trim((string) $t['tag']));
            if ($w !== '') {
                $out[(int) $t['product_id']]['tags'][$w] = true;
            }
        }
        foreach (Database::all("SELECT product_id, collection_id FROM collection_products WHERE product_id IN ($in)") as $c) {
            $out[(int) $c['product_id']]['col'][(int) $c['collection_id']] = true;
        }
        return $out;
    }

    /** A metafield value as a list of lower-case words / references (JSON lists and "a, b, c" text both work). */
    private static function words(string $v, bool $gender): array
    {
        $v = trim($v);
        if ($v === '') {
            return [];
        }
        $j = json_decode($v, true);
        $parts = is_array($j) ? array_map(static fn($x) => is_scalar($x) ? (string) $x : '', $j) : (preg_split('/\s*[,;|\/]\s*/', $v) ?: []);
        $out = [];
        foreach ($parts as $p) {
            $p = mb_strtolower(trim($p));
            if ($p === '') {
                continue;
            }
            if ($gender) {
                $p = match (true) {
                    str_contains($p, 'unisex') => 'unisex',
                    (bool) preg_match('/\b(women|woman|female|her|ladies|lady)\b/', $p) => 'women',
                    (bool) preg_match('/\b(men|man|male|him|gents)\b/', $p) => 'men',
                    default => $p,
                };
            }
            $out[] = $p;
        }
        return array_values(array_unique($out));
    }

    private static function thumb(int $pid, string $img): ?string
    {
        if ($img !== '' && $img[0] === '/') {
            return (string) preg_replace('/\.webp$/', '-480.webp', $img);
        }
        $o = Database::value("SELECT src_original FROM product_images WHERE product_id = ? AND media_type = 'image' ORDER BY position, id LIMIT 1", [$pid]);
        return is_string($o) && preg_match('#^https://cdn\.shopify\.com/#', $o) ? $o . (str_contains($o, '?') ? '&' : '?') . 'width=240' : null;
    }

    /**
     * Adds the chosen gift to the order. Called by PayLinks::settle inside the payment transaction (order and link rows locked).
     * @param array<string,mixed> $g the pick saved in the payment snapshot
     */
    public static function addToOrder(int $orderId, array $g): void
    {
        $price = (int) $g['price'];
        $charge = (int) $g['charge'];
        Database::insert('order_items', [
            'order_id' => $orderId, 'product_id' => (int) $g['product_id'], 'variant_id' => (int) $g['variant_id'], 'title' => mb_substr((string) $g['title'], 0, 500),
            'variant_title' => mb_substr((string) $g['variant_title'], 0, 500), 'sku' => (string) $g['sku'] !== '' ? mb_substr((string) $g['sku'], 0, 100) : null,
            'quantity' => 1, 'price' => $price / 100, 'discount' => 0,
            'hsn_code' => (string) ($g['hsn'] ?? '') !== '' ? (string) $g['hsn'] : null, 'gst_rate' => $g['gst_rate'] ?? null,
            'properties_json' => json_encode(['gift' => true, 'original_price' => (int) $g['mrp'] / 100, 'edited' => false, 'custom' => false]),
        ]);
        Database::execute('UPDATE orders SET subtotal = subtotal + ?, total = total + ?, tax_total = tax_total + ? WHERE id = ?',
            [$price / 100, $charge / 100, (int) $g['tax'] / 100, $orderId]);
        Orders::event($orderId, 'gift', 'Customer kept the gift perfume: ' . $g['title'] . ' (' . (int) $g['ml'] . ' ml) for ' . Orders::inr($charge / 100)
            . ' (normal price ' . Orders::inr((int) $g['mrp'] / 100) . ').', ['name' => 'Customer']);
    }
}
