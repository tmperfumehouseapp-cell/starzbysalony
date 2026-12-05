<?php
/**
 * Orders: the staff-made orders (Orders > Create order).
 *   - tables / columns create themselves the first time (no SQL to run)
 *   - order numbers TM10001, TM10002 ... (never repeats, even with two people saving at once)
 *   - every rupee is worked out HERE, never trusted from the screen
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class Orders
{
    /** ship_address1 of an order the customer collects at the office (Create order > Office pickup): never sent to Shiprocket */
    public const PICKUP = 'OFFICE PICKUP';

    private const SCHEMA = '4';
    private static array $cfg = [];

    // ------------------------------------------------------------------ settings and tables

    public static function ensure(): void
    {
        if (self::get('orders.schema', '') === self::SCHEMA) {
            return;
        }
        Database::execute("CREATE TABLE IF NOT EXISTS salespeople (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT, name VARCHAR(150) NOT NULL, phone VARCHAR(20) NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS whatsapp_numbers (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT, label VARCHAR(150) NOT NULL, number VARCHAR(20) NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        foreach ([
            'is_draft'        => 'TINYINT(1) NOT NULL DEFAULT 0',
            'draft_json'      => 'MEDIUMTEXT NULL',
            'salesperson_id'  => 'INT UNSIGNED NULL',
            'whatsapp_number_id' => 'INT UNSIGNED NULL',
            'pay_mode'        => 'VARCHAR(20) NULL',
            'amount_paid'     => 'DECIMAL(12,2) NOT NULL DEFAULT 0',
            'payment_ref'     => 'VARCHAR(150) NULL',
            'discount_type'   => 'VARCHAR(30) NULL',
            'discount_reason' => 'VARCHAR(255) NULL',
            'created_by'      => 'INT UNSIGNED NULL',
            'tax_included'    => 'TINYINT(1) NULL',          // 1 = GST is inside the prices, 0 = GST was added on top (Settings > Taxes)
            // RTO re-ship (owner, 3 Dec 2026): the returned order this one sends again (its number, and its id when it is ours)
            'rto_of'          => 'VARCHAR(40) NULL',
            'rto_of_id'       => 'INT UNSIGNED NULL',
        ] as $col => $def) {
            self::addColumn('orders', $col, $def);
        }
        // a size only the sales team sells (Admin > Create order), never on the website: 'all' | 'admin' (owner, 30 Nov 2026)
        self::addColumn('product_variants', 'channel', "VARCHAR(10) NOT NULL DEFAULT 'all'");
        self::set('orders.schema', self::SCHEMA);
    }

    private static function addColumn(string $table, string $col, string $def): void
    {
        $has = (int) Database::value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $col]);
        if ($has === 0) {
            Database::execute("ALTER TABLE `$table` ADD COLUMN `$col` $def");
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        if (!array_key_exists($key, self::$cfg)) {
            try {
                $v = Database::value('SELECT svalue FROM site_settings WHERE skey = ?', [$key]);
            } catch (\Throwable) {
                $v = null;
            }
            self::$cfg[$key] = $v === null || $v === false ? null : (string) $v;
        }
        return self::$cfg[$key] ?? $default;
    }

    public static function set(string $key, string $value): void
    {
        Database::execute('INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', [$key, $value]);
        self::$cfg[$key] = $value;
    }

    /** prefix, first number, prepaid discount percent */
    public static function settings(): array
    {
        self::ensure();
        $prefix = strtoupper(preg_replace('/[^A-Za-z]/', '', self::get('orders.prefix', 'SS')) ?? '') ?: 'SS';
        return [
            'prefix'      => $prefix,
            'start'       => max(1, (int) self::get('orders.start', '10001')),
            'prepaid_pct' => max(0.0, min(50.0, (float) self::get('orders.prepaid_pct', '0'))),
            // What salespeople may do without the owner (Settings > Order numbers & staff). 0 = no limit.
            'staff_disc_max' => max(0.0, (float) self::get('orders.staff_disc_max', '0')),
            'staff_price'    => self::get('orders.staff_price', '1') === '1',
            'staff_custom'   => self::get('orders.staff_custom', '1') === '1',
            // COD / Paid - UPI or Bank / Pay later in Create order (owner, 26 Nov: off for now, only Payment link and Checkout link;
            // switched on again in Settings > Payments & checkout). Applies to everyone, the owner too. HRMS (API) orders are not touched.
            'direct_modes'   => self::get('orders.direct_modes', '0') === '1',
        ];
    }

    /**
     * Every active staff login (Settings > Team) is also a salesperson: a name missing from the salesperson list is added.
     * A salesperson the owner switched off stays off (only missing names are added).
     * @return int the salesperson id of the logged-in person (0 when none)
     */
    public static function syncStaffSalespeople(): int
    {
        self::ensure();
        try {
            foreach (Database::all("SELECT name FROM admin_users WHERE active = 1 AND role <> 'owner' AND TRIM(COALESCE(name, '')) <> ''") as $u) {
                $name = mb_substr(trim((string) $u['name']), 0, 150);
                if ((int) Database::value('SELECT COUNT(*) FROM salespeople WHERE LOWER(name) = LOWER(?)', [$name]) === 0) {
                    Database::insert('salespeople', ['name' => $name, 'is_active' => 1]);
                }
            }
            $me = trim((string) (\App\Core\Auth::user()['name'] ?? ''));
            return $me === '' ? 0 : (int) Database::value('SELECT id FROM salespeople WHERE is_active = 1 AND LOWER(name) = LOWER(?) ORDER BY id LIMIT 1', [$me]);
        } catch (\Throwable $e) {
            app_log('salespeople sync: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * SQL (for orders table alias $t): the order is real, i.e. NOT a staff order whose payment link was not paid yet
     * (nothing received and a link that is still open, expired or cancelled). Those wait in the "Awaiting payment" tab and
     * are not counted as orders or sales until the customer pays. The pay_links table must exist (PayLinks::ensure()).
     */
    public static function realSql(string $t = 'o'): string
    {
        return "NOT ($t.amount_paid <= 0 AND EXISTS (SELECT 1 FROM pay_links pl WHERE pl.order_id = $t.id AND pl.status <> 'paid'))";
    }

    /** A temporary number: a payment-link order waiting for its payment (LINK-<id>). */
    public static function isTempNumber(string $number): bool
    {
        return str_starts_with($number, 'LINK-');
    }

    /**
     * Give this order the next real order number (locked, so two orders never get the same one). Call inside a transaction.
     * The order date becomes now (for a payment link: the moment it was paid).
     */
    public static function takeNumber(int $id): string
    {
        $s = self::settings();
        Database::execute("INSERT INTO site_settings (skey, svalue) VALUES ('orders.counter', '0') ON DUPLICATE KEY UPDATE svalue = svalue");
        $n = self::nextCounter($s, true);
        $number = $s['prefix'] . $n;
        Database::execute('UPDATE orders SET order_number = ?, placed_at = NOW() WHERE id = ?', [$number, $id]);
        Database::execute("UPDATE site_settings SET svalue = ? WHERE skey = 'orders.counter'", [(string) $n]);
        self::$cfg['orders.counter'] = (string) $n;
        return $number;
    }

    /** The number the next order will get (only a preview; the real one is taken inside the save). */
    public static function nextNumber(): string
    {
        $s = self::settings();
        return $s['prefix'] . self::nextCounter($s, false);
    }

    private static function nextCounter(array $s, bool $lock): int
    {
        $sql = 'SELECT svalue FROM site_settings WHERE skey = ?' . ($lock ? ' FOR UPDATE' : '');
        $last = (int) Database::value($sql, ['orders.counter']);
        $max = 0;
        if ($last <= 0) {   // first time only: look at the numbers already there (e.g. imported orders) so none repeats
            $max = (int) Database::value('SELECT COALESCE(MAX(CAST(SUBSTRING(order_number, ?) AS UNSIGNED)), 0) FROM orders WHERE order_number REGEXP ?', [strlen($s['prefix']) + 1, '^' . $s['prefix'] . '[0-9]+$']);
        }
        return max($last, $max, $s['start'] - 1) + 1;
    }

    // ------------------------------------------------------------------ helpers

    public static function money(float $v): float
    {
        return round($v + 0.0000001, 2);
    }

    public static function inr(float $v): string
    {
        $neg = $v < 0;
        $n = abs($v);
        $int = (string) (int) floor($n);
        $dec = round($n - floor($n), 2);
        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);
        if ($rest !== '') {
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $last3 = $rest . ',' . $last3;
        }
        return ($neg ? '-' : '') . 'Rs. ' . $last3 . ($dec > 0 ? substr(number_format($dec, 2), 1) : '');
    }

    public static function phone10(string $raw): string
    {
        $d = preg_replace('/\D/', '', $raw) ?? '';
        if (strlen($d) === 12 && str_starts_with($d, '91')) {
            $d = substr($d, 2);
        } elseif (strlen($d) === 11 && str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }
        return $d;
    }

    private static function thumb(?string $img): ?string
    {
        $img = (string) $img;
        return $img !== '' && $img[0] === '/' ? (string) preg_replace('/\.webp$/', '-480.webp', $img) : null;
    }

    // ------------------------------------------------------------------ the maths

    /**
     * Works out every line and total from what the screen sent.
     * $strict = true when an order is really being created (then problems are errors, not hints).
     * @return array<string,mixed>
     */
    public static function calculate(array $in, bool $strict, bool $isOwner): array
    {
        self::ensure();
        $st = self::settings();
        $errors = [];
        $hints = [];
        $ownerNeeded = [];

        // ---- lines
        $lines = [];
        $subtotal = 0.0;
        foreach (array_slice((array) ($in['lines'] ?? []), 0, 100) as $l) {
            if (!is_array($l)) {
                continue;
            }
            $qty = max(1, min(999, (int) ($l['qty'] ?? 1)));
            $priceIn = isset($l['price']) && $l['price'] !== '' && $l['price'] !== null ? self::money((float) $l['price']) : null;
            if (!empty($l['variant_id'])) {
                $v = Database::one('SELECT v.id, v.product_id, v.title AS vtitle, v.sku, v.price, p.title AS ptitle, p.featured_image FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [(int) $l['variant_id']]);
                if (!$v) {
                    $errors[] = 'A product in this order is no longer in the catalogue. Remove it and add it again.';
                    continue;
                }
                $orig = self::money((float) $v['price']);
                $price = $priceIn ?? $orig;
                $title = (string) $v['ptitle'];
                $vt = (string) $v['vtitle'];
                $row = ['variant_id' => (int) $v['id'], 'product_id' => (int) $v['product_id'], 'title' => $title,
                    'variant_title' => $vt !== '' && $vt !== 'Default Title' ? $vt : null, 'sku' => $v['sku'] ?: null,
                    'thumb' => self::thumb($v['featured_image']), 'custom' => false];
            } else {
                $title = trim((string) ($l['title'] ?? ''));
                if ($title === '') {
                    $errors[] = 'A custom item needs a name.';
                    continue;
                }
                $orig = $price = $priceIn ?? 0.0;
                $row = ['variant_id' => null, 'product_id' => null, 'title' => mb_substr($title, 0, 300), 'variant_title' => null, 'sku' => null, 'thumb' => null, 'custom' => true];
            }
            if ($price < 0 || $price > 10000000) {
                $errors[] = 'A price is not valid.';
                continue;
            }
            $edited = abs($price - $orig) > 0.004;
            if ($edited && !$isOwner && !$st['staff_price']) {
                $ownerNeeded[] = 'changing the price of "' . $row['title'] . '"';
            }
            if ($row['custom'] && !$isOwner && !$st['staff_custom'] && !is_array($in['rto'] ?? null)) {   // RTO: an old product kept by name          // a custom item has no catalogue price to check against
                $ownerNeeded[] = 'adding the custom item "' . $row['title'] . '" (save it as a draft for the owner)';
            }
            $lt = self::money($price * $qty);
            $subtotal += $lt;
            $lines[] = $row + ['qty' => $qty, 'price' => $price, 'orig_price' => $orig, 'edited' => $edited, 'line_total' => $lt];
        }
        $subtotal = self::money($subtotal);
        if (!$lines) {
            $errors[] = 'Add at least one product.';
        }

        // ---- payment
        $pay = is_array($in['pay'] ?? null) ? $in['pay'] : [];
        $mode = in_array($pay['mode'] ?? '', ['cod', 'paid', 'later', 'link'], true) ? (string) $pay['mode'] : 'cod';
        $linkKind = in_array($pay['link_kind'] ?? '', ['full', 'advance', 'custom'], true) ? (string) $pay['link_kind'] : 'full';
        $rto = self::rtoOf($in);
        if ($rto !== null && $strict && $rto['again'] !== '') {     // one re-ship per returned order (also said by the API's preview)
            $errors[] = $rto['number'] . ' was already re-shipped as ' . $rto['again'] . '.';
        }
        if ($rto !== null && !($mode === 'cod' || ($mode === 'link' && $linkKind === 'full'))) {
            $errors[] = 'An RTO re-ship is COD (type the COD amount) or prepaid with a full payment link.';
        }
        if ($mode === 'link' && Gateways::active() === null) {
            $hints[] = 'Online payment is not switched on. Open Settings > Payments & checkout and choose a gateway first.';
            if ($strict) {
                $errors[] = 'Online payment is not switched on. Open Settings > Payments & checkout and choose a gateway first.';
            }
        }

        // ---- shipping and COD fee
        // Admin orders (owner, 26 Nov): the website's own rules, filled in by themselves from Settings > Payments & checkout:
        //   COD fee whenever money is collected on delivery (COD, advance / custom payment link), shipping when the products
        //   after the discount are under "Free shipping above". Locked for the team: only the owner can type other amounts.
        // Orders sent by HRMS through the API ('_fees' = 'typed') keep the amounts HRMS sends, as before (to be checked with HRMS).
        $apiFees = ($in['_fees'] ?? '') === 'typed';
        if (!$apiFees && !$st['direct_modes'] && in_array($mode, ['cod', 'paid', 'later'], true) && !($rto !== null && $mode === 'cod')) {
            $msg = 'COD, Paid - UPI / Bank and Pay later are switched off. Use a Payment link or a Checkout link (the owner can switch them on in Settings > Payments & checkout).';
            $hints[] = $msg;
            if ($strict) {
                $errors[] = $msg;
            }
        }
        $shipTyped = isset($in['shipping']) && $in['shipping'] !== '' && $in['shipping'] !== null;
        $feeTyped = isset($in['cod_fee']) && $in['cod_fee'] !== '' && $in['cod_fee'] !== null;
        $shipIn = max(0.0, min(100000.0, self::money((float) ($in['shipping'] ?? 0))));
        $feeIn = max(0.0, min(100000.0, self::money((float) ($in['cod_fee'] ?? 0))));
        $cs = Checkout::settings();
        $shipping = $shipIn;
        $codFee = $feeIn;
        $ownShip = $isOwner && $shipTyped;                    // the owner typed a shipping amount: it wins
        if ($apiFees) {
            if ($mode === 'link' && $linkKind === 'full') {
                $codFee = 0.0;
            } elseif ($mode === 'link' && $linkKind === 'advance' && !$feeTyped) {
                $codFee = (float) $cs['cod_fee'];
            }
        } else {
            $codDue = $mode === 'cod' || ($mode === 'link' && $linkKind !== 'full');
            $autoFee = $codDue && $cs['cod_on'] ? (float) $cs['cod_fee'] : 0.0;
            $codFee = $isOwner && $feeTyped ? $feeIn : $autoFee;
            if (!$isOwner && $feeTyped && abs($feeIn - $autoFee) > 0.004) {
                $hints[] = 'The COD charge is set by the owner (' . self::inr($autoFee) . ').';
            }
            if (!$isOwner && $shipTyped && $shipIn > 0) {
                $hints[] = 'The shipping charge is set by the owner (Settings > Payments & checkout).';
            }
            $shipping = $ownShip ? $shipIn : 0.0;              // the automatic one is worked out after the discount
        }

        // ---- discount
        $d = is_array($in['discount'] ?? null) ? $in['discount'] : [];
        $type = in_array($d['type'] ?? '', ['none', 'prepaid', 'amount', 'percent', 'coupon', 'final'], true) ? (string) $d['type'] : 'none';
        $val = (float) ($d['value'] ?? 0);
        $discount = 0.0;
        $label = '';
        $coupon = null;
        // the website's bundle deals (Discounts > Bundle deals), the same engine as the cart. Only when asked ($in['bundles']):
        // orders from the shop API / app (owner, 2 Dec 2026), so the app and the website charge the same. Create order is unchanged.
        $bundle = null;
        if (!empty($in['bundles']) && $lines) {
            $code0 = $type === 'coupon' ? strtoupper(trim((string) ($d['code'] ?? ''))) : '';
            $bundleCode = $code0 !== '' && Bundles::byCode($code0) !== null;
            $bl = [];
            foreach ($lines as $i => $l) {
                if (empty($l['variant_id'])) {
                    continue;
                }
                $vv = Database::one('SELECT v.option1, p.product_type FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [(int) $l['variant_id']]);
                $bl[] = ['key' => 'l' . $i, 'variant_id' => (int) $l['variant_id'], 'product_id' => (int) $l['product_id'], 'qty' => (int) $l['qty'],
                    'unit' => (int) round((float) $l['price'] * 100), 'option1' => (string) ($vv['option1'] ?? ''), 'product_type' => (string) ($vv['product_type'] ?? '')];
            }
            $bp = Bundles::price($bl, $bundleCode ? $code0 : '');
            if ((int) $bp['saving'] > 0) {
                $bundle = ['save' => self::money((int) $bp['saving'] / 100), 'label' => implode(', ', array_column($bp['applied'], 'title')) ?: 'Bundle price'];
            }
            if ($bundleCode) {                 // a bundle deal's own code: the bundle, not a coupon
                $type = 'none';
                if ($bundle === null) {
                    $errors[] = 'Add the bundle items to use the code ' . $code0 . '.';
                }
            }
        }
        switch ($type) {
            case 'prepaid':
                $label = 'Prepaid discount ' . rtrim(rtrim(number_format($st['prepaid_pct'], 2), '0'), '.') . '%';
                if ($mode === 'paid' || ($mode === 'link' && $linkKind === 'full')) {
                    $discount = self::money($subtotal * $st['prepaid_pct'] / 100);
                } else {
                    $hints[] = 'The prepaid discount applies when the payment is Paid, or a Payment link for the full amount.';
                }
                break;
            case 'amount':
                $label = 'Discount';
                $discount = min($subtotal, max(0.0, self::money($val)));
                break;
            case 'percent':
                $label = 'Discount ' . rtrim(rtrim(number_format($val, 2), '0'), '.') . '%';
                $discount = self::money($subtotal * max(0.0, min(100.0, $val)) / 100);
                break;
            case 'coupon':
                $code = strtoupper(trim((string) ($d['code'] ?? '')));
                $label = 'Coupon ' . $code;
                if ($code === '') {
                    $hints[] = 'Type a coupon code.';
                    break;
                }
                $c = self::coupon($code, $subtotal);
                if (isset($c['error'])) {
                    $errors[] = $c['error'];
                    $hints[] = $c['error'];
                    break;
                }
                $coupon = $c;
                $discount = min($subtotal, $c['amount']);
                if ($c['free_shipping']) {
                    $shipping = 0.0;
                }
                break;
            case 'final':
                $label = 'Discount (final amount)';
                $gross = $subtotal + $shipping + $codFee;
                if ($val <= 0) {
                    $hints[] = 'Type the final total the customer should pay.';
                } elseif ($val > $gross + 0.004) {
                    $errors[] = 'The final amount is higher than the total of the products.';
                } else {
                    $discount = min($subtotal, self::money($gross - $val));
                }
                break;
        }
        if ($bundle !== null) {
            if ($type === 'none') {
                $discount = min($subtotal, $bundle['save']);
                $label = $bundle['label'];
                $type = 'bundle';
            } elseif ($type === 'coupon' && $coupon !== null) {
                if (Bundles::stackCoupons()) {         // the website allows a coupon on top of a bundle: the same here
                    $c2 = self::coupon((string) $coupon['code'], max(0.0, $subtotal - $bundle['save']));
                    $discount = min($subtotal, $bundle['save'] + (float) ($c2['amount'] ?? 0));
                    $label = $bundle['label'] . ' + ' . $label;
                } else {
                    $errors[] = 'This coupon cannot be used together with the bundle price (the bundle price is already lower).';
                    $hints[] = 'Remove the coupon: the bundle price is applied.';
                    $discount = min($subtotal, $bundle['save']);
                    $label = $bundle['label'];
                    $coupon = null;
                    $type = 'bundle';
                }
            }
        }
        // RTO: the COD amount the team types may be lower than the new total by what the customer already paid on the returned order
        $rtoAllow = $rto !== null && $type === 'final' ? $rto['paid'] : 0.0;
        if ($rto !== null && ($type !== 'final' || $val <= 0)) {
            $errors[] = $mode === 'link' ? 'Type the amount the customer pays on the link for this RTO re-ship.' : 'Type the COD amount (what the courier collects) for this RTO re-ship.';
        }
        if (in_array($type, ['amount', 'percent', 'final'], true) && $st['staff_disc_max'] > 0 && $discount > $st['staff_disc_max'] + $rtoAllow + 0.004 && !$isOwner) {
            $ownerNeeded[] = 'a discount above ' . self::inr($st['staff_disc_max']);
        }
        // automatic shipping (admin orders): the website's rule, on the products after the discount
        if (!$apiFees && !$ownShip) {
            // office pickup (owner, 28 Nov 2026): the customer collects it at the office, so no shipping charge
            $fee = !empty($in['address']['pickup']) ? 0.0 : (float) $cs['ship_fee'];
            $from = (float) $cs['ship_from'];
            $freeCode = (bool) ($coupon['free_shipping'] ?? false);
            if ($type === 'final' && $val > 0 && $val <= $subtotal + $fee + $codFee + 0.004) {
                // the final total the person typed stays the total: the shipping is taken out of it when the products end up under the limit
                $goods = $val - $codFee;
                $shipping = $fee > 0 && !$freeCode && $goods < $from && $goods - $fee > 0 ? $fee : 0.0;
                $discount = min($subtotal, max(0.0, self::money($subtotal - ($goods - $shipping))));
            } else {
                $after = $subtotal - $discount;
                $shipping = $fee > 0 && !$freeCode && $after > 0 && $after < $from ? $fee : 0.0;
            }
            if ($shipping > 0) {
                $hints[] = 'Shipping ' . self::inr($shipping) . ': the products are under ' . self::inr($from) . ' (free shipping above ' . self::inr($from) . ').';
            }
        }
        $discount = self::money($discount);

        // GST (Settings > Taxes): per line after the order discount; added to the total only when prices exclude GST
        $g = Gst::lines(array_map(static fn($l) => ['product_id' => $l['product_id'], 'amount' => $l['line_total'] * 100], $lines), $discount * 100);
        foreach ($lines as $i => $l) {
            $lines[$i] += ['gst_rate' => $g['lines'][$i]['rate'], 'hsn' => $g['lines'][$i]['hsn']];
        }
        $tax = self::money($g['total'] / 100);
        $taxAdded = $g['on'] && !$g['included'] ? $tax : 0.0;
        $total = self::money(max(0.0, $subtotal - $discount + $shipping + $codFee + $taxAdded));

        // ---- payment link: how much the customer pays on the link
        $linkAmount = 0.0;
        if ($mode === 'link') {
            if ($total <= 0) {
                $errors[] = 'The total is zero, there is nothing to collect on a link.';
            } elseif ($linkKind === 'full') {
                $linkAmount = $total;
            } elseif ($linkKind === 'advance') {
                $goods = max(0.0, $total - $codFee);
                $linkAmount = min($total, max(1.0, round($goods * Checkout::settings()['cod_pct'] / 100)));
            } else {
                $want = self::money((float) ($pay['link_amount'] ?? 0));
                if ($want <= 0) {
                    $hints[] = 'Type the amount the customer should pay on the link.';
                    if ($strict) {
                        $errors[] = 'Type the amount the customer should pay on the link.';
                    }
                } elseif ($want > $total + 0.004) {
                    $errors[] = 'The link amount is more than the order total.';
                } elseif ($want < 1) {
                    $errors[] = 'The link amount must be at least Rs. 1.';
                } else {
                    $linkAmount = min($total, $want);
                }
            }
            $linkAmount = self::money($linkAmount);
        }

        // ---- money received
        $recvIn = $mode === 'link' ? '' : ($pay['received'] ?? '');
        if ($mode === 'paid') {
            $received = $recvIn === '' || $recvIn === null ? $total : self::money((float) $recvIn);
        } else {
            $received = $recvIn === '' || $recvIn === null ? 0.0 : self::money((float) $recvIn);
        }
        if ($received < 0) {
            $received = 0.0;
        }
        if ($received > $total + 0.004) {
            $errors[] = 'The amount received is more than the order total.';
        }
        if ($mode === 'paid' && $received <= 0 && $total > 0) {
            $errors[] = 'Enter the amount received.';
        }
        $balance = self::money(max(0.0, $total - $received));
        $status = $total > 0 && $received >= $total - 0.004 ? 'paid' : 'pending';

        // ---- who and where (only checked when really creating)
        $cust = is_array($in['customer'] ?? null) ? $in['customer'] : [];
        $adr = is_array($in['address'] ?? null) ? $in['address'] : [];
        $phone = self::phone10((string) ($cust['phone'] ?? ''));
        if ($strict) {
            if (!preg_match('/^[6-9]\d{9}$/', $phone)) {
                $errors[] = 'Enter a 10 digit mobile number for the customer.';
            }
            if (trim((string) ($adr['name'] ?? '')) === '') {
                $errors[] = 'Enter the customer name for the shipping address.';
            }
            if ($mode === 'link') {
                // the customer checks and completes the address on the link page, so staff only need the name and the number
                $pin = trim((string) ($adr['pincode'] ?? ''));
                if ($pin !== '' && !preg_match('/^\d{6}$/', $pin)) {
                    $errors[] = 'The pincode must be 6 digits (or leave it empty, the customer fills it in).';
                }
            } elseif (empty($adr['pickup'])) {                  // office pickup needs no address
                if (trim((string) ($adr['line1'] ?? '')) === '' || trim((string) ($adr['city'] ?? '')) === '' || trim((string) ($adr['state'] ?? '')) === '') {
                    $errors[] = 'Enter the full shipping address (address, city and state).';
                }
                if (!preg_match('/^\d{6}$/', trim((string) ($adr['pincode'] ?? '')))) {
                    $errors[] = 'Enter a 6 digit pincode.';
                }
            }
            $sp = (int) ($in['salesperson_id'] ?? 0);
            // a customer's own order from the shop app has no salesperson (API keys with "Customers: app login" only)
            if (($sp > 0 || empty($in['salesperson_optional'])) && ($sp <= 0 || !Database::value('SELECT COUNT(*) FROM salespeople WHERE id = ? AND is_active = 1', [$sp]))) {
                $errors[] = 'Choose the salesperson.';
            }
            if ($ownerNeeded) {
                $errors[] = 'Only the owner can do this: ' . implode(' and ', array_unique($ownerNeeded)) . '.';
            }
        }

        return [
            'lines' => $lines, 'subtotal' => $subtotal, 'discount' => $discount, 'discount_label' => $label, 'discount_type' => $type,
            'shipping' => $shipping, 'cod_fee' => $codFee, 'total' => $total, 'received' => $received, 'balance' => $balance,
            'payment_status' => $status, 'pay_mode' => $mode, 'owner_needed' => array_values(array_unique($ownerNeeded)),
            'tax' => $tax, 'tax_added' => $taxAdded, 'tax_included' => $g['on'] && $g['included'],
            'errors' => array_values(array_unique($errors)), 'hints' => $hints, 'coupon' => $coupon,
            'items_count' => array_sum(array_column($lines, 'qty')), 'prepaid_pct' => $st['prepaid_pct'],
            'link_kind' => $linkKind, 'link_amount' => $linkAmount, 'link_later' => $mode === 'link' ? self::money(max(0.0, $total - $linkAmount)) : 0.0,
            'rto' => $rto,
        ];
    }

    /**
     * RTO re-ship (owner, 3 Dec 2026): Orders > RTO re-ship opens Create order with a returned order, the team fixes the perfumes
     * and the address, types the COD amount and creates a NEW order that goes to Shiprocket marked "RTO RE-SHIP".
     * $in['rto'] = ['id' => a returned order of this website] or, from HRMS through the API, ['number' => 'WM/00302' or 'TM10174',
     * 'paid_before' => advance the customer paid on it]. Returns null when this is a normal order. id = 0: the returned order is not ours (HRMS).
     * @return array{id:int,number:string,paid:float,again:string}|null
     */
    public static function rtoOf(array $in): ?array
    {
        $r = $in['rto'] ?? null;
        if (!is_array($r)) {
            return null;
        }
        PayLinks::ensure();                                     // LIVE_RESHIP reads pay_links
        $o = null;
        if ((int) ($r['id'] ?? 0) > 0) {
            $o = Database::one('SELECT id, order_number, amount_paid, is_draft FROM orders WHERE id = ?', [(int) $r['id']]);
        } elseif (trim((string) ($r['number'] ?? '')) !== '') {
            $num = mb_substr(trim((string) $r['number']), 0, 40);
            $o = Database::one('SELECT id, order_number, amount_paid, is_draft FROM orders WHERE order_number = ? AND is_draft = 0', [$num]);
            if (!$o) {                                          // an HRMS order (WM/...): only its number is known here
                $again = (string) Database::value('SELECT order_number FROM orders WHERE ' . self::RTO_KEY_SQL . ' = ? AND is_draft = 0' . self::LIVE_RESHIP . ' ORDER BY id DESC LIMIT 1', [self::rtoKey($num)]);
                return ['id' => 0, 'number' => $num, 'paid' => self::money(max(0.0, (float) ($r['paid_before'] ?? 0))), 'again' => $again];
            }
        }
        if (!$o || (int) $o['is_draft'] === 1) {
            return null;
        }
        $again = (string) Database::value('SELECT order_number FROM orders WHERE (rto_of_id = ? OR ' . self::RTO_KEY_SQL . ' = ?) AND is_draft = 0' . self::LIVE_RESHIP . ' ORDER BY id DESC LIMIT 1', [(int) $o['id'], self::rtoKey((string) $o['order_number'])]);
        return ['id' => (int) $o['id'], 'number' => (string) $o['order_number'], 'paid' => self::money((float) $o['amount_paid']), 'again' => $again];
    }

    /** A prepaid re-ship whose payment link expired or was cancelled unpaid does not block a new re-ship of the same order. */
    private const LIVE_RESHIP = " AND NOT (pay_mode = 'link' AND payment_status <> 'paid' AND amount_paid <= 0 AND order_number LIKE 'LINK-%'"
        . " AND EXISTS (SELECT 1 FROM pay_links pl WHERE pl.order_id = orders.id AND (pl.status = 'cancelled' OR pl.expires_at < NOW())))";

    /** "WM/00302", "wm-00302" and "#WM-00302" are the same returned order (HRMS writes it with a dash or a slash). */
    public const RTO_KEY_SQL = "REPLACE(UPPER(rto_of), '/', '-')";

    public static function rtoKey(string $number): string
    {
        return str_replace('/', '-', strtoupper(ltrim(trim($number), '#')));
    }

    /** @return array{amount?:float,free_shipping?:bool,error?:string,code?:string} */
    private static function coupon(string $code, float $subtotal): array
    {
        $c = Database::one('SELECT * FROM discounts WHERE code = ? AND is_active = 1', [$code]);
        if (!$c || ($c['starts_at'] !== null && strtotime((string) $c['starts_at']) > time()) || ($c['ends_at'] !== null && strtotime((string) $c['ends_at']) < time())) {
            return ['error' => 'This coupon code is not valid.'];
        }
        if ($c['max_uses'] !== null && (int) $c['used_count'] >= (int) $c['max_uses']) {
            return ['error' => 'This coupon has been used up.'];
        }
        if ($c['min_subtotal'] !== null && $subtotal + 0.004 < (float) $c['min_subtotal']) {
            return ['error' => 'This coupon needs an order of at least ' . self::inr((float) $c['min_subtotal']) . '.'];
        }
        $amt = match ((string) $c['type']) {
            'percent' => self::money($subtotal * (float) $c['value'] / 100),
            'fixed'   => self::money((float) $c['value']),
            default   => 0.0,
        };
        if ((string) $c['type'] === 'bxgy') {
            return ['error' => 'This coupon type is not supported in Create order yet.'];
        }
        return ['code' => $code, 'amount' => $amt, 'free_shipping' => (string) $c['type'] === 'free_shipping'];
    }

    // ------------------------------------------------------------------ saving

    /**
     * Saves a draft, or creates the real order (draft = false).
     * @return array{id:int,number:string,draft:bool,link?:bool}
     */
    public static function save(array $in, bool $draft, array $user): array
    {
        self::ensure();
        $isOwner = ($user['role'] ?? '') === 'owner';
        $id = (int) ($in['id'] ?? 0);
        if ($id > 0) {
            $row = Database::one('SELECT id, is_draft FROM orders WHERE id = ?', [$id]);
            if (!$row) {
                throw new ApiException('This draft was not found. It may have been deleted.', 404);
            }
            if (!(int) $row['is_draft']) {
                throw new ApiException('This order is already created and cannot be edited here.', 409);
            }
        }
        if (($in['pay']['mode'] ?? '') === 'link') {
            PayLinks::ensure();                                 // creates its table now (not inside the transaction below)
        }
        if (!$draft) {
            try {
                ShipAsk::ensure();                              // its table too ("tap OK to send the AWB" notification)
            } catch (\Throwable $e) {
                app_log('ship ask ensure: ' . $e->getMessage());
            }
        }
        $c = self::calculate($in, !$draft, $isOwner);
        if (!$draft && $c['errors']) {
            throw new ApiException(implode(' ', $c['errors']), 422);
        }

        $cust = is_array($in['customer'] ?? null) ? $in['customer'] : [];
        $adr = is_array($in['address'] ?? null) ? $in['address'] : [];
        $phone = self::phone10((string) ($cust['phone'] ?? ''));
        $email = trim((string) ($cust['email'] ?? ''));
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
        $payMode = $c['pay_mode'];
        $isLink = $payMode === 'link' && !$draft;

        return Database::transaction(function () use ($in, $draft, $user, $c, $id, $cust, $adr, $phone, $email, $payMode, $isLink): array {
            $customerId = null;
            if (!$draft) {
                $customerId = self::upsertCustomer($phone, (string) ($adr['name'] ?? $cust['name'] ?? ''), $email);
            }
            $state = json_encode(self::cleanState($in), JSON_UNESCAPED_UNICODE);
            $data = [
                'customer_id' => $customerId, 'email' => $email, 'phone' => $phone !== '' ? $phone : null,
                'ship_name' => mb_substr(trim((string) ($adr['name'] ?? '')), 0, 255) ?: null,
                'ship_address1' => !empty($adr['pickup']) ? self::PICKUP : (mb_substr(trim((string) ($adr['line1'] ?? '')), 0, 500) ?: null),
                'ship_address2' => !empty($adr['pickup']) ? 'The customer collects the order at our office' : (mb_substr(trim((string) ($adr['line2'] ?? '')), 0, 500) ?: null),
                'ship_city' => !empty($adr['pickup']) ? null : (mb_substr(trim((string) ($adr['city'] ?? '')), 0, 150) ?: null),
                'ship_state' => !empty($adr['pickup']) ? null : (mb_substr(trim((string) ($adr['state'] ?? '')), 0, 150) ?: null),
                'ship_pincode' => !empty($adr['pickup']) ? null : (mb_substr(trim((string) ($adr['pincode'] ?? '')), 0, 12) ?: null),
                'subtotal' => $c['subtotal'], 'discount_total' => $c['discount'], 'shipping_total' => $c['shipping'], 'cod_fee' => $c['cod_fee'],
                'total' => $c['total'], 'discount_code' => $c['coupon']['code'] ?? null,
                'tax_total' => $c['tax'], 'tax_included' => $c['tax_added'] > 0 ? 0 : 1,
                'payment_method' => $payMode === 'cod' || ($payMode === 'link' && $c['link_later'] > 0.004) ? 'cod' : 'prepaid', 'payment_status' => $c['payment_status'],
                'pay_mode' => $payMode, 'amount_paid' => $c['received'],
                'payment_ref' => mb_substr(trim((string) ($in['pay']['ref'] ?? '')), 0, 150) ?: null,
                'discount_type' => $c['discount_type'] === 'none' ? null : $c['discount_type'],
                'discount_reason' => mb_substr(trim((string) ($in['discount']['reason'] ?? '')), 0, 255) ?: ($c['discount_type'] === 'bundle' ? mb_substr((string) $c['discount_label'], 0, 255) : null),
                'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 2000) ?: null,
                'salesperson_id' => (int) ($in['salesperson_id'] ?? 0) ?: null,
                'whatsapp_number_id' => (int) ($in['whatsapp_number_id'] ?? 0) ?: null,
                'source' => 'admin', 'is_draft' => $draft ? 1 : 0, 'draft_json' => $draft ? $state : null,
                'created_by' => (int) ($user['id'] ?? 0) ?: null,
                'rto_of' => $c['rto']['number'] ?? null, 'rto_of_id' => ($c['rto']['id'] ?? 0) ?: null,
            ];
            if ($c['rto'] !== null && $data['discount_reason'] === null) {
                $data['discount_reason'] = 'RTO re-ship of ' . $c['rto']['number'];
            }

            if ($id <= 0) {
                $data['order_number'] = 'DRAFT-' . bin2hex(random_bytes(5));
                $id = Database::insert('orders', $data);
            } else {
                Database::execute('UPDATE orders SET ' . implode(', ', array_map(static fn($k) => "`$k` = ?", array_keys($data))) . ' WHERE id = ?', [...array_values($data), $id]);
            }

            if ($draft) {
                $number = 'DRAFT-' . $id;
                Database::execute('UPDATE orders SET order_number = ? WHERE id = ?', [$number, $id]);
                return ['id' => $id, 'number' => $number, 'draft' => true];
            }

            // the real order takes the next number. A payment-link order first gets LINK-<id>: its TM number comes when the
            // customer pays (PayLinks::settle), so unpaid links never leave gaps between the real order numbers
            if ($isLink) {
                $number = 'LINK-' . $id;
                Database::execute('UPDATE orders SET order_number = ?, placed_at = NOW() WHERE id = ?', [$number, $id]);
            } else {
                $number = self::takeNumber($id);
            }

            Database::execute('DELETE FROM order_items WHERE order_id = ?', [$id]);
            foreach ($c['lines'] as $l) {
                Database::insert('order_items', [
                    'order_id' => $id, 'product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'title' => $l['title'],
                    'variant_title' => $l['variant_title'], 'sku' => $l['sku'], 'quantity' => $l['qty'], 'price' => $l['price'], 'discount' => 0,
                    'hsn_code' => ($l['hsn'] ?? '') !== '' ? $l['hsn'] : null, 'gst_rate' => $l['gst_rate'] ?? null,
                    'properties_json' => json_encode(['original_price' => $l['orig_price'], 'edited' => $l['edited'], 'custom' => $l['custom']]),
                ]);
            }
            $sp = Database::value('SELECT name FROM salespeople WHERE id = ?', [(int) ($data['salesperson_id'] ?? 0)]);
            if ($isLink) {
                // counts and coupon use are added when the customer pays (PayLinks::settle)
                $hours = (int) ($in['pay']['link_hours'] ?? 48);
                PayLinks::create($id, $c['link_kind'], (int) round($c['link_amount'] * 100), (int) round($c['total'] * 100), $hours, $user);
                self::event($id, 'created', 'Created by ' . ($user['name'] ?? 'admin') . ($sp ? ' for ' . $sp : '') . '. Total ' . self::inr($c['total']) . '. Payment link for ' . self::inr($c['link_amount']) . ($c['link_later'] > 0.004 ? ', balance ' . self::inr($c['link_later']) . ' on delivery' : '') . '.', $user);
                if ($c['rto'] !== null) {                       // prepaid RTO re-ship: goes to Shiprocket once the customer pays
                    self::event($id, 'note', 'RTO re-ship of ' . $c['rto']['number'] . '. Prepaid: payment link ' . self::inr($c['link_amount']) . '.', $user);
                    if ($c['rto']['id'] > 0) {
                        self::event($c['rto']['id'], 'note', 'Re-shipped as ' . $number . ' (RTO, prepaid link ' . self::inr($c['link_amount']) . ').', $user);
                    }
                }
                return ['id' => $id, 'number' => $number, 'draft' => false, 'link' => true];
            }
            Checkout::takeStock($id);               // a direct staff order (paid or COD) is a sale: take the bottles out of stock
            if ($customerId) {
                Database::execute('UPDATE customers SET orders_count = orders_count + 1, total_spent = total_spent + ? WHERE id = ?', [$c['total'], $customerId]);
            }
            if ($c['coupon']) {
                Database::execute('UPDATE discounts SET used_count = used_count + 1 WHERE code = ?', [$c['coupon']['code']]);
            }
            self::event($id, 'created', 'Created by ' . ($user['name'] ?? 'admin') . ($sp ? ' for ' . $sp : '') . '. Total ' . self::inr($c['total']) . ', ' . strtoupper($payMode) . ($c['received'] > 0 ? ', received ' . self::inr($c['received']) : '') . '.', $user);
            if ($c['rto'] !== null) {
                self::event($id, 'note', 'RTO re-ship of ' . $c['rto']['number'] . '. COD ' . self::inr($c['total']) . '.', $user);
                if ($c['rto']['id'] > 0) {
                    self::event($c['rto']['id'], 'note', 'Re-shipped as ' . $number . ' (RTO). COD ' . self::inr($c['total']) . '.', $user);
                }
            }
            Shiprocket::kick();
            ShipAsk::queue($id, (int) ($user['id'] ?? 0));      // the creator's phone: "tap OK to send the AWB"
            return ['id' => $id, 'number' => $number, 'draft' => false];
        });
    }

    /** keep only what the screen needs to come back to a draft */
    private static function cleanState(array $in): array
    {
        $keep = ['id', 'lines', 'customer', 'address', 'salesperson_id', 'whatsapp_number_id', 'discount', 'shipping', 'cod_fee', 'pay', 'note', 'rto'];
        $out = array_intersect_key($in, array_flip($keep));
        $out['lines'] = array_slice(array_values(array_filter((array) ($out['lines'] ?? []), 'is_array')), 0, 100);
        return $out;
    }

    private static function upsertCustomer(string $phone, string $name, ?string $email): int
    {
        $id = (int) Database::value("SELECT id FROM customers WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? ORDER BY id LIMIT 1", [$phone]);
        if ($id > 0) {
            return $id;
        }
        $parts = preg_split('/\s+/', trim($name), 2) ?: [''];
        if ($email !== null && Database::value('SELECT COUNT(*) FROM customers WHERE email = ?', [$email])) {
            $email = null;
        }
        return Database::insert('customers', ['phone' => $phone, 'first_name' => mb_substr($parts[0] ?? '', 0, 150) ?: null, 'last_name' => mb_substr($parts[1] ?? '', 0, 150) ?: null, 'email' => $email]);
    }

    /**
     * A COD order was delivered: the courier collected the balance, so the order is fully paid now.
     * Called when the status becomes Delivered (admin, Shiprocket tracking, API). Does nothing for paid or non-COD orders.
     */
    public static function codDelivered(int $orderId, array $user): void
    {
        $o = Database::one('SELECT total, amount_paid, payment_status, payment_method, pay_mode, fulfillment_status FROM orders WHERE id = ?', [$orderId]);
        if (!$o || $o['fulfillment_status'] !== 'delivered' || $o['payment_status'] === 'paid'
            || ($o['payment_method'] !== 'cod' && $o['pay_mode'] !== 'cod')) {
            return;
        }
        $due = self::money((float) $o['total'] - (float) $o['amount_paid']);
        if ($due <= 0.004) {
            return;
        }
        $done = Database::execute("UPDATE orders SET amount_paid = total, payment_status = 'paid' WHERE id = ? AND payment_status <> 'paid'", [$orderId]);
        if ($done === 1) {
            Database::insert('order_payments', ['order_id' => $orderId, 'gateway' => 'cod', 'amount' => $due, 'status' => 'collected']);
            self::event($orderId, 'cod_collected', 'COD ' . self::inr($due) . ' collected by the courier on delivery. Order fully paid.', $user);
        }
    }

    public static function event(int $orderId, string $event, string $detail, array $user): void
    {
        Database::insert('order_events', ['order_id' => $orderId, 'event' => $event, 'detail' => mb_substr($detail, 0, 2000), 'created_by' => mb_substr((string) ($user['name'] ?? ''), 0, 100) ?: null]);
    }

    // ------------------------------------------------------------------ WhatsApp message

    /** The message the salesperson sends to the customer, and the number to send it to. */
    public static function whatsapp(array $o, array $items): array
    {
        $lines = [];
        foreach ($items as $i) {
            $lines[] = '- ' . $i['title'] . ($i['variant_title'] ? ' (' . $i['variant_title'] . ')' : '') . ' x ' . $i['quantity'] . ' = ' . self::inr((float) $i['price'] * (int) $i['quantity']);
        }
        $total = (float) $o['total'];
        $paid = (float) $o['amount_paid'];
        $text = 'Hello ' . trim((string) ($o['ship_name'] ?: 'there')) . ", your order *" . $o['order_number'] . "* is confirmed.\n\n"
            . implode("\n", $lines) . "\n\n"
            . ((float) $o['discount_total'] > 0 ? 'Discount: -' . self::inr((float) $o['discount_total']) . "\n" : '')
            . ((float) $o['shipping_total'] > 0 ? 'Shipping: ' . self::inr((float) $o['shipping_total']) . "\n" : '')
            . ((float) $o['cod_fee'] > 0 ? 'COD fee: ' . self::inr((float) $o['cod_fee']) . "\n" : '')
            . '*Total: ' . self::inr($total) . "*\n"
            . ($paid > 0 ? 'Paid: ' . self::inr($paid) . "\n" : '')
            . ($total - $paid > 0.004 ? 'Balance to pay on delivery: ' . self::inr($total - $paid) . "\n" : '');
        if (!empty($o['tracking_url'])) {
            $text .= "\nTrack your parcel: " . $o['tracking_url'] . "\n";
        } elseif (!empty($o['awb'])) {
            $text .= "\nTracking ID: " . $o['awb'] . "\n";
        }
        $text .= "\nThank you for shopping with TM Perfume House.";
        $p = self::phone10((string) $o['phone']);
        return ['phone' => strlen($p) === 10 ? '91' . $p : '', 'text' => $text];
    }
}