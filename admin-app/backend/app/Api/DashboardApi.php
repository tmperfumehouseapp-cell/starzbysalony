<?php
/**
 * Home (dashboard): everything at a glance for the owner.
 *   stats  : sales today / yesterday / 7 days, orders that need work, stock, website traffic, recent orders,
 *            server health (load, memory, disk, database), catalogue counts.
 *   search : one box that finds products, collections, orders, customers and admin pages, and understands
 *            simple phrases like "today orders", "unpaid", "out of stock".
 * Every part is wrapped so one missing table never breaks the page. Owner only (see Core/Access).
 */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;

final class DashboardApi
{
    public function stats(array $in): array
    {
        $count = static function (string $sql, array $args = []): int {
            try {
                return (int) Database::value($sql, $args);
            } catch (\Throwable) {
                return 0;
            }
        };
        $products = $count('SELECT COUNT(*) FROM products');
        $out = [
            'products'    => $products,
            'activeProducts' => $count("SELECT COUNT(*) FROM products WHERE status = 'active'"),
            'collections' => $count('SELECT COUNT(*) FROM collections'),
            'orders'      => $count('SELECT COUNT(*) FROM orders WHERE is_draft = 0 AND ' . \App\Services\Orders::realSql('orders')),
            'customers'   => $count('SELECT COUNT(*) FROM customers'),
            'hasStore'    => $products > 0,
        ];
        $out['sales'] = self::part(fn() => self::sales());
        $out['attention'] = self::part(fn() => self::attention($count));
        $out['traffic'] = self::part(fn() => self::trafficFast());
        $out['recent'] = self::part(fn() => self::recent());
        $out['server'] = self::part(fn() => self::server());
        return $out;
    }

    /** One part of the page: on any error, null (that card shows "not available") instead of breaking the whole page. */
    private static function part(callable $f): mixed
    {
        try {
            return $f();
        } catch (\Throwable $e) {
            app_log('dashboard: ' . $e->getMessage());
            return null;
        }
    }

    // ------------------------------------------------------------------ sales

    private static function sales(): array
    {
        \App\Services\PayLinks::ensure();
        $ok = "is_draft = 0 AND fulfillment_status <> 'cancelled' AND placed_at IS NOT NULL AND " . \App\Services\Orders::realSql('orders');
        // per day: orders, sales, money received, and COD still to collect (open orders only)
        $rows = Database::all("SELECT DATE(placed_at) d, COUNT(*) n, SUM(total) s, SUM(amount_paid) p,
                SUM(CASE WHEN fulfillment_status <> 'rto' AND payment_status NOT IN ('paid', 'refunded', 'partially_refunded', 'voided') THEN GREATEST(total - amount_paid, 0) ELSE 0 END) c
            FROM orders WHERE $ok AND placed_at >= ? GROUP BY DATE(placed_at)",
            [date('Y-m-d', strtotime('-59 days'))]);
        $by = [];
        foreach ($rows as $r) {
            $by[(string) $r['d']] = ['orders' => (int) $r['n'], 'sales' => round((float) $r['s'], 2), 'paid' => round((float) $r['p'], 2), 'collect' => round((float) $r['c'], 2)];
        }
        $zero = ['orders' => 0, 'sales' => 0.0, 'paid' => 0.0, 'collect' => 0.0];
        $series = static function (int $n) use ($by, $zero): array {
            $out = [];
            for ($i = $n - 1; $i >= 0; $i--) {
                $d = date('Y-m-d', strtotime("-$i days"));
                $out[] = ['day' => $d] + ($by[$d] ?? $zero);
            }
            return $out;
        };
        $days = $series(14);
        $sum = static function (int $from, int $to) use ($by): array {
            $t = ['orders' => 0, 'sales' => 0.0, 'paid' => 0.0, 'collect' => 0.0];
            for ($i = $from; $i <= $to; $i++) {
                $d = date('Y-m-d', strtotime("-$i days"));
                foreach ($t as $k => $_) {
                    $t[$k] += $by[$d][$k] ?? 0;
                }
            }
            return ['orders' => (int) $t['orders'], 'sales' => round($t['sales'], 2), 'paid' => round($t['paid'], 2), 'collect' => round($t['collect'], 2)];
        };
        $sources = Database::all("SELECT COALESCE(NULLIF(source, ''), 'web') src, COUNT(*) n, SUM(total) s FROM orders WHERE $ok AND placed_at >= ? GROUP BY src ORDER BY s DESC",
            [date('Y-m-d', strtotime('-6 days'))]);
        $methods = Database::all("SELECT payment_method m, COUNT(*) n FROM orders WHERE $ok AND placed_at >= ? GROUP BY payment_method", [date('Y-m-d', strtotime('-6 days'))]);
        return [
            'today' => $sum(0, 0), 'yesterday' => $sum(1, 1), 'week' => $sum(0, 6), 'lastWeek' => $sum(7, 13), 'month' => $sum(0, 29),
            // the Home period switch: each period with the one before it (for "▲ 12% vs ...")
            'periods' => [
                'today' => ['now' => $sum(0, 0), 'before' => $sum(1, 1)],
                'yesterday' => ['now' => $sum(1, 1), 'before' => $sum(2, 2)],
                '7d' => ['now' => $sum(0, 6), 'before' => $sum(7, 13)],
                '30d' => ['now' => $sum(0, 29), 'before' => $sum(30, 59)],
            ],
            'days' => $days, 'days30' => $series(30),
            'sources' => array_map(static fn($r) => ['source' => (string) $r['src'], 'orders' => (int) $r['n'], 'sales' => round((float) $r['s'], 2)], $sources),
            'methods' => array_map(static fn($r) => ['method' => (string) $r['m'], 'orders' => (int) $r['n']], $methods),
        ];
    }

