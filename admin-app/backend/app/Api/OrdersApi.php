<?php
/** Orders > Create order, All orders, Drafts, Order settings. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Core\Database;
use App\Services\Orders;
use App\Services\PayLinks;
use App\Services\Shiprocket;

final class OrdersApi
{
    private const PER_PAGE = 30;
    /** order_payments.gateway -> the name people know */
    private const APPS = ['cashfree' => 'Cashfree', 'phonepe' => 'PhonePe', 'easebuzz' => 'Easebuzz', 'cod' => 'COD (courier)', 'test' => 'TEST payment', 'manual' => 'Manual', 'upi' => 'UPI'];

    /** Lists the Create order screen needs when it opens. */
    public function meta(array $in): array
    {
        $s = Orders::settings();
        $u = Auth::user() ?? [];
        $mySp = Orders::syncStaffSalespeople();             // staff logins appear in the salesperson list by themselves
        return [
            'next_number'  => Orders::nextNumber(),
            'my_salesperson' => $mySp,
            'prepaid_pct'  => $s['prepaid_pct'],
            'staff_disc_max' => $s['staff_disc_max'],
            'staff_price'  => $s['staff_price'],
            'staff_custom' => $s['staff_custom'],
            'is_owner'     => ($u['role'] ?? '') === 'owner',
            'gateway'      => \App\Services\Gateways::active() !== null,
            'direct_modes' => $s['direct_modes'],
            'cod_pct'      => \App\Services\Checkout::settings()['cod_pct'],
            'cod_fee'      => \App\Services\Checkout::settings()['cod_fee'],
            'salespeople'  => array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
                Database::all('SELECT id, name FROM salespeople WHERE is_active = 1 ORDER BY name')),
            'whatsapp'     => array_map(static fn($r) => ['id' => (int) $r['id'], 'label' => (string) $r['label'], 'number' => (string) $r['number']],
                Database::all('SELECT id, label, number FROM whatsapp_numbers WHERE is_active = 1 ORDER BY label')),
        ];
    }

    /** Product search (or best sellers when empty). Params: q */
    public function products(array $in): array
    {
        $q = trim((string) ($in['q'] ?? ''));
        $args = [];
        $where = "p.status = 'active'";
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 80), '%_\\') . '%';
            $where .= ' AND (p.title LIKE ? OR p.vendor LIKE ? OR p.handle LIKE ? OR EXISTS (SELECT 1 FROM product_variants x WHERE x.product_id = p.id AND x.sku LIKE ?))';
            array_push($args, $like, $like, $like, $like);
        }
        $rows = Database::all("SELECT p.id, p.title, p.featured_image FROM products p WHERE $where ORDER BY p.units_sold DESC, p.id LIMIT 24", $args);
        $out = [];
        foreach ($rows as $r) {
            $vs = Database::all('SELECT id, title, sku, price, option1, channel FROM product_variants WHERE product_id = ? ORDER BY position, id LIMIT 60', [(int) $r['id']]);
            $out[] = [
                'id' => (int) $r['id'], 'title' => (string) $r['title'],
                'thumb' => $r['featured_image'] ? preg_replace('/\.webp$/', '-480.webp', (string) $r['featured_image']) : null,
                'variants' => array_map(static fn($v) => [
                    'id' => (int) $v['id'], 'title' => $v['title'] === 'Default Title' ? '' : (string) $v['title'],
                    'sku' => (string) $v['sku'], 'price' => (float) $v['price'],
                ], $vs),
                // one box per size (10 / 20 / 50 / 100 ml) instead of 7 lines per size (owner, 3 Dec 2026)
                'sizes' => \App\Services\ProductVariantsEditor::sizeGroups($vs),
            ];
        }
        return ['products' => $out];
    }

    /** Find a customer by mobile number. Params: phone */
    public function customer(array $in): array
    {
        $p = Orders::phone10((string) ($in['phone'] ?? ''));
        if (strlen($p) < 10) {
            return ['found' => false];
        }
        $c = Database::one("SELECT id, first_name, last_name, email, orders_count, total_spent FROM customers WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? ORDER BY id LIMIT 1", [$p]);
        $o = Database::one("SELECT ship_name, ship_address1, ship_address2, ship_city, ship_state, ship_pincode FROM orders WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? AND ship_address1 IS NOT NULL AND ship_address1 <> 'OFFICE PICKUP' AND is_draft = 0 ORDER BY id DESC LIMIT 1", [$p]);
        if (!$c && !$o) {
            return ['found' => false];
        }
        return [
            'found' => true,
            'name' => $c ? trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')) : (string) ($o['ship_name'] ?? ''),
            'email' => $c['email'] ?? '',
            'orders' => (int) ($c['orders_count'] ?? 0),
            'spent' => (float) ($c['total_spent'] ?? 0),
            'address' => $o ? [
                'name' => (string) $o['ship_name'], 'line1' => (string) $o['ship_address1'], 'line2' => (string) $o['ship_address2'],
                'city' => (string) $o['ship_city'], 'state' => (string) $o['ship_state'], 'pincode' => (string) $o['ship_pincode'],
            ] : null,
        ];
    }

    /** Works out the totals for what is on the screen (nothing is saved). */
    public function preview(array $in): array
    {
        $c = Orders::calculate($in, false, (Auth::user()['role'] ?? '') === 'owner');
        unset($c['coupon']);
        return $c;
    }

    /** Save a draft or create the order. Params: the whole form + draft (1 = save as draft) */
    public function save(array $in): array
    {
        $user = Auth::user() ?? [];
        $r = Orders::save($in, !empty($in['draft']), $user);
        app_log('orders.' . ($r['draft'] ? 'draft' : 'create') . ' ' . $r['number'] . ' by ' . ($user['email'] ?? '?'));
        if (!empty($r['link'])) {
            $r['link'] = PayLinks::info($r['id']);          // the ready-to-send link and WhatsApp text
        }
        return $r;
    }

    /**
     * Create order > "Checkout link": a ready cart for the customer (Services/CheckoutLinks.php). NO ORDER is made here: the customer opens the link,
     * adds the address, chooses prepaid or COD (Cashfree), sees the gift offer and places the order. Params: lines, customer, address, salesperson_id, discount, nonce
     * @return array{lines:list<array{variant_id:int,qty:int}>, disc:array<string,float>, problems:list<string>}
     */
    private function checkoutInput(array $in): array
    {
        $lines = [];
        $problems = [];
        foreach (array_slice((array) ($in['lines'] ?? []), 0, 100) as $l) {
            if (empty($l['variant_id'])) {
                $problems[] = 'A custom item cannot go on a checkout link. Use a product from the catalogue.';
                continue;
            }
            $lines[] = ['variant_id' => (int) $l['variant_id'], 'qty' => max(1, min(99, (int) ($l['qty'] ?? 1)))];
        }
        $d = (array) ($in['discount'] ?? []);
        $type = (string) ($d['type'] ?? 'none');
        $disc = [];
        if ($type === 'amount' && (float) ($d['value'] ?? 0) > 0) {
            $disc = ['amount' => (float) $d['value']];
        } elseif ($type === 'percent' && (float) ($d['value'] ?? 0) > 0) {
            $disc = ['percent' => (float) $d['value']];
        } elseif (!in_array($type, ['none', ''], true)) {
            $problems[] = 'On a checkout link the discount can be Rs. off or % off. (The customer can type a coupon code on the checkout.)';
        }
        return ['lines' => $lines, 'disc' => $disc, 'problems' => $problems];
    }

    public function checkoutPreview(array $in): array
    {
        \App\Services\CheckoutLinks::ensure();
        $x = $this->checkoutInput($in);
        $w = \App\Services\CheckoutLinks::work($x['lines'], $x['disc']);
        if (!$x['lines']) {
            $w['problems'] = [];
        }
        $cs = \App\Services\Checkout::settings();      // what the customer's checkout adds (website rules): shown on the Create order screen
        return ['subtotal' => $w['subtotal'] / 100, 'discount' => $w['discount'] / 100, 'total' => $w['total'] / 100, 'items' => $w['lines'], 'problems' => array_values(array_unique(array_merge($x['problems'], $w['problems']))),
            'fees' => ['ship_fee' => (int) $cs['ship_fee'], 'ship_from' => (int) $cs['ship_from'], 'cod_fee' => $cs['cod_on'] ? (int) $cs['cod_fee'] : 0]];
    }

    public function checkoutLink(array $in): array
    {
        $x = $this->checkoutInput($in);
        if ($x['problems']) {
            throw new ApiException(implode(' ', $x['problems']), 422);
        }
        $phone = Orders::phone10((string) ($in['customer']['phone'] ?? ''));
        if (!preg_match('/^[6-9]\d{9}$/', $phone)) {
            throw new ApiException('Enter a 10 digit mobile number for the customer.', 422);
        }
        $name = trim((string) ($in['address']['name'] ?? ''));
        $nonce = preg_replace('/[^a-z0-9]/i', '', (string) ($in['nonce'] ?? '')) ?: bin2hex(random_bytes(6));
        $user = Auth::user() ?? [];
        $r = \App\Services\CheckoutLinks::create($x['lines'], $x['disc'], $phone, $name, (int) ($in['salesperson_id'] ?? 0), 'admin:' . (int) ($user['id'] ?? 0) . ':' . substr($nonce, 0, 24), 0);
        app_log('checkout link ' . $r['token'] . ' made in Create order by ' . ($user['email'] ?? '?'));
        $r['whatsapp_phone'] = '91' . $phone;
        return $r;
    }

    private const F_PAYMENT = ['paid', 'pending', 'partially_paid', 'refunded', 'partially_refunded', 'failed', 'voided'];
    private const F_FULFIL  = ['unfulfilled', 'packed', 'shipped', 'delivered', 'rto', 'cancelled'];
    private const F_METHOD  = ['cod', 'prepaid'];
    private const F_SOURCE  = ['web', 'admin', 'whatsapp', 'shopify', 'api'];
    private const F_DATES   = ['today', 'yesterday', '7d', '30d', '90d', 'month', 'last_month', 'year', 'custom'];

    /** A comma list from the page, kept only when every value is allowed. */
    private static function pick(mixed $v, array $allowed): array
    {
        $out = [];
        foreach (explode(',', (string) $v) as $x) {
            $x = trim($x);
            if ($x !== '' && in_array($x, $allowed, true)) {
                $out[$x] = $x;
            }
        }
        return array_values($out);
    }

    /**
     * The WHERE part shared by the list, the numbers on top and the export.
     * Params: tab, q, payment, fulfillment, method, source (comma lists), date (today|7d|...|custom), from, to (YYYY-MM-DD), ids (comma list)
     * @return array{0:string,1:array}
     */
    private static function filters(array $in, bool $drafts): array
    {
        PayLinks::ensure();
        $where = 'o.is_draft = ' . ($drafts ? '1' : '0');
        if (!$drafts) {                       // "All orders" = real orders; "Awaiting payment" = payment link not paid yet
            $where .= ' AND ' . (($in['tab'] ?? 'orders') === 'awaiting' ? 'NOT ' : '') . '(' . Orders::realSql() . ')';
        }
        $args = [];
        $q = trim((string) ($in['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
            $byId = preg_match('/^LINK-(\d+)$/i', $q, $lm) ? ' OR o.id = ' . (int) $lm[1] : '';      // a paid link order still found by its LINK- number
            $where .= ' AND (o.order_number LIKE ? OR o.ship_name LIKE ? OR o.phone LIKE ? OR o.email LIKE ? OR o.awb LIKE ?' . $byId . ')';
            array_push($args, $like, $like, $like, $like, $like);
        }
        // payment status: "Part paid" = something received, the rest on delivery (website partial COD orders are saved as
        // "pending" with an advance); "Pending / unpaid" = nothing received yet
        $pay = self::pick($in['payment'] ?? '', self::F_PAYMENT);
        if ($pay) {
            $or = [];
            foreach ($pay as $v) {
                if ($v === 'partially_paid') {
                    $or[] = "(o.payment_status = 'partially_paid' OR (o.payment_status = 'pending' AND o.amount_paid > 0))";
                } elseif ($v === 'pending') {
                    $or[] = "(o.payment_status = 'pending' AND o.amount_paid <= 0)";
                } else {
                    $or[] = 'o.payment_status = ?';
                    $args[] = $v;
                }
            }
            $where .= ' AND (' . implode(' OR ', $or) . ')';
        }
        foreach ([['fulfillment', self::F_FULFIL, 'o.fulfillment_status'],
                  ['method', self::F_METHOD, 'o.payment_method'], ['source', self::F_SOURCE, 'o.source']] as [$k, $allowed, $col]) {
            $vals = self::pick($in[$k] ?? '', $allowed);
            if ($vals) {
                $where .= " AND $col IN (" . implode(',', array_fill(0, count($vals), '?')) . ')';
                array_push($args, ...$vals);
            }
        }
        [$from, $to] = self::range((string) ($in['date'] ?? ''), (string) ($in['from'] ?? ''), (string) ($in['to'] ?? ''));
        if ($from !== null) {
            $where .= ' AND COALESCE(o.placed_at, o.updated_at) >= ? AND COALESCE(o.placed_at, o.updated_at) < ?';
            array_push($args, $from, $to);
        }
        if (isset($in['ids']) && (string) $in['ids'] !== '') {
            $ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string) $in['ids'])), static fn($n) => $n > 0)), 0, 500);
            $where .= $ids ? ' AND o.id IN (' . implode(',', $ids) . ')' : ' AND 0';
        }
        return [$where, $args];
    }

    /** Start (inclusive) and end (exclusive) of a date filter, in the shop's time. [null, null] when there is none. */
    private static function range(string $date, string $from, string $to): array
    {
        if (!in_array($date, self::F_DATES, true)) {
            return [null, null];
        }
        $day = static fn(string $s) => date('Y-m-d 00:00:00', strtotime($s));
        $tomorrow = $day('tomorrow');
        switch ($date) {
            case 'today':      return [$day('today'), $tomorrow];
            case 'yesterday':  return [$day('yesterday'), $day('today')];
            case '7d':         return [$day('-6 days'), $tomorrow];
            case '30d':        return [$day('-29 days'), $tomorrow];
            case '90d':        return [$day('-89 days'), $tomorrow];
            case 'month':      return [date('Y-m-01 00:00:00'), $tomorrow];
            case 'last_month': return [date('Y-m-01 00:00:00', strtotime('first day of last month')), date('Y-m-01 00:00:00')];
            case 'year':       return [date('Y-01-01 00:00:00'), $tomorrow];
        }
        $ok = static fn(string $s) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false;
        if (!$ok($from) && !$ok($to)) {
            return [null, null];
        }
        $a = $ok($from) ? $from . ' 00:00:00' : '2000-01-01 00:00:00';
        $b = $ok($to) ? date('Y-m-d 00:00:00', strtotime($to . ' +1 day')) : $tomorrow;
        return $a <= $b ? [$a, $b] : [$b, $a];
    }

    /** Params: tab (orders|drafts), q, page, payment, fulfillment, method, source, date, from, to */
    public function list(array $in): array
    {
        Orders::ensure();
        $drafts = ($in['tab'] ?? 'orders') === 'drafts';
        $awaiting = ($in['tab'] ?? 'orders') === 'awaiting';
        $page = max(1, (int) ($in['page'] ?? 1));
        [$where, $args] = self::filters($in, $drafts);
        $total = (int) Database::value("SELECT COUNT(*) FROM orders o WHERE $where", $args);
        PayLinks::ensure();
        $rows = Database::all("SELECT o.id, o.order_number, o.placed_at, o.updated_at, o.ship_name, o.phone, o.total, o.amount_paid, o.pay_mode, o.payment_method, o.payment_status, o.fulfillment_status, o.source, o.is_draft, s.name AS salesperson,
            l.status AS link_status, l.expires_at AS link_expires, (SELECT COALESCE(SUM(i.quantity), 0) FROM order_items i WHERE i.order_id = o.id) AS items
            FROM orders o LEFT JOIN salespeople s ON s.id = o.salesperson_id LEFT JOIN pay_links l ON l.order_id = o.id WHERE $where ORDER BY o.id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $args);
        $srErr = '';
        try {
            $srErr = \App\Services\Shiprocket::connected() ? \App\Services\Shiprocket::loginError() : '';
        } catch (\Throwable) {
        }
        $out = [
            'total' => $total, 'page' => $page, 'per_page' => self::PER_PAGE, 'sr_alert' => $srErr,
            'counts' => [
                'orders' => (int) Database::value('SELECT COUNT(*) FROM orders o WHERE o.is_draft = 0 AND ' . Orders::realSql()),
                'awaiting' => (int) Database::value('SELECT COUNT(*) FROM orders o WHERE o.is_draft = 0 AND NOT (' . Orders::realSql() . ')'),
                'drafts' => (int) Database::value('SELECT COUNT(*) FROM orders WHERE is_draft = 1'),
            ],
            'rows' => array_map(static fn($r) => [
                'id' => (int) $r['id'], 'number' => (string) $r['order_number'], 'date' => (string) ($drafts ? $r['updated_at'] : $r['placed_at']),
                'name' => (string) $r['ship_name'], 'phone' => (string) $r['phone'], 'total' => (float) $r['total'], 'paid' => (float) $r['amount_paid'],
                'pay_mode' => $r['pay_mode'] ?: (string) $r['payment_method'], 'payment_status' => (string) $r['payment_status'],
                'fulfillment' => (string) $r['fulfillment_status'], 'salesperson' => (string) ($r['salesperson'] ?? ''), 'source' => (string) $r['source'],
                'items' => (int) $r['items'],
                'link' => $r['link_status'] === null ? null : PayLinks::state(['status' => $r['link_status'], 'expires_at' => $r['link_expires']]),
            ], $rows),
        ];
        // tick boxes + "Send to Shiprocket" on All orders: is Shiprocket connected, and where is each order of this page
        if (!$drafts && !$awaiting && Shiprocket::connected()) {
            Shiprocket::ensure();
            $out['shiprocket'] = true;
            $ids = array_map(static fn($r) => (int) $r['id'], $rows);
            $sr = [];
            if ($ids) {
                foreach (Database::all('SELECT order_id, state, awb FROM shiprocket_orders WHERE order_id IN (' . implode(',', $ids) . ')') as $x) {
                    $sr[(int) $x['order_id']] = (string) $x['state'] === 'sent' ? ($x['awb'] ? 'awb' : 'sent') : (string) $x['state'];
                }
            }
            foreach ($out['rows'] as &$r) {
                $r['sr'] = $sr[$r['id']] ?? '';
            }
            unset($r);
        }
        if (!$drafts && !$awaiting) {
            // the numbers on top (like Shopify): for every order that matches the filters, not only this page
            $s = Database::one("SELECT COUNT(*) n,
                    COALESCE(SUM(CASE WHEN o.fulfillment_status <> 'cancelled' THEN o.total END), 0) sales,
                    SUM(o.fulfillment_status IN ('shipped', 'delivered')) fulfilled,
                    SUM(o.fulfillment_status = 'delivered') delivered,
                    SUM(o.fulfillment_status = 'rto' OR o.payment_status IN ('refunded', 'partially_refunded')) returns,
                    SUM(o.fulfillment_status = 'unfulfilled') open,
                    COALESCE(SUM(CASE WHEN o.fulfillment_status <> 'cancelled' THEN o.amount_paid END), 0) received,
                    COALESCE(SUM(CASE WHEN o.fulfillment_status NOT IN ('cancelled', 'rto') AND o.payment_status NOT IN ('paid', 'refunded', 'partially_refunded', 'voided')
                        THEN GREATEST(o.total - o.amount_paid, 0) END), 0) to_collect
                FROM orders o WHERE $where", $args) ?? [];
            $items = (int) Database::value("SELECT COALESCE(SUM(i.quantity), 0) FROM order_items i JOIN orders o ON o.id = i.order_id WHERE $where", $args);
            $out['stats'] = [
                'orders' => (int) ($s['n'] ?? 0), 'items' => $items, 'sales' => round((float) ($s['sales'] ?? 0), 2),
                'fulfilled' => (int) ($s['fulfilled'] ?? 0), 'delivered' => (int) ($s['delivered'] ?? 0),
                'returns' => (int) ($s['returns'] ?? 0), 'open' => (int) ($s['open'] ?? 0),
                'received' => round((float) ($s['received'] ?? 0), 2), 'to_collect' => round((float) ($s['to_collect'] ?? 0), 2),
            ];
        }
        return $out;
    }

    /**
     * The ids of every order matching the filters (for "Select all N orders"), newest first, at most 500.
     * Params: the same filters as list
     */
    /** Orders > Diagnose: one day's orders as plain text (Services/OrdersDiagnose). Params: day (Y-m-d, empty = today) */
    public function diagnose(array $in): array
    {
        return ['text' => \App\Services\OrdersDiagnose::text(trim((string) ($in['day'] ?? '')))];
    }

    public function ids(array $in): array
    {
        Orders::ensure();
        [$where, $args] = self::filters($in, ($in['tab'] ?? 'orders') === 'drafts');
        $ids = array_map('intval', array_column(Database::all("SELECT o.id FROM orders o WHERE $where ORDER BY o.id DESC LIMIT 500", $args), 'id'));
        return ['ids' => $ids, 'total' => (int) Database::value("SELECT COUNT(*) FROM orders o WHERE $where", $args)];
    }

    /**
     * Orders as spreadsheet rows (one row per item, like Shopify's order export). The page asks in parts.
     * Params: the same filters as list, plus ids (comma list, for "selected orders"), offset
     * Returns: header[], rows[][], total, next (offset of the next part, or null at the end)
     */
    public function export(array $in): array
    {
        Orders::ensure();
        $drafts = ($in['tab'] ?? 'orders') === 'drafts';
        [$where, $args] = self::filters($in, $drafts);
        $offset = max(0, (int) ($in['offset'] ?? 0));
        $chunk = 200;
        $total = (int) Database::value("SELECT COUNT(*) FROM orders o WHERE $where", $args);
        $orders = Database::all("SELECT o.*, s.name AS salesperson FROM orders o LEFT JOIN salespeople s ON s.id = o.salesperson_id
            WHERE $where ORDER BY o.id DESC LIMIT $chunk OFFSET $offset", $args);
        $items = [];
        $pays = [];
        if ($orders) {
            $ids = implode(',', array_map(static fn($o) => (int) $o['id'], $orders));
            foreach (Database::all("SELECT * FROM order_items WHERE order_id IN ($ids) ORDER BY id") as $i) {
                $items[(int) $i['order_id']][] = $i;
            }
            // which payment app took the money (Cashfree, PhonePe, Easebuzz…) and its reference numbers
            foreach (Database::all("SELECT order_id, gateway, gateway_txn_id FROM order_payments WHERE order_id IN ($ids) AND status IN ('success', 'collected') ORDER BY id") as $p) {
                $pays[(int) $p['order_id']]['app'][self::APPS[$p['gateway']] ?? ucfirst((string) $p['gateway'])] = true;
                if ((string) $p['gateway_txn_id'] !== '') {
                    $pays[(int) $p['order_id']]['ref'][(string) $p['gateway_txn_id']] = true;
                }
            }
        }
        $n = static fn($v) => $v === null || $v === '' ? '' : number_format((float) $v, 2, '.', '');
        $rows = [];
        foreach ($orders as $o) {
            $lines = $items[(int) $o['id']] ?? [[]];
            foreach ($lines as $k => $i) {
                $first = $k === 0;
                $o1 = static fn($v) => $first ? (string) ($v ?? '') : '';
                $rows[] = [
                    (string) $o['order_number'], $o1($o['email']), $o1($o['phone']), $o1($o['payment_status']), $o1($o['fulfillment_status']),
                    $o1($o['payment_method'] === 'cod' ? 'COD' : 'Prepaid'), $o1($o['placed_at'] ?? $o['updated_at']), $o1($o['currency'] ?: 'INR'),
                    $first ? $n($o['subtotal']) : '', $first ? $n($o['shipping_total']) : '', $first ? $n($o['tax_total']) : '', $first ? $n($o['cod_fee']) : '',
                    $o1($o['discount_code']), $first ? $n($o['discount_total']) : '', $first ? $n($o['total']) : '', $first ? $n($o['amount_paid']) : '',
                    isset($i['quantity']) ? (string) (int) $i['quantity'] : '',
                    isset($i['title']) ? trim($i['title'] . ($i['variant_title'] ? ' - ' . $i['variant_title'] : '')) : '',
                    isset($i['price']) ? $n($i['price']) : '', (string) ($i['sku'] ?? ''), isset($i['discount']) ? $n($i['discount']) : '',
                    $o1($o['ship_name']), $o1($o['ship_address1']), $o1($o['ship_address2']), $o1($o['ship_city']), $o1($o['ship_pincode']),
                    $o1($o['ship_state']), $o1($o['ship_country']), $o1($o['courier']), $o1($o['awb']), $o1($o['note']), $o1($o['source']),
                    $o1($o['salesperson']), $o1($o['invoice_number']),
                    $first ? implode(', ', array_keys($pays[(int) $o['id']]['app'] ?? [])) : '',
                    $first ? implode(', ', array_keys(($pays[(int) $o['id']]['ref'] ?? []) + ((string) $o['payment_ref'] !== '' ? [(string) $o['payment_ref'] => true] : []))) : '',
                ];
            }
        }
        $next = $offset + $chunk < $total ? $offset + $chunk : null;
        app_log('orders.export ' . count($orders) . ' orders (from ' . $offset . ') by ' . (Auth::user()['email'] ?? '?'));
        return [
            'header' => ['Name', 'Email', 'Phone', 'Financial Status', 'Fulfillment Status', 'Payment Method', 'Created at', 'Currency',
                'Subtotal', 'Shipping', 'Taxes', 'COD fee', 'Discount Code', 'Discount Amount', 'Total', 'Amount paid',
                'Lineitem quantity', 'Lineitem name', 'Lineitem price', 'Lineitem sku', 'Lineitem discount',
                'Shipping Name', 'Shipping Address1', 'Shipping Address2', 'Shipping City', 'Shipping Zip', 'Shipping Province', 'Shipping Country',
                'Courier', 'AWB', 'Notes', 'Source', 'Salesperson', 'Invoice number', 'Payment app', 'Payment reference'],
            'rows' => $rows, 'total' => $total, 'next' => $next,
        ];
    }

    /** One order (or draft). Params: id */
    public function get(array $in): array
    {
        Orders::ensure();
        $o = Database::one('SELECT o.*, s.name AS salesperson_name, w.label AS wa_label, w.number AS wa_number FROM orders o LEFT JOIN salespeople s ON s.id = o.salesperson_id LEFT JOIN whatsapp_numbers w ON w.id = o.whatsapp_number_id WHERE o.id = ?', [(int) ($in['id'] ?? 0)]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        $items = Database::all('SELECT id, title, variant_title, sku, quantity, price, product_id, variant_id, hsn_code, gst_rate FROM order_items WHERE order_id = ? ORDER BY id', [(int) $o['id']]);
        $events = Database::all('SELECT event, detail, created_by, created_at FROM order_events WHERE order_id = ? ORDER BY id DESC LIMIT 100', [(int) $o['id']]);
        PayLinks::ensure();
        $wa = Orders::whatsapp($o, $items);
        $wa['from'] = $o['wa_label'] ? $o['wa_label'] . ($o['wa_number'] ? ' (' . $o['wa_number'] . ')' : '') : '';
        return [
            'order' => [
                'id' => (int) $o['id'], 'number' => (string) $o['order_number'], 'is_draft' => (bool) $o['is_draft'], 'date' => (string) $o['placed_at'],
                'name' => (string) $o['ship_name'], 'phone' => (string) $o['phone'], 'email' => (string) $o['email'],
                'address' => array_values(array_filter([$o['ship_address1'], $o['ship_address2'], trim(($o['ship_city'] ?? '') . ' ' . ($o['ship_pincode'] ?? '')), $o['ship_state']])),
                'subtotal' => (float) $o['subtotal'], 'discount' => (float) $o['discount_total'], 'discount_type' => (string) $o['discount_type'],
                'discount_reason' => (string) $o['discount_reason'], 'discount_code' => (string) $o['discount_code'],
                'shipping' => (float) $o['shipping_total'], 'cod_fee' => (float) $o['cod_fee'], 'total' => (float) $o['total'], 'paid' => (float) $o['amount_paid'],
                'payment_method' => (string) $o['payment_method'],
                'tax' => (float) $o['tax_total'], 'tax_added' => isset($o['tax_included']) && (string) $o['tax_included'] === '0',
                'pay_mode' => $o['pay_mode'] ?: (string) $o['payment_method'], 'payment_ref' => (string) $o['payment_ref'], 'payment_status' => (string) $o['payment_status'],
                'fulfillment' => (string) $o['fulfillment_status'], 'awb' => (string) $o['awb'], 'courier' => (string) $o['courier'], 'tracking_url' => (string) $o['tracking_url'],
                'note' => (string) $o['note'], 'salesperson' => (string) ($o['salesperson_name'] ?? ''), 'source' => (string) $o['source'],
                'rto_of' => (string) ($o['rto_of'] ?? ''), 'rto_of_id' => (int) ($o['rto_of_id'] ?? 0),
            ],
            'items' => array_map(static fn($i) => ['id' => (int) $i['id'], 'title' => (string) $i['title'], 'variant' => (string) $i['variant_title'], 'sku' => (string) $i['sku'],
                'qty' => (int) $i['quantity'], 'price' => (float) $i['price'], 'hsn' => (string) ($i['hsn_code'] ?? ''), 'gst' => $i['gst_rate'] === null ? null : (float) $i['gst_rate'],
                'variant_id' => (int) $i['variant_id'],
                // the sizes of this perfume, for "Change size" (owner, 3 Dec 2026)
                'sizes' => $i['product_id'] ? \App\Services\ProductVariantsEditor::sizeGroups(Database::all('SELECT id, title, option1, price, channel FROM product_variants WHERE product_id = ? ORDER BY position, id', [(int) $i['product_id']])) : []], $items),
            'events' => array_map(static fn($e) => ['event' => (string) $e['event'], 'detail' => (string) $e['detail'], 'by' => (string) $e['created_by'], 'at' => (string) $e['created_at']], $events),
            'whatsapp' => $wa,
            'link' => PayLinks::info((int) $o['id']),
            'draft' => $o['is_draft'] ? json_decode((string) $o['draft_json'], true) : null,
            // "Duplicate": the same products (at today's price), customer, address and salesperson, for a new order
            'copy' => $o['is_draft'] ? null : [
                'lines' => array_values(array_map(static fn($i) => $i['variant_id'] !== null && Database::value('SELECT COUNT(*) FROM product_variants WHERE id = ?', [(int) $i['variant_id']])
                    ? ['variant_id' => (int) $i['variant_id'], 'qty' => (int) $i['quantity']]
                    : ['title' => (string) $i['title'] . ($i['variant_title'] ? ' (' . $i['variant_title'] . ')' : ''), 'price' => (float) $i['price'], 'qty' => (int) $i['quantity']], $items)),
                'customer' => ['phone' => (string) $o['phone'], 'email' => (string) $o['email']],
                'address' => ['name' => (string) $o['ship_name'], 'line1' => (string) $o['ship_address1'], 'line2' => (string) $o['ship_address2'],
                    'city' => (string) $o['ship_city'], 'state' => (string) $o['ship_state'], 'pincode' => (string) $o['ship_pincode'],
                    'pickup' => (string) $o['ship_address1'] === \App\Services\Orders::PICKUP],
                'salesperson_id' => (int) $o['salesperson_id'], 'whatsapp_number_id' => (int) $o['whatsapp_number_id'],
                'note' => (string) $o['note'], 'pay' => ['mode' => 'cod'],
            ],
        ];
    }

    /**
     * Orders > RTO re-ship (owner, 3 Dec 2026). No search: the returned (RTO) orders and the re-ships (admin or HRMS) of the last 90 days, newest first.
     * With q: any order by its number or the customer's mobile. Each row says if it was already sent again, and as which order.
     */
    public function rto(array $in): array
    {
        Orders::ensure();
        $q = trim((string) ($in['q'] ?? ''));
        $digits = preg_replace('/\D/', '', $q) ?? '';
        $where = "o.is_draft = 0 AND o.order_number NOT LIKE 'LINK-%'";
        $args = [];
        if ($q === '') {
            $where .= " AND (o.fulfillment_status = 'rto' OR o.rto_of IS NOT NULL) AND o.placed_at >= NOW() - INTERVAL 90 DAY";
        } elseif (strlen($digits) >= 10 && strlen($digits) <= 12 && strlen($digits) === strlen(preg_replace('/[\s+()-]/', '', $q) ?? '')) {
            $where .= " AND RIGHT(REPLACE(REPLACE(o.phone, ' ', ''), '+', ''), 10) = ?";
            $args[] = substr($digits, -10);
        } else {
            $where .= ' AND (o.order_number = ? OR o.order_number = ? OR o.order_number LIKE ?)';
            $num = ltrim(strtoupper($q), '#');
            $args = [$num, Orders::settings()['prefix'] . $num, '%' . str_replace(['%', '_'], ['\\%', '\\_'], $num)];
        }
        $rows = Database::all("SELECT o.id, o.order_number, o.placed_at, o.ship_name, o.phone, o.ship_city, o.ship_pincode, o.total, o.amount_paid,
                o.payment_method, o.fulfillment_status, o.awb, o.rto_of,
                (SELECT r.id FROM orders r WHERE r.rto_of_id = o.id AND r.is_draft = 0 ORDER BY r.id DESC LIMIT 1) AS again_id,
                (SELECT r.order_number FROM orders r WHERE r.rto_of_id = o.id AND r.is_draft = 0 ORDER BY r.id DESC LIMIT 1) AS again_number,
                (SELECT GROUP_CONCAT(CONCAT(i.title, IF(i.variant_title IS NULL OR i.variant_title = '', '', CONCAT(' (', i.variant_title, ')')), ' x ', i.quantity) SEPARATOR ', ')
                   FROM order_items i WHERE i.order_id = o.id) AS items
            FROM orders o WHERE $where ORDER BY o.id DESC LIMIT 200", $args);
        $out = array_map(static fn($r) => [
            'id' => (int) $r['id'], 'number' => (string) $r['order_number'], 'date' => (string) $r['placed_at'], 'name' => (string) $r['ship_name'],
            'phone' => (string) $r['phone'], 'city' => trim((string) $r['ship_city'] . ' ' . (string) $r['ship_pincode']), 'total' => (float) $r['total'],
            'paid' => (float) $r['amount_paid'], 'cod' => (string) $r['payment_method'] === 'cod', 'status' => (string) $r['fulfillment_status'],
            'awb' => (string) $r['awb'], 'items' => mb_substr((string) $r['items'], 0, 400), 'rto_of' => (string) $r['rto_of'],
            'again_id' => (int) $r['again_id'], 'again' => (string) $r['again_number'],
        ], $rows);
        $waiting = (int) Database::value("SELECT COUNT(*) FROM orders o WHERE o.is_draft = 0 AND o.fulfillment_status = 'rto' AND o.placed_at >= NOW() - INTERVAL 90 DAY
            AND NOT EXISTS (SELECT 1 FROM orders r WHERE r.rto_of_id = o.id AND r.is_draft = 0)");
        $sent = (int) Database::value("SELECT COUNT(*) FROM orders WHERE is_draft = 0 AND rto_of IS NOT NULL AND placed_at >= NOW() - INTERVAL 90 DAY");
        return ['rows' => $out, 'search' => $q !== '', 'waiting' => $waiting, 'sent' => $sent];
    }

    /**
     * RTO report for a date range (owner, 3 Dec 2026): every re-ship placed in the range (with the returned order's perfumes,
     * so an exchange shows old vs new) and every RTO parcel of the range that was not re-shipped yet. Params: from, to (YYYY-MM-DD)
     */
    public function rtoReport(array $in): array
    {
        Orders::ensure();
        Shiprocket::ensure();
        $from = (string) ($in['from'] ?? '');
        $to = (string) ($in['to'] ?? '');
        foreach ([$from, $to] as $d) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !strtotime($d)) {
                throw new ApiException('Choose the From and To dates.', 422);
            }
        }
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if ((strtotime($to) - strtotime($from)) / 86400 > 366) {
            throw new ApiException('Choose at most one year.', 422);
        }
        $items = "(SELECT GROUP_CONCAT(CONCAT(i.title, IF(i.variant_title IS NULL OR i.variant_title = '', '', CONCAT(' (', i.variant_title, ')')), ' x ', i.quantity) SEPARATOR ', ')
                   FROM order_items i WHERE i.order_id = %s)";
        $rows = Database::all("SELECT o.id, o.order_number, o.placed_at, o.ship_name, o.phone, o.ship_address1, o.ship_address2, o.ship_city, o.ship_state,
                o.ship_pincode, o.total, o.amount_paid, o.fulfillment_status, o.awb, o.courier, o.source, o.rto_of, o.rto_of_id,
                sp.name AS salesperson, u.name AS made_by, s.state AS sr_state, s.sr_status, s.awb AS sr_awb, s.courier_name,
                f.order_number AS orig_number, f.amount_paid AS orig_paid, f.total AS orig_total, " . sprintf($items, 'o.id') . " AS items, " . sprintf($items, 'o.rto_of_id') . " AS orig_items,
                (SELECT r.order_number FROM orders r WHERE r.rto_of_id = o.id AND r.is_draft = 0 ORDER BY r.id DESC LIMIT 1) AS again_number
            FROM orders o
            LEFT JOIN orders f ON f.id = o.rto_of_id
            LEFT JOIN salespeople sp ON sp.id = o.salesperson_id
            LEFT JOIN admin_users u ON u.id = o.created_by
            LEFT JOIN shiprocket_orders s ON s.order_id = o.id
            WHERE o.is_draft = 0 AND o.order_number NOT LIKE 'LINK-%' AND o.placed_at >= ? AND o.placed_at < ? + INTERVAL 1 DAY
              AND (o.rto_of IS NOT NULL OR o.fulfillment_status = 'rto')
            ORDER BY o.placed_at, o.id LIMIT 5000", [$from, $to]);
        $out = [];
        foreach ($rows as $r) {
            $reship = $r['rto_of'] !== null;
            $addr = implode(', ', array_filter(array_map('trim', [(string) $r['ship_address1'], (string) $r['ship_address2'], (string) $r['ship_city'], (string) $r['ship_state'], (string) $r['ship_pincode']])));
            $sr = $r['sr_state'] === null ? 'Not in Shiprocket yet' : ($r['sr_state'] === 'sent' ? ($r['sr_status'] ?: 'Sent') : ucfirst((string) $r['sr_state']));
            $out[] = [
                'type' => $reship ? 'Re-ship' : ($r['again_number'] ? 'RTO (re-shipped)' : 'RTO (waiting)'),
                'date' => (string) $r['placed_at'],
                'number' => (string) $r['order_number'],
                'id' => (int) $r['id'],
                'returned' => $reship ? (string) $r['rto_of'] : '',
                'again' => (string) $r['again_number'],
                'name' => (string) $r['ship_name'], 'phone' => (string) $r['phone'], 'address' => $addr,
                'old_items' => $reship ? (string) $r['orig_items'] : '',
                'items' => (string) $r['items'],
                'cod' => $reship ? (float) $r['total'] - (float) $r['amount_paid'] : 0.0,
                'total' => (float) $r['total'],
                'paid_before' => $reship && $r['orig_number'] !== null ? (float) $r['orig_paid'] : null,
                'salesperson' => (string) $r['salesperson'],
                'made_from' => match ((string) $r['source']) {
                    'api' => $reship ? 'HRMS (API)' : 'API',
                    'admin' => 'Website admin' . ($r['made_by'] ? ' (' . $r['made_by'] . ')' : ''),
                    'web' => 'Website (customer)',
                    default => (string) $r['source'],
                },
                'shiprocket' => $sr,
                'awb' => (string) ($r['awb'] ?: $r['sr_awb']),
                'courier' => (string) ($r['courier'] ?: $r['courier_name']),
                'status' => (string) $r['fulfillment_status'],
            ];
        }
        return ['rows' => $out, 'from' => $from, 'to' => $to];
    }

    public function deleteDraft(array $in): array
    {
        Orders::ensure();
        $n = Database::execute('DELETE FROM orders WHERE id = ? AND is_draft = 1', [(int) ($in['id'] ?? 0)]);
        if (!$n) {
            throw new ApiException('Draft not found.', 404);
        }
        return ['deleted' => true];
    }

    // ---------------------------------------------------------------- placed orders: status and delete

    private const STATUSES = ['unfulfilled', 'packed', 'shipped', 'delivered', 'rto', 'cancelled'];

    /**
     * Moves a placed order along: packed, shipped (with courier / AWB / tracking link), delivered, RTO, cancelled.
     * Params: id, status, courier?, awb?, tracking_url?
     */
    /**
     * Change the size of one line (owner, 3 Dec 2026: a 10 ml went into an order instead of 50 ml). Only before the courier
     * has it. The line keeps its price and quantity, so the total and the payment do not change. Params: id, item, variant_id
     */
    public function changeSize(array $in): array
    {
        Orders::ensure();
        $o = Database::one('SELECT id, order_number, is_draft, fulfillment_status, awb FROM orders WHERE id = ?', [(int) ($in['id'] ?? 0)]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        if ((int) $o['is_draft'] === 1) {
            throw new ApiException('This is a draft: open it in Create order to change it.', 409);
        }
        if ((string) $o['awb'] !== '' || !in_array($o['fulfillment_status'], ['unfulfilled', 'packed'], true)) {
            throw new ApiException('The courier already has this order (or it is closed). Change it in Shiprocket or with the courier.', 409);
        }
        $it = Database::one('SELECT id, title, variant_title, product_id, variant_id, price, quantity FROM order_items WHERE id = ? AND order_id = ?', [(int) ($in['item'] ?? 0), (int) $o['id']]);
        if (!$it || !$it['product_id']) {
            throw new ApiException('This line cannot be changed (it is not a product of the catalogue).', 422);
        }
        $v = Database::one('SELECT id, title, sku, product_id FROM product_variants WHERE id = ? AND product_id = ?', [(int) ($in['variant_id'] ?? 0), (int) $it['product_id']]);
        if (!$v) {
            throw new ApiException('Choose a size of the same perfume.', 422);
        }
        if ((int) $v['id'] === (int) $it['variant_id']) {
            return $this->get(['id' => (int) $o['id']]);
        }
        Database::execute('UPDATE order_items SET variant_id = ?, variant_title = ?, sku = ? WHERE id = ?', [(int) $v['id'], (string) $v['title'], $v['sku'] ?: null, (int) $it['id']]);
        Database::execute('UPDATE orders SET updated_at = NOW() WHERE id = ?', [(int) $o['id']]);
        $user = \App\Core\Auth::user() ?? [];
        Orders::event((int) $o['id'], 'note', 'Size changed: ' . $it['title'] . ' ' . $it['variant_title'] . ' -> ' . $v['title'] . ' (same price, total unchanged).', ['name' => (string) ($user['name'] ?? 'Admin')]);
        return $this->get(['id' => (int) $o['id']]) + ['logName' => $o['order_number'] . ': ' . $it['variant_title'] . ' -> ' . $v['title']];
    }

    public function status(array $in): array
    {
        Orders::ensure();
        $id = (int) ($in['id'] ?? 0);
        $status = (string) ($in['status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) {
            throw new ApiException('Choose a status.', 422);
        }
        $o = Database::one('SELECT id, is_draft, fulfillment_status, courier, awb FROM orders WHERE id = ?', [$id]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        if ((int) $o['is_draft'] === 1) {
            throw new ApiException('A draft has no status yet. Create the order first.', 409);
        }
        $courier = mb_substr(trim((string) ($in['courier'] ?? '')), 0, 100);
        $awb     = mb_substr(trim((string) ($in['awb'] ?? '')), 0, 100);
        $track   = trim((string) ($in['tracking_url'] ?? ''));
        if ($track !== '' && !preg_match('~^https?://~i', $track)) {
            throw new ApiException('The tracking link must start with http:// or https://', 422);
        }
        if ($status === 'shipped' && $awb === '') {
            throw new ApiException('Enter the AWB (tracking number) to mark it shipped.', 422);
        }

        $set = ['fulfillment_status = ?'];
        $args = [$status];
        if (in_array($status, ['shipped', 'delivered', 'rto'], true) || $awb !== '' || $courier !== '') {
            array_push($set, 'courier = ?', 'awb = ?', 'tracking_url = ?');
            array_push($args, $courier ?: null, $awb ?: null, $track ?: null);
        }
        $args[] = $id;
        Database::execute('UPDATE orders SET ' . implode(', ', $set) . ' WHERE id = ?', $args);

        if ((string) $o['fulfillment_status'] === $status && (string) $o['awb'] === $awb && (string) $o['courier'] === $courier) {
            return ['status' => $status];                    // nothing changed: no extra timeline line
        }
        $user = Auth::user() ?? [];
        $label = ['unfulfilled' => 'Marked as not packed', 'packed' => 'Marked as packed', 'shipped' => 'Marked as shipped', 'delivered' => 'Marked as delivered',
            'rto' => 'Marked as returned to origin (RTO)', 'cancelled' => 'Order cancelled'][$status];
        Orders::event($id, 'status_' . $status, $label . ($status === 'shipped' ? ' - ' . ($courier !== '' ? $courier . ' ' : '') . $awb : '') . '.', $user);

        if ($status === 'delivered') {
            Orders::codDelivered($id, $user);              // COD balance collected: the order is fully paid
        }
        if ($status === 'cancelled') {
            \App\Services\Shiprocket::kick();               // also cancel it in Shiprocket (if it was sent and not picked up)
        }
        if ($status === 'cancelled') {                       // the customer must not be able to pay a cancelled order
            $l = PayLinks::byOrder($id);
            if ($l && $l['status'] !== 'paid' && $l['status'] !== 'cancelled') {
                PayLinks::cancel($id, $user);
            }
        }
        return ['status' => $status];
    }

    /** Deletes a placed order that has no money paid on it (paid orders are cancelled instead, so the records stay). Params: id */
    public function delete(array $in): array
    {
        Orders::ensure();
        $id = (int) ($in['id'] ?? 0);
        $o = Database::one('SELECT id, is_draft, amount_paid FROM orders WHERE id = ?', [$id]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        if ((float) $o['amount_paid'] > 0.004) {
            throw new ApiException('Money is already paid on this order, so it cannot be deleted. Cancel it instead.', 409);
        }
        PayLinks::ensure();
        \App\Services\Checkout::ensure();
        // A customer may be on the payment page right now: deleting would lose the order if they then pay.
        $busy = (int) Database::value(
            "SELECT COUNT(*) FROM checkout_attempts a JOIN pay_links l ON a.cart_token = CONCAT('paylink:', l.token)
             WHERE l.order_id = ? AND a.status = 'awaiting_payment' AND a.created_at > (NOW() - INTERVAL 30 MINUTE)",
            [$id]
        );
        if ($busy > 0) {
            throw new ApiException('The customer opened the payment link in the last 30 minutes and may be paying now. Cancel the link first, or try again later.', 409);
        }
        Database::execute('DELETE FROM pay_links WHERE order_id = ?', [$id]);
        Database::execute('DELETE FROM orders WHERE id = ?', [$id]);          // items and timeline go with it
        app_log('order #' . $id . ' deleted by ' . ((Auth::user()['name'] ?? '?')));
        return ['deleted' => true];
    }

    // ---------------------------------------------------------------- payment link

    /** The link of an order (address, status, WhatsApp text). Params: id */
    public function link(array $in): array
    {
        $l = PayLinks::info((int) ($in['id'] ?? 0));
        if (!$l) {
            throw new ApiException('This order has no payment link.', 404);
        }
        return $l;
    }

    /** Params: id */
    public function linkCancel(array $in): array
    {
        PayLinks::cancel((int) ($in['id'] ?? 0), Auth::user() ?? []);
        return PayLinks::info((int) $in['id']) ?? [];
    }

    /** Opens the same link again. Params: id, hours (24|48|72|168) */
    public function linkExtend(array $in): array
    {
        PayLinks::extend((int) ($in['id'] ?? 0), (int) ($in['hours'] ?? 48), Auth::user() ?? []);
        return PayLinks::info((int) $in['id']) ?? [];
    }

    /** The salesperson pressed "Send on WhatsApp". Params: id */
    public function linkSent(array $in): array
    {
        PayLinks::markSent((int) ($in['id'] ?? 0), Auth::user() ?? []);
        return PayLinks::info((int) $in['id']) ?? [];
    }

    // ---------------------------------------------------------------- settings (owner)

    public function settings(array $in): array
    {
        Orders::syncStaffSalespeople();
        $s = Orders::settings();
        return $s + [
            'gift' => \App\Services\GiftAddon::settings(),
            'gift_report' => \App\Services\GiftAddon::report(),
            'next_number' => Orders::nextNumber(),
            'salespeople' => array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'phone' => (string) $r['phone'], 'active' => (bool) $r['is_active']],
                Database::all('SELECT id, name, phone, is_active FROM salespeople ORDER BY is_active DESC, name')),
            'whatsapp' => array_map(static fn($r) => ['id' => (int) $r['id'], 'label' => (string) $r['label'], 'number' => (string) $r['number'], 'active' => (bool) $r['is_active']],
                Database::all('SELECT id, label, number, is_active FROM whatsapp_numbers ORDER BY is_active DESC, label')),
        ];
    }

    /** Params: prefix, start, prepaid_pct, staff_disc_max, staff_price, staff_custom, salespeople [{id?,name,phone,active}], whatsapp [{id?,label,number,active}] */
    public function settingsSave(array $in): array
    {
        Orders::ensure();
        $prefix = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($in['prefix'] ?? 'SS')) ?? '');
        if ($prefix === '' || strlen($prefix) > 6) {
            throw new ApiException('The order number prefix must be 1 to 6 letters, like TM.', 422);
        }
        $start = (int) ($in['start'] ?? 10001);
        if ($start < 1 || $start > 99999999) {
            throw new ApiException('The first order number is not valid.', 422);
        }
        $pct = (float) ($in['prepaid_pct'] ?? 2);
        if ($pct < 0 || $pct > 50) {
            throw new ApiException('The prepaid discount must be between 0 and 50 percent.', 422);
        }
        Orders::set('orders.prefix', $prefix);
        Orders::set('orders.start', (string) $start);
        Orders::set('orders.prepaid_pct', (string) $pct);
        if (array_key_exists('staff_disc_max', $in)) {          // what salespeople may do without the owner
            $max = trim((string) $in['staff_disc_max']) === '' ? 0.0 : (float) $in['staff_disc_max'];
            if ($max < 0 || $max > 10000000) {
                throw new ApiException('The discount limit for salespeople is not valid (leave it empty for no limit).', 422);
            }
            Orders::set('orders.staff_disc_max', (string) round($max, 2));
            Orders::set('orders.staff_price', !empty($in['staff_price']) ? '1' : '0');
            Orders::set('orders.staff_custom', !empty($in['staff_custom']) ? '1' : '0');
            app_log('staff order rights changed by ' . (Auth::user()['email'] ?? '?') . ': discount limit ' . ($max > 0 ? $max : 'none') . ', price ' . (!empty($in['staff_price']) ? 'yes' : 'no') . ', custom items ' . (!empty($in['staff_custom']) ? 'yes' : 'no'));
        }

        if (array_key_exists('gift_on', $in)) {                 // the complimentary perfume on payment links
            \App\Services\GiftAddon::saveSettings($in);
        }

        foreach (array_slice((array) ($in['salespeople'] ?? []), 0, 100) as $r) {
            $name = mb_substr(trim((string) ($r['name'] ?? '')), 0, 150);
            if ($name === '') {
                continue;
            }
            $phone = Orders::phone10((string) ($r['phone'] ?? ''));
            $act = !empty($r['active']) ? 1 : 0;
            if (!empty($r['id'])) {
                Database::execute('UPDATE salespeople SET name = ?, phone = ?, is_active = ? WHERE id = ?', [$name, $phone ?: null, $act, (int) $r['id']]);
            } else {
                Database::insert('salespeople', ['name' => $name, 'phone' => $phone ?: null, 'is_active' => $act]);
            }
        }
        foreach (array_slice((array) ($in['whatsapp'] ?? []), 0, 50) as $r) {
            $label = mb_substr(trim((string) ($r['label'] ?? '')), 0, 150);
            if ($label === '') {
                continue;
            }
            $num = Orders::phone10((string) ($r['number'] ?? ''));
            $act = !empty($r['active']) ? 1 : 0;
            if (!empty($r['id'])) {
                Database::execute('UPDATE whatsapp_numbers SET label = ?, number = ?, is_active = ? WHERE id = ?', [$label, $num ?: null, $act, (int) $r['id']]);
            } else {
                Database::insert('whatsapp_numbers', ['label' => $label, 'number' => $num ?: null, 'is_active' => $act]);
            }
        }
        return $this->settings([]);
    }
}