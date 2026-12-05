<?php
/**
 * Customer segments (Admin > Customers > Segments), like Shopify's.
 *
 * A "person" is one 10-digit mobile number. People come from:
 *   - orders (real orders, drafts and unpaid payment links left out): how many, how much, first / last, COD / prepaid, RTO,
 *     city / state, channel, what they bought
 *   - abandoned checkouts (reached payment and did not pay, payment failed, or verified the OTP and stopped)
 *   - product views: the shop's visitor id (track.js) is linked to the mobile when the person verifies an OTP or places
 *     an order (visitor_phones), so their product page views (kept 13 months) can be matched to the number.
 *
 * Only reads orders. Saved segments are just a name + the filters (customer_segments).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class Segments
{
    private static bool $ready = false;
    public const SIZES = ['20ml', '30ml', '50ml', '100ml'];
    public const CHANNELS = ['web' => 'Website', 'admin' => 'Team', 'whatsapp' => 'WhatsApp', 'shopify' => 'Shopify', 'api' => 'API'];

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Orders::ensure();
        if (Orders::get('seg.schema', '') !== '1') {
            Database::execute("CREATE TABLE IF NOT EXISTS customer_segments (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(120) NOT NULL,
                filters TEXT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Database::execute("CREATE TABLE IF NOT EXISTS visitor_phones (
                visitor CHAR(16) NOT NULL,
                phone CHAR(10) NOT NULL,
                first_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (visitor, phone),
                KEY idx_vp_phone (phone)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Orders::set('seg.schema', '1');
        }
        self::$ready = true;
    }

    /** Remember that this browser (shop visitor id) belongs to this mobile. Never breaks the caller. */
    public static function linkVisitor(string $visitor, string $phone): void
    {
        $phone = Orders::phone10($phone);
        if (!preg_match('/^[0-9a-f]{16}$/', $visitor) || !preg_match('/^[6-9]\d{9}$/', $phone)) {
            return;
        }
        try {
            self::ensure();
            Database::execute('INSERT INTO visitor_phones (visitor, phone) VALUES (?, ?) ON DUPLICATE KEY UPDATE last_at = NOW()', [$visitor, $phone]);
        } catch (\Throwable $e) {
            app_log('segments link: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ saved segments

    public static function saved(): array
    {
        self::ensure();
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'filters' => json_decode((string) $r['filters'], true) ?: []],
            Database::all('SELECT id, name, filters FROM customer_segments ORDER BY name'));
    }

    public static function save(int $id, string $name, array $filters): int
    {
        self::ensure();
        $name = trim(mb_substr($name, 0, 120));
        if ($name === '') {
            throw new ApiException('Give the segment a name.', 422);
        }
        $json = json_encode(self::clean($filters), JSON_UNESCAPED_UNICODE);
        if ($id > 0) {
            Database::execute('UPDATE customer_segments SET name = ?, filters = ? WHERE id = ?', [$name, $json, $id]);
            return $id;
        }
        return (int) Database::insert('customer_segments', ['name' => $name, 'filters' => $json]);
    }

    public static function delete(int $id): void
    {
        self::ensure();
        Database::execute('DELETE FROM customer_segments WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------------ filters

    /** Only known filters, with safe values. */
    public static function clean(array $f): array
    {
        $int = static fn($v, int $max) => $v === null || $v === '' ? null : max(0, min($max, (int) $v));
        $ids = static fn($v) => array_slice(array_values(array_unique(array_filter(array_map('intval', is_array($v) ? $v : explode(',', (string) $v)), static fn($n) => $n > 0))), 0, 50);
        $pick = static fn($v, array $ok) => in_array((string) $v, $ok, true) ? (string) $v : '';
        $out = [
            'orders_min' => $int($f['orders_min'] ?? null, 100000), 'orders_max' => $int($f['orders_max'] ?? null, 100000),
            'spent_min' => $int($f['spent_min'] ?? null, 100000000), 'spent_max' => $int($f['spent_max'] ?? null, 100000000),
            'last' => $pick($f['last'] ?? '', ['within', 'not_within']), 'last_days' => $int($f['last_days'] ?? null, 3650),
            'bought' => $ids($f['bought'] ?? []), 'size' => $pick($f['size'] ?? '', self::SIZES),
            'viewed' => $ids($f['viewed'] ?? []), 'viewed_days' => $int($f['viewed_days'] ?? null, 400), 'viewed_not_bought' => !empty($f['viewed_not_bought']),
            'abandoned' => $pick($f['abandoned'] ?? '', ['any', 'failed', 'left', 'otp', 'none']), 'abandoned_days' => $int($f['abandoned_days'] ?? null, 90),
            'pay' => $pick($f['pay'] ?? '', ['cod', 'prepaid']), 'rto' => $pick($f['rto'] ?? '', ['exclude', 'only']),
            'city' => mb_substr(trim((string) ($f['city'] ?? '')), 0, 80), 'state' => mb_substr(trim((string) ($f['state'] ?? '')), 0, 80),
            'channel' => array_values(array_intersect(is_array($f['channel'] ?? null) ? $f['channel'] : explode(',', (string) ($f['channel'] ?? '')), array_keys(self::CHANNELS))),
        ];
        return $out;
    }

    private static function p10sql(string $col): string
    {
        return "RIGHT(REPLACE(REPLACE(REPLACE(REPLACE($col, ' ', ''), '+', ''), '-', ''), '(', ''), 10)";
    }

    /**
     * Everyone matching the filters, best customers first (spent, then last order).
     * @return array<int,array<string,mixed>>
     */
    public static function people(array $f): array
    {
        self::ensure();
        $mem = strtoupper(trim((string) ini_get('memory_limit')));
        if (preg_match('/^(\d+)M$/', $mem, $mm) && (int) $mm[1] < 512) {
            @ini_set('memory_limit', '512M');                    // tens of thousands of customers (old Shopify history)
        }
        PayLinks::ensure();
        Checkout::ensure();
        Checkout::lead('');
        $f = self::clean($f);
        $p10 = self::p10sql('o.phone');
        $now = time();
        $people = [];

        // 1. buyers: the website's orders + old Shopify orders (Customers > Segments > Old Shopify customers)
        $rows = [];
        foreach (Database::all("SELECT $p10 AS p, o.ship_name, o.email, o.ship_city, o.ship_state, o.ship_pincode, o.total, o.placed_at, o.payment_method, o.pay_mode,
                o.payment_status, o.fulfillment_status, o.source
                FROM orders o WHERE o.is_draft = 0 AND " . Orders::realSql() . " AND o.phone IS NOT NULL AND o.phone <> ''") as $o) {
            $rows[] = ['p' => (string) $o['p'], 'name' => (string) $o['ship_name'], 'email' => (string) $o['email'], 'city' => (string) $o['ship_city'],
                'state' => (string) $o['ship_state'], 'pin' => (string) $o['ship_pincode'], 'total' => (float) $o['total'], 'at' => (string) $o['placed_at'],
                'cod' => $o['payment_method'] === 'cod' || $o['pay_mode'] === 'cod', 'cancelled' => $o['fulfillment_status'] === 'cancelled',
                'rto' => $o['fulfillment_status'] === 'rto', 'refunded' => in_array($o['payment_status'], ['refunded', 'voided'], true), 'src' => (string) $o['source']];
        }
        ShopifyHistory::ensure();
        foreach (Database::all('SELECT * FROM shopify_hist_people') as $h) {         // old Shopify orders, added up per mobile
            $people[(string) $h['phone']] = ['phone' => (string) $h['phone'], 'name' => (string) $h['name'], 'email' => (string) $h['email'], 'city' => (string) $h['city'],
                'state' => (string) $h['state'], 'pin' => (string) $h['pin'], 'orders' => (int) $h['orders'], 'spent' => (float) $h['spent'],
                'first' => (string) ($h['first_at'] ?? ''), 'last' => (string) ($h['last_at'] ?? ''), 'cod' => (int) $h['cod'], 'prepaid' => (int) $h['prepaid'],
                'rto' => (int) $h['rto'], 'cancelled' => (int) $h['cancelled'], 'channels' => ['shopify' => true], 'ab' => '', 'ab_at' => '', 'ab_total' => 0, 'viewed' => []];
        }
        usort($rows, static fn($a, $b) => strcmp($a['at'], $b['at']));
        foreach ($rows as $o) {
            $p = $o['p'];
            if (!preg_match('/^\d{10}$/', $p)) {
                continue;
            }
            $x = $people[$p] ?? ['phone' => $p, 'name' => '', 'email' => '', 'city' => '', 'state' => '', 'pin' => '', 'orders' => 0, 'spent' => 0.0,
                'first' => '', 'last' => '', 'cod' => 0, 'prepaid' => 0, 'rto' => 0, 'cancelled' => 0, 'channels' => [], 'ab' => '', 'ab_at' => '', 'ab_total' => 0, 'viewed' => []];
            if (!$o['cancelled']) {
                $x['orders']++;
                if (!$o['rto'] && !$o['refunded']) {
                    $x['spent'] += $o['total'];
                }
                if ($o['cod']) {
                    $x['cod']++;
                } else {
                    $x['prepaid']++;
                }
                $x['first'] = $x['first'] === '' || $o['at'] < $x['first'] ? $o['at'] : $x['first'];
                $x['last'] = $o['at'] > $x['last'] ? $o['at'] : $x['last'];
            } else {
                $x['cancelled']++;
            }
            if ($o['rto']) {
                $x['rto']++;
            }
            foreach (['name', 'email', 'city', 'state', 'pin'] as $k) {
                if (trim($o[$k]) !== '') {
                    $x[$k] = trim($o[$k]);                       // the newest order wins
                }
            }
            $x['channels'][$o['src']] = true;
            $people[$p] = $x;
        }

        // 2. abandoned checkouts (in the last N days, and no order after it)
        $abDays = $f['abandoned_days'] ?: 30;
        $since = date('Y-m-d H:i:s', $now - $abDays * 86400);
        $blank = static fn(string $p) => ['phone' => $p, 'name' => '', 'email' => '', 'city' => '', 'state' => '', 'pin' => '', 'orders' => 0, 'spent' => 0.0,
            'first' => '', 'last' => '', 'cod' => 0, 'prepaid' => 0, 'rto' => 0, 'cancelled' => 0, 'channels' => [], 'ab' => '', 'ab_at' => '', 'ab_total' => 0, 'viewed' => []];
        $ab = static function (string $p, string $kind, string $at, int $total, string $name, string $city) use (&$people, $blank): void {
            if (!preg_match('/^[6-9]\d{9}$/', $p)) {
                return;
            }
            $x = $people[$p] ?? $blank($p);
            if ($x['last'] !== '' && $x['last'] >= $at) {
                return;                                          // ordered after it: not abandoned
            }
            if ($x['ab_at'] === '' || $at > $x['ab_at']) {
                $x['ab'] = $kind;
                $x['ab_at'] = $at;
                $x['ab_total'] = $total;
            }
            $x['name'] = $x['name'] ?: $name;
            $x['city'] = $x['city'] ?: $city;
            $people[$p] = $x;
        };
        foreach (Database::all("SELECT phone, name, status, total, snapshot, created_at FROM checkout_attempts
                WHERE created_at >= ? AND created_at < NOW() - INTERVAL 20 MINUTE AND status IN ('awaiting_payment', 'abandoned', 'failed') AND phone IS NOT NULL", [$since]) as $a) {
            $snap = json_decode((string) $a['snapshot'], true) ?: [];
            $ab(Orders::phone10((string) $a['phone']), $a['status'] === 'failed' ? 'failed' : 'left', (string) $a['created_at'], (int) $a['total'], (string) $a['name'], (string) ($snap['address']['city'] ?? ''));
        }
        foreach (Database::all('SELECT phone, total, updated_at FROM checkout_leads WHERE updated_at >= ? AND updated_at < NOW() - INTERVAL 20 MINUTE', [$since]) as $l) {
            $p = (string) $l['phone'];
            $x = $people[$p] ?? null;
            if ($x && $x['ab'] !== '' && in_array($x['ab'], ['failed', 'left'], true) && $x['ab_at'] >= (string) $l['updated_at']) {
                continue;
            }
            $ab($p, 'otp', (string) $l['updated_at'], (int) $l['total'], '', '');
        }

        // 3. product views of people whose browser is linked to their number
        $vDays = $f['viewed_days'] ?: 30;
        if ($f['viewed']) {
            $handles = array_column(Database::all('SELECT id, handle FROM products WHERE id IN (' . implode(',', $f['viewed']) . ')'), 'handle', 'id');
            $paths = array_map(static fn($h) => '/products/' . $h, $handles);
            if ($paths) {
                $in = implode(',', array_fill(0, count($paths), '?'));
                $rows = Database::all("SELECT DISTINCT vp.phone, e.path FROM visitor_phones vp JOIN analytics_events e ON e.visitor = vp.visitor AND e.day >= ?
                    WHERE e.event IN ('view', 'atc') AND e.path IN ($in)", array_merge([date('Y-m-d', $now - $vDays * 86400)], array_values($paths)));
                $byPath = array_flip($paths);
                foreach ($rows as $r) {
                    $p = (string) $r['phone'];
                    $x = $people[$p] ?? $blank($p);
                    $x['viewed'][(int) ($byPath[$r['path']] ?? 0)] = true;
                    $people[$p] = $x;
                }
            }
        }

        // 4. who bought a product / a size (and, for "looked at but did not buy", who bought the looked-at products)
        $buyers = static function (array $ids, string $size) use ($p10): array {
            $where = ["o.is_draft = 0", "o.fulfillment_status <> 'cancelled'"];
            $args = [];
            if ($ids) {
                $where[] = 'i.product_id IN (' . implode(',', $ids) . ')';
            }
            if ($size !== '') {
                $where[] = "REPLACE(LOWER(CONCAT(COALESCE(i.variant_title, ''), ' ', i.title)), ' ', '') LIKE ?";
                $args[] = '%' . $size . '%';
            }
            $set = [];
            foreach (Database::all("SELECT DISTINCT $p10 AS p, i.product_id FROM order_items i JOIN orders o ON o.id = i.order_id WHERE " . implode(' AND ', $where), $args) as $r) {
                $set[(string) $r['p']][(int) $r['product_id']] = true;
            }
            // old Shopify orders
            $hw = ["h.phone <> ''", 'h.cancelled = 0'];
            if ($ids) {
                $hw[] = 'i.product_id IN (' . implode(',', $ids) . ')';
            }
            if ($size !== '') {
                $hw[] = "REPLACE(LOWER(CONCAT(i.variant_title, ' ', i.title)), ' ', '') LIKE ?";
            }
            foreach (Database::all('SELECT DISTINCT h.phone AS p, i.product_id FROM shopify_hist_items i JOIN shopify_hist_orders h ON h.id = i.order_id WHERE ' . implode(' AND ', $hw), $args) as $r) {
                $set[(string) $r['p']][(int) $r['product_id']] = true;
            }
            return $set;
        };
        $boughtSet = $f['bought'] || $f['size'] !== '' ? $buyers($f['bought'], $f['size']) : null;
        $viewBought = $f['viewed'] && $f['viewed_not_bought'] ? $buyers($f['viewed'], '') : null;

        // 5. filter
        $out = [];
        $lastCut = $f['last_days'] !== null ? date('Y-m-d H:i:s', $now - $f['last_days'] * 86400) : null;
        $lc = static fn(string $s) => mb_strtolower(trim($s));
        foreach ($people as $p => $x) {
            if ($f['orders_min'] !== null && $x['orders'] < $f['orders_min']) { continue; }
            if ($f['orders_max'] !== null && $x['orders'] > $f['orders_max']) { continue; }
            if ($f['spent_min'] !== null && $x['spent'] < $f['spent_min']) { continue; }
            if ($f['spent_max'] !== null && $x['spent'] > $f['spent_max']) { continue; }
            if ($f['last'] !== '' && $lastCut !== null) {
                if ($f['last'] === 'within' && ($x['last'] === '' || $x['last'] < $lastCut)) { continue; }
                if ($f['last'] === 'not_within' && ($x['last'] === '' || $x['last'] >= $lastCut)) { continue; }
            }
            if ($boughtSet !== null && empty($boughtSet[$p])) { continue; }
            if ($f['viewed']) {
                if (!$x['viewed']) { continue; }
                if ($viewBought !== null && array_intersect_key($x['viewed'], $viewBought[$p] ?? [])) { continue; }   // bought what they looked at
            }
            if ($f['abandoned'] === 'none' && $x['ab'] !== '') { continue; }
            if (in_array($f['abandoned'], ['failed', 'left', 'otp'], true) && $x['ab'] !== $f['abandoned']) { continue; }
            if ($f['abandoned'] === 'any' && $x['ab'] === '') { continue; }
            if ($f['pay'] === 'cod' && $x['cod'] === 0) { continue; }
            if ($f['pay'] === 'prepaid' && $x['prepaid'] === 0) { continue; }
            if ($f['rto'] === 'exclude' && $x['rto'] > 0) { continue; }
            if ($f['rto'] === 'only' && $x['rto'] === 0) { continue; }
            if ($f['city'] !== '' && !str_contains($lc($x['city']), $lc($f['city']))) { continue; }
            if ($f['state'] !== '' && !str_contains($lc($x['state']), $lc($f['state']))) { continue; }
            if ($f['channel'] && !array_intersect($f['channel'], array_keys($x['channels']))) { continue; }
            $out[] = $x;
        }
        usort($out, static fn($a, $b) => [$b['spent'], $b['last'], $b['ab_at']] <=> [$a['spent'], $a['last'], $a['ab_at']]);
        return $out;
    }

    /** One person as the page / export shows them. */
    public static function row(array $x, array $titles = []): array
    {
        $ab = ['failed' => 'Payment failed', 'left' => 'Left at payment', 'otp' => 'Verified number, no order'][$x['ab']] ?? '';
        return [
            'phone' => $x['phone'], 'name' => $x['name'], 'email' => $x['email'], 'city' => $x['city'], 'state' => $x['state'], 'pin' => $x['pin'],
            'orders' => $x['orders'], 'spent' => round($x['spent'], 2), 'first' => substr($x['first'], 0, 10), 'last' => substr($x['last'], 0, 10),
            'cod' => $x['cod'], 'prepaid' => $x['prepaid'], 'rto' => $x['rto'],
            'channels' => implode(', ', array_map(static fn($c) => self::CHANNELS[$c] ?? $c, array_keys($x['channels']))),
            'abandoned' => $ab, 'abandoned_at' => substr($x['ab_at'], 0, 16), 'abandoned_total' => (int) round($x['ab_total'] / 100),      // checkouts keep paise
            'viewed' => implode(', ', array_filter(array_map(static fn($id) => $titles[$id] ?? '', array_keys($x['viewed'])))),
        ];
    }
}