    // ------------------------------------------------------------------ what needs work

    private static function paywatch(): array
    {
        try {
            return \App\Services\PaymentWatch::recent();
        } catch (\Throwable) {
            return [];
        }
    }

    private static function attention(callable $count): array
    {
        \App\Services\PayLinks::ensure();
        $placed = "is_draft = 0 AND fulfillment_status <> 'cancelled' AND " . \App\Services\Orders::realSql('orders');
        $list = [
            ['key' => 'unfulfilled', 'label' => 'Orders to pack and ship', 'n' => $count("SELECT COUNT(*) FROM orders WHERE $placed AND fulfillment_status = 'unfulfilled'"), 'href' => 'orders/index.html?fulfillment=unfulfilled', 'tone' => 'warn'],
            ['key' => 'unpaid', 'label' => 'Orders waiting for payment', 'n' => $count("SELECT COUNT(*) FROM orders WHERE $placed AND payment_status IN ('pending', 'partially_paid')"), 'href' => 'orders/index.html?payment=pending,partially_paid', 'tone' => 'warn'],
            ['key' => 'links', 'label' => 'Payment links not paid yet', 'n' => $count("SELECT COUNT(*) FROM orders WHERE is_draft = 0 AND fulfillment_status <> 'cancelled' AND NOT (" . \App\Services\Orders::realSql('orders') . ')'), 'href' => 'orders/index.html?tab=awaiting', 'tone' => 'info'],
            ['key' => 'shipped', 'label' => 'On the way to customers', 'n' => $count("SELECT COUNT(*) FROM orders WHERE $placed AND fulfillment_status = 'shipped'"), 'href' => 'orders/index.html?fulfillment=shipped', 'tone' => 'info'],
            ['key' => 'rto', 'label' => 'Returned to origin (RTO)', 'n' => $count("SELECT COUNT(*) FROM orders WHERE is_draft = 0 AND fulfillment_status = 'rto' AND updated_at >= ?", [date('Y-m-d', strtotime('-30 days'))]), 'href' => 'orders/index.html?fulfillment=rto', 'tone' => 'bad'],
            ['key' => 'drafts', 'label' => 'Draft orders not finished', 'n' => $count('SELECT COUNT(*) FROM orders WHERE is_draft = 1'), 'href' => 'orders/index.html?tab=drafts', 'tone' => 'info'],
            ['key' => 'out', 'label' => 'Products out of stock', 'n' => $count("SELECT COUNT(DISTINCT p.id) FROM products p JOIN product_variants v ON v.product_id = p.id WHERE p.status = 'active' AND v.track_inventory = 1 AND v.inventory_qty <= 0"), 'href' => 'products/index.html?stock=out', 'tone' => 'bad'],
            ['key' => 'low', 'label' => 'Products low in stock (1 to 10)', 'n' => $count("SELECT COUNT(DISTINCT p.id) FROM products p JOIN product_variants v ON v.product_id = p.id WHERE p.status = 'active' AND v.track_inventory = 1 AND v.inventory_qty BETWEEN 1 AND 10"), 'href' => 'products/index.html?stock=low', 'tone' => 'warn'],
            // the payment safety net (Services/PaymentWatch.php): payments paid at the gateway that the page never confirmed
            ['key' => 'paywatch', 'label' => 'Payments caught by the automatic check', 'n' => count($pw = self::paywatch()), 'href' => 'orders/index.html?q=' . rawurlencode((string) ($pw[0]['order'] ?? '')), 'tone' => 'bad',
                'note' => implode(', ', array_map(static fn($x) => $x['order'] . ' ' . \App\Services\Orders::inr((float) $x['amount']) . (!empty($x['second']) ? ' (paid twice: refund)' : ''), array_slice($pw, 0, 3)))],
            ['key' => 'devices', 'label' => 'Devices waiting for your approval', 'n' => $count("SELECT COUNT(*) FROM admin_devices WHERE status = 'pending'"), 'href' => 'settings/devices.html', 'tone' => 'bad'],
        ];
        return array_values(array_filter($list, static fn($a) => $a['n'] > 0 || in_array($a['key'], ['unfulfilled', 'unpaid'], true)));
    }

