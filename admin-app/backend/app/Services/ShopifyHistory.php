<?php
/**
 * Old Shopify orders, copied ONE way (read-only) for Customers > Segments only.
 *
 * They are kept in their own tables (shopify_hist_orders / shopify_hist_items): they never show in Orders, never go to
 * Shiprocket and never change sales numbers. Segments counts them together with the website's orders (channel "Shopify").
 *
 * The copy runs in small steps (the admin page calls step() again and again):
 *   new -> ask Shopify for a bulk export of all orders + their items
 *   wait -> Shopify prepares the file
 *   download -> save the file in storage
 *   import -> read 2,000 orders per step into the tables
 *   done
 * Running it again later updates everything (same Shopify order = same row).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class ShopifyHistory
{
    private const PER_STEP = 2000;
    private const QUERY = <<<'GQL'
{
  orders(sortKey: CREATED_AT) {
    edges {
      node {
        id
        name
        createdAt
        cancelledAt
        displayFinancialStatus
        displayFulfillmentStatus
        email
        phone
        tags
        sourceName
        paymentGatewayNames
        totalPriceSet { shopMoney { amount } }
        shippingAddress { name phone city province zip }
        billingAddress { name phone city province zip }
        lineItems {
          edges {
            node {
              id
              title
              variantTitle
              quantity
              originalUnitPriceSet { shopMoney { amount } }
              product { id }
            }
          }
        }
      }
    }
  }
}
GQL;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Orders::ensure();
        if (Orders::get('shist.schema', '') !== '1') {
            Database::execute("CREATE TABLE IF NOT EXISTS shopify_hist_orders (
                id BIGINT UNSIGNED NOT NULL,
                name VARCHAR(40) NOT NULL DEFAULT '',
                placed_at DATETIME NOT NULL,
                phone CHAR(10) NOT NULL DEFAULT '',
                cust_name VARCHAR(200) NOT NULL DEFAULT '',
                email VARCHAR(200) NOT NULL DEFAULT '',
                city VARCHAR(120) NOT NULL DEFAULT '',
                state VARCHAR(120) NOT NULL DEFAULT '',
                pin VARCHAR(12) NOT NULL DEFAULT '',
                total DECIMAL(12,2) NOT NULL DEFAULT 0,
                cod TINYINT(1) NOT NULL DEFAULT 0,
                cancelled TINYINT(1) NOT NULL DEFAULT 0,
                refunded TINYINT(1) NOT NULL DEFAULT 0,
                rto TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id), KEY idx_sh_phone (phone), KEY idx_sh_at (placed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Database::execute("CREATE TABLE IF NOT EXISTS shopify_hist_items (
                id BIGINT UNSIGNED NOT NULL,
                order_id BIGINT UNSIGNED NOT NULL,
                product_id BIGINT UNSIGNED NULL,
                title VARCHAR(300) NOT NULL DEFAULT '',
                variant_title VARCHAR(200) NOT NULL DEFAULT '',
                quantity INT NOT NULL DEFAULT 1,
                price DECIMAL(12,2) NOT NULL DEFAULT 0,
                PRIMARY KEY (id), KEY idx_shi_order (order_id), KEY idx_shi_product (product_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Orders::set('shist.schema', '1');
        }
        if (Orders::get('shist.schema2', '') !== '1') {
            // one row per mobile: the totals Segments needs, worked out once after each copy (72k orders are too many to add up on every filter change)
            Database::execute("CREATE TABLE IF NOT EXISTS shopify_hist_people (
                phone CHAR(10) NOT NULL,
                name VARCHAR(200) NOT NULL DEFAULT '',
                email VARCHAR(200) NOT NULL DEFAULT '',
                city VARCHAR(120) NOT NULL DEFAULT '',
                state VARCHAR(120) NOT NULL DEFAULT '',
                pin VARCHAR(12) NOT NULL DEFAULT '',
                orders INT NOT NULL DEFAULT 0,
                spent DECIMAL(14,2) NOT NULL DEFAULT 0,
                first_at DATETIME NULL,
                last_at DATETIME NULL,
                cod INT NOT NULL DEFAULT 0,
                prepaid INT NOT NULL DEFAULT 0,
                rto INT NOT NULL DEFAULT 0,
                cancelled INT NOT NULL DEFAULT 0,
                PRIMARY KEY (phone)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Orders::set('shist.schema2', '1');
        }
        self::$ready = true;
    }

    private static function file(): string
    {
        return STORAGE_PATH . '/cache/shopify-orders.jsonl';
    }

    private static function state(): array
    {
        return json_decode(Orders::get('shist.state', ''), true) ?: ['phase' => 'idle'];
    }

    private static function put(array $s): void
    {
        Orders::set('shist.state', (string) json_encode($s));
    }

    private static function configured(): bool
    {
        try {
            return (new ShopifyClient())->isConfigured();
        } catch (\Throwable) {
            return false;                                       // no "shopify" block in config.php
        }
    }

    /** What the page shows: phase, progress, and what is in the tables now. */
    public static function status(): array
    {
        self::ensure();
        $s = self::state();
        $c = Database::one('SELECT COUNT(*) n, COUNT(DISTINCT NULLIF(phone, \'\')) people, MIN(placed_at) first, MAX(placed_at) last FROM shopify_hist_orders') ?? [];
        return [
            'phase' => (string) ($s['phase'] ?? 'idle'), 'objects' => (int) ($s['objects'] ?? 0), 'done' => (int) ($s['done'] ?? 0),
            'error' => (string) ($s['error'] ?? ''), 'finished' => (string) ($s['finished'] ?? ''),
            'configured' => self::configured(),
            'orders' => (int) ($c['n'] ?? 0), 'people' => (int) ($c['people'] ?? 0),
            'first' => substr((string) ($c['first'] ?? ''), 0, 10), 'last' => substr((string) ($c['last'] ?? ''), 0, 10),
        ];
    }

    /** Start (or restart) the copy. */
    public static function start(): array
    {
        self::ensure();
        if (!self::configured()) {
            throw new ApiException('The Shopify read key is not set on the server.', 409);
        }
        $s = self::state();
        if (in_array($s['phase'] ?? '', ['wait', 'download', 'import'], true) && (int) ($s['at'] ?? 0) > time() - 900) {
            return self::status();                               // already running
        }
        self::put(['phase' => 'new', 'at' => time()]);
        return self::step();
    }

    /** One small step. Called again by the page until phase is done (or error). */
    public static function step(): array
    {
        self::ensure();
        @set_time_limit(120);
        $s = self::state();
        try {
            $api = new ShopifyClient();
            switch ($s['phase'] ?? 'idle') {
                case 'new':
                    $m = 'mutation($q:String!){ bulkOperationRunQuery(query:$q){ bulkOperation{ id status } userErrors{ message } } }';
                    $d = $api->graphql($m, ['q' => self::QUERY])['bulkOperationRunQuery'] ?? [];
                    if (!empty($d['userErrors'])) {
                        $msg = (string) ($d['userErrors'][0]['message'] ?? 'unknown');
                        if (stripos($msg, 'already') !== false) {
                            break;                               // another Shopify export is running: try again next step
                        }
                        throw new \RuntimeException('Shopify would not start the export: ' . $msg);
                    }
                    $s = ['phase' => 'wait', 'op' => (string) $d['bulkOperation']['id'], 'at' => time(), 'objects' => 0, 'done' => 0];
                    break;
                case 'wait':
                    $op = $api->graphql('query($id:ID!){ node(id:$id){ ... on BulkOperation { id status errorCode objectCount url } } }', ['id' => (string) $s['op']])['node'] ?? null;
                    if (!$op) {
                        throw new \RuntimeException('Shopify lost the export. Press Copy again.');
                    }
                    $s['objects'] = (int) ($op['objectCount'] ?? 0);
                    if ($op['status'] === 'COMPLETED') {
                        $s['url'] = (string) ($op['url'] ?? '');
                        $s['phase'] = 'download';
                    } elseif (in_array($op['status'], ['FAILED', 'CANCELED', 'EXPIRED'], true)) {
                        throw new \RuntimeException('Shopify export ' . strtolower((string) $op['status']) . ' (' . ($op['errorCode'] ?? 'no reason given') . ').');
                    } else {
                        sleep(2);
                    }
                    break;
                case 'download':
                    if (!is_dir(dirname(self::file()))) {
                        @mkdir(dirname(self::file()), 0775, true);
                    }
                    if (($s['url'] ?? '') === '') {
                        file_put_contents(self::file(), '');
                    } else {
                        $api->download((string) $s['url'], self::file());
                    }
                    unset($s['url']);
                    $s['phase'] = 'import';
                    $s['offset'] = 0;
                    break;
                case 'import':
                    [$n, $offset, $eof] = self::importSlice(self::file(), (int) ($s['offset'] ?? 0), self::PER_STEP);
                    $s['done'] = (int) ($s['done'] ?? 0) + $n;
                    $s['offset'] = $offset;
                    if ($eof) {
                        @unlink(self::file());
                        self::summarize();
                        $s['phase'] = 'done';
                        $s['finished'] = date('Y-m-d H:i');
                        app_log('shopify history: ' . $s['done'] . ' orders copied');
                    }
                    break;
            }
            $s['at'] = time();
            unset($s['error']);
        } catch (\Throwable $e) {
            $s['phase'] = 'error';
            $s['error'] = $e->getMessage();
            app_log('shopify history: ' . $e->getMessage());
        }
        self::put($s);
        return self::status();
    }

    /** Rebuild shopify_hist_people from the copied orders (orders that are also in the website's Orders are left out). */
    public static function summarize(): void
    {
        self::ensure();
        $last = static fn(string $col) => "SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(TRIM($col), '') ORDER BY placed_at DESC SEPARATOR '\x1f'), '\x1f', 1)";
        Database::execute('DELETE FROM shopify_hist_people');
        Database::execute("INSERT INTO shopify_hist_people (phone, name, email, city, state, pin, orders, spent, first_at, last_at, cod, prepaid, rto, cancelled)
            SELECT h.phone, COALESCE({$last('cust_name')}, ''), COALESCE({$last('email')}, ''), COALESCE({$last('city')}, ''), COALESCE({$last('state')}, ''), COALESCE({$last('pin')}, ''),
                SUM(h.cancelled = 0), COALESCE(SUM(CASE WHEN h.cancelled = 0 AND h.rto = 0 AND h.refunded = 0 THEN h.total END), 0),
                MIN(CASE WHEN h.cancelled = 0 THEN h.placed_at END), MAX(CASE WHEN h.cancelled = 0 THEN h.placed_at END),
                SUM(h.cancelled = 0 AND h.cod = 1), SUM(h.cancelled = 0 AND h.cod = 0), SUM(h.rto), SUM(h.cancelled)
            FROM shopify_hist_orders h
            WHERE h.phone <> '' AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.order_number = TRIM(LEADING '#' FROM h.name))
            GROUP BY h.phone");
    }

    /**
     * Read up to $max orders (each with its item lines) from the export file, from $offset.
     * @return array{0:int,1:int,2:bool} orders saved, next offset, end of file
     */
    public static function importSlice(string $file, int $offset, int $max): array
    {
        self::ensure();
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('The export file is missing. Press Copy again.');
        }
        fseek($fh, $offset);
        $map = [];
        foreach (Database::all('SELECT id, shopify_id FROM products WHERE shopify_id IS NOT NULL') as $p) {
            $map[(string) $p['shopify_id']] = (int) $p['id'];
        }
        $orders = [];
        $cur = null;
        $eof = true;
        while (true) {
            $pos = ftell($fh);
            $line = fgets($fh);
            if ($line === false) {
                break;
            }
            $row = json_decode(trim($line), true);
            if (!is_array($row)) {
                continue;
            }
            if (!isset($row['__parentId'])) {
                if (count($orders) >= $max) {
                    $offset = $pos;
                    $eof = false;
                    break;
                }
                $orders[] = ['o' => $row, 'items' => []];
                $cur = array_key_last($orders);
            } elseif ($cur !== null) {
                $orders[$cur]['items'][] = $row;
            }
        }
        if ($eof) {
            $offset = (int) ftell($fh);
        }
        fclose($fh);

        $num = static fn($gid) => (int) preg_replace('/\D/', '', (string) strrchr('/' . (string) $gid, '/'));
        Database::transaction(static function () use ($orders, $num, $map): void {      // one write to disk per slice: much faster
        foreach ($orders as $g) {
            $o = $g['o'];
            $id = $num($o['id'] ?? '');
            if ($id <= 0) {
                continue;
            }
            $sa = (array) ($o['shippingAddress'] ?? []);
            $ba = (array) ($o['billingAddress'] ?? []);
            $phone = '';
            foreach ([$o['phone'] ?? '', $sa['phone'] ?? '', $ba['phone'] ?? ''] as $ph) {
                $p = Orders::phone10((string) $ph);
                if (preg_match('/^[6-9]\d{9}$/', $p)) {
                    $phone = $p;
                    break;
                }
            }
            $tags = strtolower(implode(',', (array) ($o['tags'] ?? [])));
            $gw = strtolower(implode(',', (array) ($o['paymentGatewayNames'] ?? [])));
            $fin = strtoupper((string) ($o['displayFinancialStatus'] ?? ''));
            $row = [
                'name' => mb_substr((string) ($o['name'] ?? ''), 0, 40),
                'placed_at' => date('Y-m-d H:i:s', strtotime((string) ($o['createdAt'] ?? '')) ?: time()),
                'phone' => $phone,
                'cust_name' => mb_substr(trim((string) ($sa['name'] ?? $ba['name'] ?? '')), 0, 200),
                'email' => mb_substr(trim((string) ($o['email'] ?? '')), 0, 200),
                'city' => mb_substr(trim((string) ($sa['city'] ?? $ba['city'] ?? '')), 0, 120),
                'state' => mb_substr(trim((string) ($sa['province'] ?? $ba['province'] ?? '')), 0, 120),
                'pin' => mb_substr(trim((string) ($sa['zip'] ?? $ba['zip'] ?? '')), 0, 12),
                'total' => round((float) ($o['totalPriceSet']['shopMoney']['amount'] ?? 0), 2),
                'cod' => (int) (str_contains($gw, 'cod') || str_contains($gw, 'cash on delivery') || $fin === 'PENDING'),
                'cancelled' => (int) !empty($o['cancelledAt']),
                'refunded' => (int) in_array($fin, ['REFUNDED', 'VOIDED'], true),
                'rto' => (int) (bool) preg_match('/(^|,)\s*rto\b|return to origin/', $tags),
            ];
            Database::execute('INSERT INTO shopify_hist_orders (id, ' . implode(', ', array_keys($row)) . ') VALUES (?' . str_repeat(', ?', count($row)) . ')
                ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn($k) => "$k = VALUES($k)", array_keys($row))), array_merge([$id], array_values($row)));
            Database::execute('DELETE FROM shopify_hist_items WHERE order_id = ?', [$id]);
            foreach ($g['items'] as $i) {
                $iid = $num($i['id'] ?? '');
                if ($iid <= 0) {
                    continue;
                }
                $pid = $num($i['product']['id'] ?? '');
                Database::execute('INSERT INTO shopify_hist_items (id, order_id, product_id, title, variant_title, quantity, price) VALUES (?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE order_id = VALUES(order_id), product_id = VALUES(product_id), title = VALUES(title), variant_title = VALUES(variant_title), quantity = VALUES(quantity), price = VALUES(price)',
                    [$iid, $id, $map[(string) $pid] ?? null, mb_substr((string) ($i['title'] ?? ''), 0, 300), mb_substr((string) ($i['variantTitle'] ?? ''), 0, 200),
                     max(1, (int) ($i['quantity'] ?? 1)), round((float) ($i['originalUnitPriceSet']['shopMoney']['amount'] ?? 0), 2)]);
            }
        }
        });
        return [count($orders), $offset, $eof];
    }
}