    // ------------------------------------------------------------------ website visitors

    /**
     * Counting 100,000+ visit rows took ~1 s on every Home open (28 Nov 2026). The last answer is kept: up to a minute old it
     * is shown as it is; older, it is still shown at once and counted again AFTER the page has its answer (the next open
     * gets the new numbers). Only the very first open (nothing kept yet) waits for the count.
     */
    private static function trafficFast(): array
    {
        $key = 'dash.traffic.v2';
        $kept = \App\Core\Cache::get($key);
        $fresh = static function () use ($key): array {
            $d = self::traffic();
            \App\Core\Cache::put($key, ['at' => time(), 'data' => $d], 86400);
            return $d;
        };
        if (!is_array($kept) || !isset($kept['data'])) {
            return $fresh();
        }
        if (time() - (int) $kept['at'] > 60) {
            register_shutdown_function(static function () use ($fresh): void {
                if (function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') {
                    @fastcgi_finish_request();
                }
                try {
                    $fresh();
                } catch (\Throwable $e) {
                    app_log('dashboard traffic refresh: ' . $e->getMessage());
                }
            });
        }
        return $kept['data'];
    }

    private static function traffic(): array
    {
        \App\Services\Analytics::ensure();
        $today = date('Y-m-d');
        $y = date('Y-m-d', strtotime('-1 day'));
        $t = static fn(string $d): array => Database::one("SELECT COUNT(DISTINCT visitor) v, SUM(event = 'view') pv, SUM(event = 'wa') wa FROM analytics_events WHERE day = ?", [$d]) ?? [];
        $a = $t($today);
        $b = $t($y);
        $live = (int) Database::value("SELECT COUNT(DISTINCT visitor) FROM analytics_events WHERE at >= ?", [date('Y-m-d H:i:s', time() - 300)]);
        $from = date('Y-m-d', strtotime('-6 days'));
        return [
            'today' => ['visitors' => (int) ($a['v'] ?? 0), 'views' => (int) ($a['pv'] ?? 0), 'wa' => (int) ($a['wa'] ?? 0)],
            'yesterday' => ['visitors' => (int) ($b['v'] ?? 0), 'views' => (int) ($b['pv'] ?? 0), 'wa' => (int) ($b['wa'] ?? 0)],
            'live' => $live,
            'sources' => array_map(static fn($r) => ['source' => (string) $r['source'], 'sessions' => (int) $r['c']],
                Database::all("SELECT source, COUNT(*) c FROM analytics_events WHERE day >= ? AND new_session = 1 GROUP BY source ORDER BY c DESC LIMIT 6", [$from])),
            'devices' => array_map(static fn($r) => ['device' => (string) $r['device'], 'visitors' => (int) $r['c']],
                Database::all("SELECT device, COUNT(DISTINCT visitor) c FROM analytics_events WHERE day >= ? GROUP BY device ORDER BY c DESC", [$from])),
            'pages' => array_map(static fn($r) => ['path' => (string) $r['path'], 'views' => (int) $r['c']],
                Database::all("SELECT path, COUNT(*) c FROM analytics_events WHERE day >= ? AND event = 'view' GROUP BY path ORDER BY c DESC LIMIT 5", [$from])),
            'days' => array_map(static fn($r) => ['day' => (string) $r['day'], 'visitors' => (int) $r['v'], 'wa' => (int) $r['wa']],
                Database::all("SELECT day, COUNT(DISTINCT visitor) v, SUM(event = 'wa') wa FROM analytics_events WHERE day >= ? GROUP BY day ORDER BY day", [date('Y-m-d', strtotime('-13 days'))])),
        ];
    }

    private static function recent(): array
    {
        $rows = Database::all('SELECT id, order_number, ship_name, total, amount_paid, pay_mode, payment_method, payment_status, fulfillment_status, source, placed_at FROM orders WHERE is_draft = 0 AND ' . \App\Services\Orders::realSql('orders') . ' ORDER BY placed_at DESC, id DESC LIMIT 6');
        $ids = array_map(static fn($r) => (int) $r['id'], $rows);
        $items = $img = [];
        if ($ids) {
            $in = implode(',', $ids);       // integers only
            foreach (Database::all("SELECT order_id, SUM(quantity) q, MIN(id) first FROM order_items WHERE order_id IN ($in) GROUP BY order_id") as $r) {
                $items[(int) $r['order_id']] = (int) $r['q'];
            }
            // the first product's first photo (the order list shows it instead of initials)
            foreach (Database::all("SELECT i.order_id, (SELECT COALESCE(NULLIF(pi.src_local, ''), pi.src_original) FROM product_images pi WHERE pi.product_id = i.product_id ORDER BY pi.position, pi.id LIMIT 1) src
                    FROM order_items i WHERE i.id IN (SELECT MIN(id) FROM order_items WHERE order_id IN ($in) GROUP BY order_id)") as $r) {
                $img[(int) $r['order_id']] = (string) ($r['src'] ?? '');
            }
        }
        return array_map(static fn($r) => [
            'id' => (int) $r['id'], 'number' => (string) $r['order_number'], 'name' => (string) ($r['ship_name'] ?? ''), 'total' => round((float) $r['total'], 2),
            'paid' => round((float) $r['amount_paid'], 2), 'mode' => (string) ($r['pay_mode'] ?: $r['payment_method']),
            'payment' => (string) $r['payment_status'], 'fulfillment' => (string) $r['fulfillment_status'], 'source' => (string) ($r['source'] ?? ''), 'at' => (string) $r['placed_at'],
            'items' => $items[(int) $r['id']] ?? 0, 'img' => $img[(int) $r['id']] ?? '',
        ], $rows);
    }

    // ------------------------------------------------------------------ server health

    private static function server(): array
    {
        $t0 = microtime(true);
        Database::value('SELECT 1');
        $dbMs = round((microtime(true) - $t0) * 1000, 1);

        $cpus = 0;
        $info = @file_get_contents('/proc/cpuinfo');
        if (is_string($info)) {
            $cpus = substr_count($info, "\nprocessor") + (str_starts_with($info, 'processor') ? 1 : 0);
        }
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;

        $mem = null;
        $mi = @file_get_contents('/proc/meminfo');
        if (is_string($mi) && preg_match('/MemTotal:\s+(\d+)/', $mi, $a) && preg_match('/MemAvailable:\s+(\d+)/', $mi, $b)) {
            $mem = ['total' => round((int) $a[1] / 1048576, 1), 'used' => round(((int) $a[1] - (int) $b[1]) / 1048576, 1)];
        }
        $up = @file_get_contents('/proc/uptime');
        $root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 3);
        $dt = @disk_total_space($root);
        $df = @disk_free_space($root);

        $dbMb = null;
        try {
            $dbMb = round((float) Database::value('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()') / 1048576, 1);
        } catch (\Throwable) {
        }
        // problems written to the app log today (last part of the file only)
        $errors = 0;
        $log = (defined('STORAGE_PATH') ? STORAGE_PATH : $root . '/backend/storage') . '/logs/app.log';
        if (is_file($log)) {
            $size = (int) @filesize($log);
            $fh = @fopen($log, 'rb');
            if ($fh) {
                @fseek($fh, max(0, $size - 400000));
                $tail = (string) @stream_get_contents($fh);
                fclose($fh);
                $errors = preg_match_all('/^\[' . preg_quote(date('Y-m-d'), '/') . '[^\]]*\][^\n]*(Exception|Error|error|failed|Failed)/m', $tail);
            }
        }
        return [
            'load' => is_array($load) ? array_map(static fn($x) => round((float) $x, 2), array_slice($load, 0, 3)) : null,
            'cpus' => $cpus ?: null,
            'memory' => $mem,
            'disk' => $dt && $df !== false ? ['total' => round($dt / 1073741824, 1), 'used' => round(($dt - $df) / 1073741824, 1)] : null,
            'uptimeDays' => is_string($up) ? round((float) $up / 86400, 1) : null,
            'dbMs' => $dbMs, 'dbMb' => $dbMb, 'php' => PHP_VERSION, 'errorsToday' => $errors,
            'time' => date('Y-m-d H:i:s'),
        ];
    }

    // ------------------------------------------------------------------ search

    /** Words people type, and where they go (simple, no AI service: it understands these phrases and numbers). */
    private const PHRASES = [
        ['/\b(today|aaj)\b.*\border|\borders?\b.*\b(today|aaj)\b/i', "Today's orders", 'orders/index.html?date=today'],
        ['/\byesterday\b.*\border|\borders?\b.*\byesterday\b/i', "Yesterday's orders", 'orders/index.html?date=yesterday'],
        ['/\b(unpaid|pending pay|not paid|payment pending|cod pending)\b/i', 'Orders waiting for payment', 'orders/index.html?payment=pending'],
        ['/\b(unfulfill|to ship|not shipped|to pack|pack|pending order)/i', 'Orders to pack and ship', 'orders/index.html?fulfillment=unfulfilled'],
        ['/\b(shipped|on the way|in transit)\b/i', 'Orders on the way', 'orders/index.html?fulfillment=shipped'],
        ['/\b(rto|return)/i', 'Returned orders (RTO)', 'orders/index.html?fulfillment=rto'],
        ['/\bdraft/i', 'Draft orders', 'orders/index.html?tab=drafts'],
        ['/\bout of stock\b|\bno stock\b|\bsold out\b/i', 'Products out of stock', 'products/index.html?stock=out'],
        ['/\blow stock\b|\bstock low\b/i', 'Products low in stock', 'products/index.html?stock=low'],
        ['/\b(new order|create order|add order)\b/i', 'Create a new order', 'orders/create.html'],
        ['/\b(sales|revenue|report|analytics|traffic|visitor)/i', 'Analytics: visitors and WhatsApp clicks', 'analytics/index.html'],
    ];

    /** Admin pages by the words people use for them. */
    private const PAGES = [
        ['Orders', 'orders/index.html', 'orders sales cod prepaid'],
        ['Create order', 'orders/create.html', 'new order create order manual'],
        ['Products', 'products/index.html', 'products perfume catalogue'],
        ['Collections', 'collections/index.html', 'collections category'],
        ['Bundle deals & offer messages', 'discounts/bundles.html', 'bundle combo deal offer whatsapp message festival diwali'],
        ['Offer pages', 'discounts/offer-pages.html', 'offer page build your box gift box navratri diwali'],
        ['Menu circles', 'online-store/menu-circles.html', 'menu circles stories round pictures'],
        ['Cart drawer', 'online-store/cart-builder.html', 'cart drawer upsell'],
        ['Payments & checkout', 'orders/checkout-settings.html', 'payment phonepe cashfree checkout cod gateway'],
        ['Shiprocket', 'settings/shiprocket.html', 'shiprocket courier shipping box awb'],
        ['Taxes (GST)', 'settings/taxes.html', 'gst tax hsn'],
        ['Invoices', 'settings/invoices.html', 'invoice bill'],
        ['Team', 'team/index.html', 'team staff salesperson access'],
        ['Devices', 'settings/devices.html', 'devices approve login phone backup codes'],
        ['Activity log', 'settings/activity.html', 'activity log history who changed'],
        ['API keys', 'settings/api-keys.html', 'api key hrms integration'],
        ['Analytics', 'analytics/index.html', 'analytics traffic visitors whatsapp clicks sources'],
        ['Import from Shopify', 'import/index.html', 'import shopify sync'],
        ['Themes', 'online-store/themes.html', 'theme design'],
        ['Speed', 'online-store/speed.html', 'speed cache fast'],
    ];

    public function search(array $in): array
    {
        $q = trim(mb_substr((string) ($in['q'] ?? ''), 0, 80));
        if ($q === '') {
            return ['q' => '', 'groups' => []];
        }
        $groups = [];
        $low = mb_strtolower($q);

        $go = [];
        foreach (self::PHRASES as [$re, $label, $href]) {
            if (preg_match($re, $q)) {
                $go[] = ['title' => $label, 'sub' => 'Open the list', 'href' => $href];
            }
        }
        foreach (self::PAGES as [$label, $href, $words]) {
            if (str_contains(mb_strtolower($label), $low) || str_contains($words, $low) || (mb_strlen($low) >= 3 && preg_match('/\b' . preg_quote($low, '/') . '/i', $words))) {
                $go[] = ['title' => $label, 'sub' => 'Admin page', 'href' => $href];
            }
        }
        if ($go) {
            $groups[] = ['type' => 'go', 'label' => 'Go to', 'items' => array_slice($go, 0, 5)];
        }

        $words = array_values(array_filter(preg_split('/\s+/u', $low) ?: [], static fn($w) => $w !== '' && mb_strlen($w) >= 2));
        $like = static fn(string $w): string => '%' . addcslashes($w, '%_\\') . '%';
        $digits = preg_replace('/\D/', '', $q);

        // orders: order number, phone, name
        try {
            $w = 'is_draft = 0 AND (order_number LIKE ? OR ship_name LIKE ?' . (strlen($digits) >= 4 ? ' OR phone LIKE ?' : '') . ')';
            $args = [$like(ltrim($q, '#')), $like($q)];
            if (strlen($digits) >= 4) {
                $args[] = '%' . $digits . '%';
            }
            $rows = Database::all("SELECT id, order_number, ship_name, total, payment_status, fulfillment_status, placed_at FROM orders WHERE $w ORDER BY id DESC LIMIT 5", $args);
            if ($rows) {
                $groups[] = ['type' => 'orders', 'label' => 'Orders', 'items' => array_map(static fn($r) => [
                    'title' => $r['order_number'] . ($r['ship_name'] ? ' · ' . $r['ship_name'] : ''),
                    'sub' => '₹' . number_format((float) $r['total'], 0) . ' · ' . $r['payment_status'] . ' · ' . $r['fulfillment_status'] . ' · ' . substr((string) $r['placed_at'], 0, 10),
                    'href' => 'orders/view.html?id=' . $r['id']], $rows)];
            }
        } catch (\Throwable) {
        }

        // products: every word must be in the name, brand, type, tags or SKU
        if ($words) {
            try {
                $w = [];
                $args = [];
                foreach (array_slice($words, 0, 5) as $word) {
                    $w[] = '(p.title LIKE ? OR p.search_text LIKE ? OR p.handle LIKE ? OR EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND (v.sku LIKE ? OR v.option1 LIKE ?)))';
                    array_push($args, $like($word), $like($word), $like($word), $like($word), $like($word));
                }
                $rows = Database::all('SELECT p.id, p.title, p.status, p.price_min, p.price_max, p.featured_image,
                        (SELECT SUM(CASE WHEN v.track_inventory = 1 THEN v.inventory_qty END) FROM product_variants v WHERE v.product_id = p.id) stock
                    FROM products p WHERE ' . implode(' AND ', $w) . " ORDER BY (p.status = 'active') DESC, p.units_sold DESC, p.id DESC LIMIT 6", $args);
                if ($rows) {
                    $groups[] = ['type' => 'products', 'label' => 'Products', 'items' => array_map(static fn($r) => [
                        'title' => preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', (string) $r['title']),
                        'sub' => '₹' . number_format((float) $r['price_min'], 0) . ((float) $r['price_max'] > (float) $r['price_min'] ? ' – ₹' . number_format((float) $r['price_max'], 0) : '')
                            . ' · ' . $r['status'] . ($r['stock'] !== null ? ' · ' . (int) $r['stock'] . ' in stock' : ''),
                        'img' => self::thumb($r['featured_image']),
                        'href' => 'products/edit.html?id=' . $r['id']], $rows)];
                }
            } catch (\Throwable) {
            }
            // collections
            try {
                $w = [];
                $args = [];
                foreach (array_slice($words, 0, 5) as $word) {
                    $w[] = '(c.title LIKE ? OR c.handle LIKE ?)';
                    array_push($args, $like($word), $like($word));
                }
                $rows = Database::all('SELECT c.id, c.title, c.handle, (SELECT COUNT(*) FROM collection_products cp WHERE cp.collection_id = c.id) n FROM collections c WHERE ' . implode(' AND ', $w) . ' ORDER BY n DESC LIMIT 5', $args);
                if ($rows) {
                    $groups[] = ['type' => 'collections', 'label' => 'Collections', 'items' => array_map(static fn($r) => [
                        'title' => (string) $r['title'], 'sub' => (int) $r['n'] . ' products · /collections/' . $r['handle'], 'href' => 'collections/edit.html?id=' . $r['id']], $rows)];
                }
            } catch (\Throwable) {
            }
        }
        // customers: name, phone, email
        try {
            $w = '(first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR CONCAT(first_name, " ", last_name) LIKE ?' . (strlen($digits) >= 4 ? ' OR phone LIKE ?' : '') . ')';
            $args = [$like($q), $like($q), $like($q), $like($q)];
            if (strlen($digits) >= 4) {
                $args[] = '%' . $digits . '%';
            }
            $rows = Database::all("SELECT id, first_name, last_name, phone, orders_count, total_spent FROM customers WHERE $w ORDER BY total_spent DESC LIMIT 4", $args);
            if ($rows) {
                $groups[] = ['type' => 'customers', 'label' => 'Customers', 'items' => array_map(static fn($r) => [
                    'title' => trim($r['first_name'] . ' ' . $r['last_name']) ?: (string) $r['phone'],
                    'sub' => (string) $r['phone'] . ' · ' . (int) $r['orders_count'] . ' orders · ₹' . number_format((float) $r['total_spent'], 0),
                    'href' => 'orders/index.html?q=' . rawurlencode((string) ($r['phone'] ?: $r['first_name']))], $rows)];
            }
        } catch (\Throwable) {
        }
        return ['q' => $q, 'groups' => $groups];
    }

    private static function thumb(?string $src): ?string
    {
        if (!$src) {
            return null;
        }
        if (str_starts_with($src, '/uploads/')) {
            return '/cdn/img/' . substr($src, 9) . '?width=80';
        }
        return $src . (str_contains($src, '?') ? '&' : '?') . 'width=80';
    }
}
