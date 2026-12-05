<?php
/**
 * Checkout: everything behind the public /checkout page.
 *
 *   quote()    the price breakdown for the visitor's cart (bundle prices, coupon, COD fee, 30% advance). Worked out HERE,
 *              the browser only shows it.
 *   place()    checks the form, saves a "checkout attempt" and starts the payment with the gateway.
 *   confirm()  called when the gateway says "paid": only now the real order is created (so unpaid tries never use up
 *              an order number like TM10005 and never appear in Orders).
 *
 * Money in here is in PAISE (integers) until it is written into the orders table (rupees).
 * Tables create themselves the first time (no SQL to run).
 *
 * The rules (change them in Settings > Payments & checkout):
 *   - online payment: customer pays the full amount, no discount for paying online, no COD fee
 *   - cash on delivery: customer pays 30% now online, the rest on delivery, plus a Rs 100 COD fee
 *   - shipping: free from "Free shipping above" (Online Store > Facts & numbers, ₹999); below it the shipping charge
 *     (Payments & checkout, ₹100). The COD fee is added on top for Cash on delivery.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Theme\Cart;

final class Checkout
{
    private const SCHEMA = '1';
    private static bool $ready = false;

    // ------------------------------------------------------------------ tables + settings

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Orders::ensure();
        if (Orders::get('checkout.schema', '') !== self::SCHEMA) {
            Database::execute("CREATE TABLE IF NOT EXISTS checkout_attempts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                token CHAR(32) NOT NULL,
                cart_token CHAR(40) NOT NULL,
                phone VARCHAR(15) NULL,
                name VARCHAR(200) NULL,
                method VARCHAR(10) NOT NULL DEFAULT 'online',
                total INT UNSIGNED NOT NULL DEFAULT 0,
                pay_now INT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(20) NOT NULL DEFAULT 'awaiting_payment',
                order_id BIGINT UNSIGNED NULL,
                gateway VARCHAR(30) NULL,
                gateway_ref VARCHAR(120) NULL,
                snap_hash CHAR(32) NULL,
                snapshot MEDIUMTEXT NULL,
                ip VARCHAR(45) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_attempt_token (token),
                KEY idx_attempt_cart (cart_token, status),
                KEY idx_attempt_ip (ip, created_at),
                KEY idx_attempt_status (status, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Orders::set('checkout.schema', self::SCHEMA);
        }
        self::$ready = true;
    }

    /** @return array<string,mixed> */
    public static function settings(): array
    {
        return [
            'gateway'     => Orders::get('checkout.gateway', 'none'),
            'staff_gateway' => Orders::get('checkout.staff_gateway', 'none'),
            'cod_on'      => Orders::get('checkout.cod_on', '1') === '1',
            'cod_pct'     => max(1.0, min(100.0, (float) Orders::get('checkout.cod_pct', '30'))),
            'cod_fee'     => max(0, (int) round((float) Orders::get('checkout.cod_fee', '100'))),
            'eta_local'   => max(1, (int) Orders::get('checkout.eta_local', '3')),
            'eta_rest'    => max(1, (int) Orders::get('checkout.eta_rest', '6')),
            'support_wa'  => preg_replace('/\D/', '', Orders::get('checkout.support_wa', '')) ?? '',
            'cod_block'   => Orders::get('checkout.cod_block', ''),
            'otp'         => self::otpMode(),
            'ship_fee'    => max(0, (int) round((float) Orders::get('checkout.ship_fee', '100'))),
            'ship_from'   => self::freeShippingFrom(),
            'direct_modes' => Orders::get('orders.direct_modes', '0') === '1',      // Create order: COD / Paid / Pay later allowed
        ];
    }

    /** "Free shipping above" in rupees (Online Store > Facts & numbers), 999 when not set. */
    public static function freeShippingFrom(): int
    {
        try {
            $v = StoreFacts::map()['free_shipping_above'] ?? 999;
        } catch (\Throwable) {
            $v = 999;
        }
        return is_numeric($v) ? max(0, (int) round((float) $v)) : 999;
    }

    /** OTP at checkout: off | cod (only for Cash on delivery) | all (every order). */
    public static function otpMode(): string
    {
        $m = Orders::get('checkout.otp', 'off');
        return in_array($m, ['off', 'cod', 'all'], true) ? $m : 'off';
    }

    /** Does this payment method need a number verified by OTP? */
    public static function otpNeeded(string $method): bool
    {
        $m = self::otpMode();
        return $m === 'all' || ($m === 'cod' && $method === 'cod');
    }

    /** The number this browser verified (in the last 30 days), or ''. */
    public static function verifiedPhone(): string
    {
        $me = CustomerAuth::me();
        return $me && CustomerAuth::verifiedFor($me['phone']) ? $me['phone'] : '';
    }

    /**
     * After the OTP: the last delivery addresses of this number (newest first, no repeats), from past orders
     * (also the ones copied from Shopify). Only for the number verified in this browser.
     */
    public static function savedAddresses(): array
    {
        $phone = self::verifiedPhone();
        return $phone === '' ? [] : self::addressesFor($phone);
    }

    /** The last 4 different addresses this mobile number (10 digits) ordered to. Only for a number that was checked by OTP. */
    public static function addressesFor(string $phone): array
    {
        $out = [];
        $seen = [];
        foreach (Database::all("SELECT ship_name, ship_address1, ship_address2, ship_city, ship_state, ship_pincode, email FROM orders
                WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? AND is_draft = 0 AND ship_address1 IS NOT NULL AND ship_address1 <> ''
                ORDER BY id DESC LIMIT 40", [$phone]) as $o) {
            $pin = preg_replace('/\D/', '', (string) $o['ship_pincode']) ?? '';
            $line = trim((string) $o['ship_address1']);
            $k = strtolower(preg_replace('/\W+/', '', $line . $pin) ?? '');
            if ($k === '' || isset($seen[$k]) || !preg_match('/^[1-9][0-9]{5}$/', $pin)) {
                continue;
            }
            $seen[$k] = true;
            $name = preg_split('/\s+/', trim((string) $o['ship_name']), 2) ?: [''];
            $land = trim((string) preg_replace('/^Landmark:\s*/i', '', (string) ($o['ship_address2'] ?? '')));
            $out[] = ['first_name' => (string) ($name[0] ?? ''), 'last_name' => (string) ($name[1] ?? ''), 'address' => $line, 'landmark' => $land,
                'pincode' => $pin, 'city' => (string) $o['ship_city'], 'state' => (string) $o['ship_state'],
                'email' => filter_var((string) ($o['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? (string) $o['email'] : ''];
            if (count($out) >= 4) {
                break;
            }
        }
        return $out;
    }

    /** A number verified at checkout: kept with the cart for the "Abandoned checkouts" list (until an order is placed). */
    public static function lead(string $phone): void
    {
        Database::execute("CREATE TABLE IF NOT EXISTS checkout_leads (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            phone CHAR(10) NOT NULL,
            cart_token CHAR(40) NOT NULL,
            items TEXT NULL,
            total INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id), UNIQUE KEY uq_lead (phone, cart_token), KEY idx_lead_time (updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if ($phone === '') {
            return;
        }
        try {
            $q = self::quote();
            $items = array_map(static fn($l) => ['title' => (string) $l['title'], 'variant' => (string) ($l['variant'] ?? ''), 'qty' => (int) $l['qty']], $q['lines']);
            Database::execute('INSERT INTO checkout_leads (phone, cart_token, items, total) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE items = VALUES(items), total = VALUES(total), updated_at = NOW()',
                [$phone, Cart::token(), json_encode($items, JSON_UNESCAPED_UNICODE), (int) ($q['pay']['online']['total'] ?? 0)]);
        } catch (\Throwable $e) {
            app_log('checkout lead: ' . $e->getMessage());      // never stops the checkout
        }
    }

    /** @param array<string,mixed> $in */
    public static function saveSettings(array $in): void
    {
        $gw = (string) ($in['gateway'] ?? 'none');
        if (!isset(Gateways::choices()[$gw])) {
            $gw = 'none';
        }
        Orders::set('checkout.gateway', $gw);
        $sg = (string) ($in['staff_gateway'] ?? Orders::get('checkout.staff_gateway', 'none'));
        Orders::set('checkout.staff_gateway', isset(Gateways::choices()[$sg]) ? $sg : 'none');
        Orders::set('checkout.cod_on', !empty($in['cod_on']) ? '1' : '0');
        Orders::set('checkout.cod_pct', (string) max(1, min(100, (float) ($in['cod_pct'] ?? 30))));
        Orders::set('checkout.cod_fee', (string) max(0, min(2000, (int) ($in['cod_fee'] ?? 100))));
        if (isset($in['ship_fee'])) {
            Orders::set('checkout.ship_fee', (string) max(0, min(2000, (int) $in['ship_fee'])));
        }
        if (isset($in['direct_modes'])) {
            Orders::set('orders.direct_modes', !empty($in['direct_modes']) ? '1' : '0');
        }
        Orders::set('checkout.eta_local', (string) max(1, min(30, (int) ($in['eta_local'] ?? 3))));
        Orders::set('checkout.eta_rest', (string) max(1, min(30, (int) ($in['eta_rest'] ?? 6))));
        Orders::set('checkout.support_wa', substr(preg_replace('/\D/', '', (string) ($in['support_wa'] ?? '')) ?? '', 0, 15));
        Easebuzz::saveSettings($in);
        PhonePe::saveSettings($in);
        Cashfree::saveSettings($in);
        Orders::set('checkout.cod_block', mb_substr(preg_replace('/[^0-9, ]/', '', (string) ($in['cod_block'] ?? '')) ?? '', 0, 4000));
        if (isset($in['otp'])) {
            $otp = in_array($in['otp'], ['off', 'cod', 'all'], true) ? (string) $in['otp'] : 'off';
            if ($otp !== 'off' && !Sms::ready()) {
                throw new \App\Api\ApiException('OTP at checkout needs the SMS company first: Settings > Customer login.', 422);
            }
            Orders::set('checkout.otp', $otp);
        }
    }

    // ------------------------------------------------------------------ the price

    /**
     * Price breakdown for the cart in this visitor's cookie.
     * @return array<string,mixed>
     */
    public static function quote(): array
    {
        self::ensure();
        $st = self::settings();
        $cart = Cart::json();
        $lines = [];
        foreach ($cart['items'] as $it) {
            $lines[] = [
                'key' => (string) $it['key'], 'variant_id' => (int) $it['variant_id'], 'product_id' => (int) $it['product_id'],
                'title' => (string) $it['product_title'], 'variant' => (string) ($it['variant_title'] ?? ''),
                'qty' => (int) $it['quantity'], 'unit' => (int) $it['price'], 'line' => (int) $it['line_price'],
                'net' => (int) $it['final_line_price'], 'off' => (int) $it['total_discount'],
                'image' => $it['image'], 'url' => (string) $it['url'], 'combo_gift' => (int) ($it['combo_gift'] ?? 0),
            ];
        }
        $b = $cart['tm_bundle'];
        $gross = (int) $cart['original_total_price'];
        $goods = (int) $cart['total_price'];

        // coupon the visitor applied (the code lives on the cart row)
        $code = '';
        $tok = Cart::token();
        if ($tok !== '') {
            $code = strtoupper((string) Database::value('SELECT discount_code FROM carts WHERE token = ?', [$tok]));
        }
        $coupon = null;
        $couponOff = 0;
        $r = [];
        if ($code !== '') {
            if (\App\Services\Bundles::byCode($code) !== null) {
                $ok = (bool) ($b['coupon']['ok'] ?? false);
                $coupon = ['code' => $code, 'ok' => $ok, 'amount' => 0, 'message' => $ok ? 'Bundle price applied' : (string) ($b['coupon']['message'] ?? 'Add the bundle items to use this code.'), 'kind' => 'bundle'];
            } else {
                $r = self::checkCode($code, $goods, (int) $b['saving'] > 0);
                $coupon = ['code' => $code, 'ok' => $r['ok'], 'amount' => $r['amount'], 'message' => $r['message'], 'kind' => 'coupon'];
                $couponOff = $r['ok'] ? $r['amount'] : 0;
            }
        }
        $after = max(0, $goods - $couponOff);

        // 🔒 a checkout link from the WhatsApp chat / Create order (owner, 24 Nov): the price the salesperson agreed is the price, as long as the cart
        //    still holds exactly the link's perfumes. The website's combo deals, the COD fee and the shipping charge never change it.
        //    (Before: a combo deal took over and refused the link's discount, so a Rs. 2,000 deal showed Rs. 2,838 at the checkout.)
        CheckoutLinks::ensure();
        $agreed = null;
        $lk = Cart::linkState()[0];
        if ($lk > 0) {
            $agreed = CheckoutLinks::agreedFor($lk, $lines);
        }
        // owner, 26 Nov: a link made in the admin (Create order) follows the website: shipping under "Free shipping above" and the COD fee
        // when the customer picks COD. A link sent by HRMS (an API key) still pays exactly the agreed price, as before (HRMS to be checked).
        $exact = $agreed !== null && (int) (CheckoutLinks::byId($lk)['key_id'] ?? 0) > 0;
        if ($agreed !== null) {
            $couponOff = max(0, $goods - $agreed);
            $coupon = $code !== '' ? ['code' => $code, 'ok' => true, 'amount' => $couponOff, 'message' => 'Your agreed price', 'kind' => 'coupon'] : null;
            $after = min($goods, $agreed);
        }

        // 🎁 the gift perfumes (every checkout; also the links sent from the WhatsApp chat): the first pick is in until the customer changes it;
        //    they are lines of the quote (not of the cart), at the gift price, after the link's discount (the discount never touches a gift)
        $gift = null;
        $giftAdd = 0;
        [$linkId, $gsel] = Cart::linkState();
        if ($lines) {                            // owner, 24 Nov: the gift is offered on every checkout (same rules), not only on links from the chat
            try {
                $offer = GiftAddon::offerForCart(array_map(static fn($l) => ['product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'variant_title' => $l['variant'], 'quantity' => $l['qty'], 'title' => $l['title']], $lines), $goods);
                if ($offer) {
                    // a price agreed in the chat stays exact when the link opens: there the gift is offered (+ Add), not put in by itself
                    $chosen = GiftAddon::chosen($offer, $gsel === null ? ($agreed !== null ? [] : [(int) $offer['picks'][0]['variant_id']]) : $gsel);
                    foreach ($chosen as $gp) {
                        $lines[] = ['key' => 'gift:' . $gp['variant_id'], 'variant_id' => (int) $gp['variant_id'], 'product_id' => (int) $gp['product_id'], 'title' => (string) $gp['title'],
                            'variant' => (string) $gp['variant_title'], 'qty' => 1, 'unit' => (int) $gp['price'], 'line' => (int) $gp['price'], 'net' => (int) $gp['price'], 'off' => 0,
                            'image' => $gp['thumb'], 'url' => '', 'gift' => true, 'mrp' => (int) $gp['mrp'], 'ml' => (int) $gp['ml']];
                        $giftAdd += (int) $gp['price'];
                    }
                    $gift = ['ml' => (int) $offer['ml'], 'max' => (int) $offer['max'], 'removed' => $gsel !== null && !$chosen, 'sel' => array_map(static fn($x) => (int) $x['variant_id'], $chosen),
                        'picks' => array_map(static fn($p) => ['variant_id' => (int) $p['variant_id'], 'title' => (string) $p['title'], 'thumb' => $p['thumb'], 'mrp' => (int) $p['mrp'], 'price' => (int) $p['price'], 'because' => (string) $p['because']], $offer['picks'])];
                }
            } catch (\Throwable $e) {
                app_log('checkout gift: ' . $e->getMessage());       // the checkout never breaks because of the gift
            }
        }
        $after += $giftAdd;
        $gross += $giftAdd;
        $goods += $giftAdd;

        // GST per line (Settings > Taxes): inside the prices, or added on top
        $g = Gst::lines(array_map(static fn($l) => ['product_id' => $l['product_id'], 'amount' => $l['net']], $lines), $couponOff);
        foreach ($lines as $i => $l) {
            $lines[$i] += ['gst_rate' => $g['lines'][$i]['rate'], 'hsn' => $g['lines'][$i]['hsn'], 'gst' => (int) $g['lines'][$i]['tax']];
        }
        $tax = (int) $g['total'];
        $taxAdded = $g['on'] && !$g['included'] ? $tax : 0;
        // shipping: free from "Free shipping above" (after discounts), else the shipping charge (a free-shipping code removes it)
        $freeCode = ($coupon['ok'] ?? false) && !empty($r['free_ship']);
        $from = $st['ship_from'] * 100;
        $ship = $st['ship_fee'] > 0 && $after > 0 && $after < $from && !$freeCode && !$exact ? $st['ship_fee'] * 100 : 0;
        $payable = $after + $taxAdded + $ship;

        // the two ways to pay
        $fee = $exact ? 0 : $st['cod_fee'] * 100;                     // no COD fee on top of a price HRMS agreed in the chat
        $adv = (int) (round($payable * $st['cod_pct'] / 100 / 100) * 100);
        $adv = max(0, min($payable, $adv));
        $codTotal = $payable + $fee;
        $pay = [
            'online' => ['total' => $payable, 'now' => $payable, 'later' => 0, 'fee' => 0],
            'cod'    => ['total' => $codTotal, 'now' => $adv, 'later' => $codTotal - $adv, 'fee' => $fee, 'pct' => $st['cod_pct']],
        ];
        $gw = Gateways::active();
        return [
            'lines' => $lines, 'count' => (int) $cart['item_count'] + count($gift['sel'] ?? []), 'gift' => $gift, 'link' => $linkId > 0, 'agreed' => $agreed,
            'gross' => $gross, 'bundle_saving' => (int) $b['saving'], 'coupon' => $coupon, 'coupon_off' => $couponOff,
            'goods' => $after, 'shipping' => $ship, 'pay' => $pay,
            'ship' => ['fee' => $st['ship_fee'] * 100, 'from' => $from, 'left' => $ship > 0 ? $from - $after : 0],
            'tax' => $tax, 'tax_added' => $taxAdded, 'tax_included' => $g['on'] && $g['included'],
            'saved' => ($gross - $goods) + $couponOff,
            'hint' => $b['hint'], 'applied' => $b['applied'],
            'methods' => ['online' => $gw !== null, 'cod' => $gw !== null && $st['cod_on'] && $after > 0],
            'test_mode' => Gateways::isTest(),
            // OTP at checkout: the mode and the number this browser already verified (30 days)
            'otp' => ['mode' => $st['otp'], 'phone' => $st['otp'] !== 'off' ? self::verifiedPhone() : ''],
        ];
    }

    /**
     * Normal coupon codes (table discounts). Bundle codes are handled by the bundle engine.
     * @return array{ok:bool,amount:int,message:string}
     */
    private static function checkCode(string $code, int $goods, bool $bundleWorking): array
    {
        $no = static fn(string $m): array => ['ok' => false, 'amount' => 0, 'message' => $m];
        $d = Database::one('SELECT * FROM discounts WHERE UPPER(code) = ? LIMIT 1', [$code]);
        if (!$d || (int) $d['is_active'] !== 1) {
            return $no('This code is not valid.');
        }
        $now = time();
        if ($d['starts_at'] && strtotime((string) $d['starts_at']) > $now) {
            return $no('This code is not active yet.');
        }
        if ($d['ends_at'] && strtotime((string) $d['ends_at']) < $now) {
            return $no('This code has ended.');
        }
        if ($d['max_uses'] !== null && (int) $d['used_count'] >= (int) $d['max_uses']) {
            return $no('This code has been used up.');
        }
        if ($bundleWorking && !Bundles::stackCoupons()) {
            return $no('Your bundle price already includes the savings, so a coupon cannot be added on top.');
        }
        $min = $d['min_subtotal'] === null ? 0 : (int) round((float) $d['min_subtotal'] * 100);
        if ($goods < $min) {
            return $no('Add ' . Bundles::rupees($min - $goods) . ' more to use this code.');
        }
        $restricted = trim((string) ($d['applies_to_json'] ?? '')) !== '' && !in_array(trim((string) $d['applies_to_json']), ['[]', '{}'], true);
        if ($restricted || $d['type'] === 'bxgy') {
            return $no('This code cannot be used at checkout yet. Please WhatsApp us.');
        }
        if ($d['type'] === 'free_shipping') {
            return ['ok' => true, 'amount' => 0, 'free_ship' => true, 'message' => 'Free shipping applied.'];
        }
        $amt = $d['type'] === 'percent' ? (int) round($goods * (float) $d['value'] / 100) : (int) round((float) $d['value'] * 100);
        return ['ok' => true, 'amount' => max(0, min($goods, $amt)), 'message' => 'Coupon applied.'];
    }

    /** Apply ('' = remove) a coupon code on the visitor's cart. @return array<string,mixed> */
    public static function applyCoupon(string $code): array
    {
        self::ensure();
        $tok = Cart::token();
        $row = $tok !== '' ? Database::one('SELECT id FROM carts WHERE token = ?', [$tok]) : null;
        if (!$row) {
            return ['ok' => false, 'message' => 'Your cart is empty.'];
        }
        $code = strtoupper(trim($code));
        if ($code === '') {
            Database::execute('UPDATE carts SET discount_code = NULL WHERE id = ?', [(int) $row['id']]);
            return ['ok' => true, 'quote' => self::quote()];
        }
        if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code)) {
            return ['ok' => false, 'message' => 'This code does not look right. Check it and try again.'];
        }
        if (\App\Core\Throttle::blocked('coupon', 15, 600)) {          // stops guessing private codes by trying many
            return ['ok' => false, 'message' => 'Too many codes tried. Please wait 10 minutes and try again.'];
        }
        $old = Database::value('SELECT discount_code FROM carts WHERE id = ?', [(int) $row['id']]);
        Database::execute('UPDATE carts SET discount_code = ? WHERE id = ?', [$code, (int) $row['id']]);
        $q = self::quote();
        if (!$q['coupon'] || !$q['coupon']['ok']) {
            $msg = $q['coupon']['message'] ?? 'This code is not valid.';
            Database::execute('UPDATE carts SET discount_code = ? WHERE id = ?', [$old !== false && $old !== '' ? $old : null, (int) $row['id']]);
            \App\Core\Throttle::hit('coupon');
            return ['ok' => false, 'message' => $msg];
        }
        return ['ok' => true, 'quote' => $q];
    }

    // ------------------------------------------------------------------ pincode + delivery date

    /** @return array<string,mixed> */
    public static function pincode(string $pin): array
    {
        $r = Pincodes::lookup($pin);
        if (!$r) {
            return ['ok' => false];
        }
        $st = self::settings();
        $days = strtolower($r['state']) === 'gujarat' ? $st['eta_local'] : $st['eta_rest'];
        $block = array_filter(array_map('trim', explode(',', (string) $st['cod_block'])));
        return [
            'ok' => true, 'city' => $r['city'], 'state' => $r['state'], 'areas' => $r['areas'],
            'eta' => date('D, j M', strtotime('+' . $days . ' days')), 'cod' => !in_array($r['pincode'], $block, true),
        ];
    }

    // ------------------------------------------------------------------ placing

    /**
     * @param array<string,mixed> $in form + method + expected_total
     * @return array<string,mixed>
     */
    public static function place(array $in): array
    {
        self::ensure();
        $method = ($in['method'] ?? '') === 'cod' ? 'cod' : 'online';
        $fail = static fn(string $m, array $extra = []): array => ['ok' => false, 'error' => $m] + $extra;

        if (trim((string) ($in['website'] ?? '')) !== '') {             // honeypot: only robots fill it
            return $fail('Something went wrong. Please try again.');
        }
        $gw = Gateways::active();
        if ($gw === null) {
            return $fail('Online payment is not switched on yet. Please WhatsApp us to place your order.');
        }
        $st = self::settings();
        if ($method === 'cod' && !$st['cod_on']) {
            return $fail('Cash on delivery is not available right now.');
        }

        // the form
        $err = [];
        $phone = Orders::phone10((string) ($in['phone'] ?? ''));
        if (!preg_match('/^[6-9][0-9]{9}$/', $phone)) {
            $err['phone'] = 'Enter a valid 10-digit mobile number.';
        } elseif (self::otpNeeded($method) && !CustomerAuth::verifiedFor($phone)) {
            // checked here on the server: hiding the OTP box in the browser does not help
            return $fail('Please verify your mobile number with the OTP first.', ['otp' => true, 'fields' => ['phone' => 'Verify this number with the OTP']]);
        }
        $first = self::clean($in['first_name'] ?? '', 80);
        $last = self::clean($in['last_name'] ?? '', 80);
        $addr = self::clean($in['address'] ?? '', 300);
        $land = self::clean($in['landmark'] ?? '', 150);
        $pin = preg_replace('/\D/', '', (string) ($in['pincode'] ?? '')) ?? '';
        $city = self::clean($in['city'] ?? '', 120);
        $state = self::clean($in['state'] ?? '', 80);
        $email = trim((string) ($in['email'] ?? ''));
        if ($first === '') {
            $err['first_name'] = 'Enter your first name.';
        }
        if ($last === '') {
            $err['last_name'] = 'Enter your last name.';
        }
        if (mb_strlen($addr) < 8) {
            $err['address'] = 'Enter your full address (house no., building, street, area).';
        }
        if (!preg_match('/^[1-9][0-9]{5}$/', $pin)) {
            $err['pincode'] = 'Enter a valid 6-digit pincode.';
        }
        if ($city === '') {
            $err['city'] = 'Enter your city.';
        }
        if ($state === '') {
            $err['state'] = 'Enter your state.';
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err['email'] = 'This email does not look right.';
        }
        if ($err) {
            return $fail('Please check the highlighted fields.', ['fields' => $err]);
        }
        if ($method === 'cod') {
            $p = self::pincode($pin);
            // the block list is checked on the pincode itself, so it still works when the pincode lookup is slow or unknown
            $blocked = in_array($pin, array_filter(array_map('trim', explode(',', (string) self::settings()['cod_block']))), true);
            if ($blocked || ($p['ok'] && !$p['cod'])) {
                return $fail('Cash on delivery is not available for this pincode. Please pay online.', ['fields' => ['pincode' => 'COD not available here']]);
            }
        }

        // the price: always worked out again here
        $q = self::quote();
        if (!$q['lines']) {
            return $fail('Your cart is empty.');
        }
        if ((int) ($in['expected_total'] ?? -1) !== $q['pay'][$method]['total']) {
            return $fail('The price changed a little. Please check the new total and try again.', ['price_changed' => true, 'quote' => $q]);
        }
        foreach ($q['lines'] as $l) {
            $v = Database::one('SELECT v.inventory_policy, v.track_inventory, v.inventory_qty, p.status, p.title FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [$l['variant_id']]);
            if (!$v || $v['status'] !== 'active') {
                return $fail($l['title'] . ' is not available any more. Please remove it from your cart.', ['quote' => $q]);
            }
            if ($v['inventory_policy'] === 'deny' && (int) $v['track_inventory'] && $l['qty'] > (int) $v['inventory_qty']) {
                return $fail('Only ' . max(0, (int) $v['inventory_qty']) . ' left of ' . $l['title'] . '. Please change the quantity.', ['quote' => $q]);
            }
        }
        $ip = client_ip_bucket();
        if ((int) Database::value('SELECT COUNT(*) FROM checkout_attempts WHERE ip = ? AND created_at > (NOW() - INTERVAL 1 HOUR)', [$ip]) >= 40) {
            return $fail('Too many tries from this device. Please wait a little and try again.');
        }

        $pay = $q['pay'][$method];
        $snap = [
            'lines' => $q['lines'], 'gross' => $q['gross'], 'bundle_saving' => $q['bundle_saving'], 'coupon' => $q['coupon'], 'coupon_off' => $q['coupon_off'],
            'shipping' => (int) $q['shipping'],
            'tax' => $q['tax'], 'tax_added' => $q['tax_added'], 'tax_included' => $q['tax_included'],
            'applied' => array_map(static fn($a) => ['title' => $a['title'], 'times' => $a['times'], 'saving' => $a['saving']], $q['applied']),
            'pay' => $pay, 'method' => $method,
            'clink_id' => Cart::linkState()[0], 'gift_offered' => !empty($q['gift']),     // the checkout link from the chat ('link_id' is the staff payment link: never this name)
            'address' => ['first' => $first, 'last' => $last, 'line1' => $addr, 'landmark' => $land, 'pincode' => $pin, 'city' => $city, 'state' => $state],
            'phone' => $phone, 'email' => $email !== '' ? $email : null,
            'utm' => self::utm(),
            'mc' => MetaCapi::visitor(),            // browser details for the Meta Conversions API (not part of the "same order" check)
        ];
        $hash = md5(json_encode([$snap['lines'], $method, $pay['total'], $phone, $snap['address']]) ?: '');
        $cartTok = Cart::token();
        $existing = Database::one("SELECT * FROM checkout_attempts WHERE cart_token = ? AND status = 'awaiting_payment' AND snap_hash = ? AND created_at > (NOW() - INTERVAL 30 MINUTE) ORDER BY id DESC LIMIT 1", [$cartTok, $hash]);
        if ($existing) {
            $att = $existing;
        } else {
            Database::execute("UPDATE checkout_attempts SET status = 'abandoned' WHERE cart_token = ? AND status = 'awaiting_payment'", [$cartTok]);
            $token = bin2hex(random_bytes(16));
            $id = Database::insert('checkout_attempts', [
                'token' => $token, 'cart_token' => $cartTok, 'phone' => $phone, 'name' => mb_substr($first . ' ' . $last, 0, 200),
                'method' => $method, 'total' => $pay['total'], 'pay_now' => $pay['now'], 'status' => 'awaiting_payment',
                'gateway' => $gw->id(), 'snap_hash' => $hash, 'snapshot' => json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'ip' => $ip,
            ]);
            $att = Database::one('SELECT * FROM checkout_attempts WHERE id = ?', [$id]);
        }
        if ($pay['now'] <= 0) {
            return $fail('Nothing to pay. Please check your cart.');
        }
        // Pay pressed again on the same checkout: first ask the gateway about the try before. If that one was paid, the order is
        // made from it and the customer goes to the thank-you page (no second payment, no lost order)
        $prevRef = (string) ($att['gateway_ref'] ?? '');
        if ($prevRef !== '' && (string) $att['status'] === 'awaiting_payment' && in_array((string) $att['gateway'], ['cashfree', 'phonepe'], true)) {
            try {
                $st = (string) $att['gateway'] === 'cashfree' ? Cashfree::reconcile($att) : PhonePe::reconcile($att);
            } catch (\Throwable $e) {
                $st = 'error';
            }
            if ($st === 'paid') {
                return ['ok' => true, 'action' => ['type' => 'redirect', 'url' => '/checkout/thank-you?t=' . $att['token'], 'ref' => $prevRef], 'token' => (string) $att['token']];
            }
            if ($st === 'pending') {
                return $fail('Your last payment is still being processed by the bank. Please wait a minute before paying again.');
            }
        }
        try {
            $action = $gw->start($att, (int) $pay['now'], ['method' => (string) ($in['pay_method'] ?? 'upi'), 'app' => (string) ($in['pay_app'] ?? '')]);
        } catch (\Throwable $e) {
            app_log('payment start failed (' . $gw->id() . '): ' . $e->getMessage());
            return $fail('We could not open the payment screen. Nothing was charged. Please try again in a minute.');
        }
        Database::execute('UPDATE checkout_attempts SET gateway_ref = ? WHERE id = ?', [$action['ref'], (int) $att['id']]);
        PaymentWatch::record((int) $att['id'], (string) $att['gateway'], (string) $action['ref']);     // every payment id is checked again later
        return ['ok' => true, 'action' => $action, 'token' => (string) $att['token']];
    }

    private static function clean(mixed $v, int $max): string
    {
        $s = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) $v) ?? '');
        $s = preg_replace('/\s{2,}/u', ' ', $s) ?? '';
        return mb_substr($s, 0, $max);
    }

    /** utm_* values the visitor arrived with (saved in a short cookie by the checkout page) */
    private static function utm(): array
    {
        $o = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $k) {
            $v = (string) ($_COOKIE['tm_' . $k] ?? '');
            if ($v !== '') {
                $o[$k] = mb_substr(preg_replace('/[^\w\-. ]/u', '', $v) ?? '', 0, 150);
            }
        }
        return $o;
    }

    // ------------------------------------------------------------------ paid

    /**
     * The gateway reported the payment. Creates the real order (once, even if called twice).
     * @return array{ok:bool,order_id?:int,number?:string,error?:string}
     */
    public static function confirm(string $token, string $txnId, int $paidPaise): array
    {
        self::ensure();
        // Every table the save below writes to must exist BEFORE the transaction: a CREATE TABLE inside it commits it early, and the
        // save then reports "Could not save the order" although the order was saved (28 Nov 2026: WhatsApp order message switched on)
        foreach ([[ShipAsk::class, 'ensure'], [WhatsAppOrders::class, 'ensure'], [MetaCapi::class, 'ensure'], [CheckoutLinks::class, 'ensure']] as $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                app_log('checkout tables (' . $fn[0] . '): ' . $e->getMessage());
            }
        }
        try {
            return Database::transaction(function () use ($token, $txnId, $paidPaise): array {
                $a = Database::one('SELECT * FROM checkout_attempts WHERE token = ? FOR UPDATE', [$token]);
                if (!$a) {
                    return ['ok' => false, 'error' => 'Unknown payment.'];
                }
                if ($a['status'] === 'paid' && $a['order_id']) {
                    $oid = (int) $a['order_id'];
                    $n = (string) Database::value('SELECT order_number FROM orders WHERE id = ?', [$oid]);
                    // Same payment reported twice (gateway message + browser return) = fine. A DIFFERENT payment reference means
                    // the customer paid a second time (screen hung, tapped Pay again): keep a record so the money is refunded.
                    $known = (int) Database::value('SELECT COUNT(*) FROM order_payments WHERE order_id = ? AND gateway_txn_id = ?', [$oid, mb_substr($txnId, 0, 150)]);
                    if ($known === 0 && $txnId !== '') {
                        Database::insert('order_payments', ['order_id' => $oid, 'gateway' => (string) $a['gateway'], 'gateway_txn_id' => mb_substr($txnId, 0, 150), 'amount' => $paidPaise / 100, 'status' => 'duplicate']);
                        Orders::event($oid, 'duplicate_payment', 'Paid a second time for the same order (' . Orders::inr($paidPaise / 100) . ', ref ' . $txnId . '). Refund it.', ['name' => 'Customer']);
                    }
                    return ['ok' => true, 'order_id' => $oid, 'number' => $n];
                }
                if ($paidPaise < (int) $a['pay_now']) {
                    Database::execute("UPDATE checkout_attempts SET status = 'failed' WHERE id = ?", [(int) $a['id']]);
                    return ['ok' => false, 'error' => 'The amount paid does not match.'];
                }
                $s = json_decode((string) $a['snapshot'], true);
                if (!is_array($s)) {
                    return ['ok' => false, 'error' => 'Order details missing.'];
                }
                if (!empty($s['link_id'])) {            // paid on a payment link sent by staff: the order already exists
                    return PayLinks::settle($a, $s, $txnId, $paidPaise);
                }
                $cod = $s['method'] === 'cod';
                $adr = $s['address'];
                $total = $s['pay']['total'] / 100;
                $phone = (string) $s['phone'];
                $customerId = self::customer($phone, $adr['first'], $adr['last'], $s['email']);

                $os = Orders::settings();
                Database::execute("INSERT INTO site_settings (skey, svalue) VALUES ('orders.counter', '0') ON DUPLICATE KEY UPDATE svalue = svalue");
                $last = (int) Database::value('SELECT svalue FROM site_settings WHERE skey = ? FOR UPDATE', ['orders.counter']);
                $max = 0;
                if ($last <= 0) {
                    $max = (int) Database::value('SELECT COALESCE(MAX(CAST(SUBSTRING(order_number, ?) AS UNSIGNED)), 0) FROM orders WHERE order_number REGEXP ?', [strlen($os['prefix']) + 1, '^' . $os['prefix'] . '[0-9]+$']);
                }
                $n = max($last, $max, $os['start'] - 1) + 1;
                $number = $os['prefix'] . $n;
                // test payment (no real money, e.g. Easebuzz test on a sales team phone): a TEST order, cancelled, own number,
                // nothing sent (no Shiprocket, WhatsApp, Meta, phone alert), no stock taken, not counted for the customer or coupon
                $test = Gateways::testMode((string) $a['gateway']);
                if ($test) {
                    $number = 'TEST-' . (int) $a['id'];
                } else {
                    Database::execute("UPDATE site_settings SET svalue = ? WHERE skey = 'orders.counter'", [(string) $n]);
                }

                $dealNames = array_map(static fn($x) => $x['title'] . ($x['times'] > 1 ? ' x' . $x['times'] : ''), $s['applied']);
                $discount = ($s['bundle_saving'] + $s['coupon_off']) / 100;
                $paidRs = min($paidPaise, (int) $s['pay']['total']) / 100;
                $orderId = Database::insert('orders', [
                    'order_number' => $number, 'customer_id' => $customerId, 'email' => $s['email'], 'phone' => $phone,
                    'ship_name' => mb_substr(trim($adr['first'] . ' ' . $adr['last']), 0, 255),
                    'ship_address1' => mb_substr((string) $adr['line1'], 0, 500),
                    'ship_address2' => $adr['landmark'] !== '' ? mb_substr('Landmark: ' . $adr['landmark'], 0, 500) : null,
                    'ship_city' => $adr['city'], 'ship_state' => $adr['state'], 'ship_pincode' => $adr['pincode'],
                    'subtotal' => $s['gross'] / 100, 'discount_total' => $discount, 'shipping_total' => (int) ($s['shipping'] ?? 0) / 100, 'cod_fee' => $s['pay']['fee'] / 100,
                    'tax_total' => (int) ($s['tax'] ?? 0) / 100, 'tax_included' => !empty($s['tax_added']) ? 0 : 1,
                    'total' => $total, 'discount_code' => ($s['coupon']['ok'] ?? false) ? $s['coupon']['code'] : null,
                    'payment_method' => $cod ? 'cod' : 'prepaid', 'payment_status' => $cod ? 'pending' : 'paid',
                    'pay_mode' => $cod ? 'cod' : 'paid', 'amount_paid' => $paidRs, 'payment_ref' => mb_substr($txnId, 0, 150),
                    'discount_type' => $s['bundle_saving'] > 0 ? 'bundle' : ($s['coupon_off'] > 0 ? 'coupon' : null),
                    'discount_reason' => $dealNames ? mb_substr(implode(', ', $dealNames), 0, 255) : null,
                    'source' => $test ? 'test' : 'web', 'is_draft' => 0, 'utm_source' => $s['utm']['utm_source'] ?? null, 'utm_medium' => $s['utm']['utm_medium'] ?? null,
                    'utm_campaign' => $s['utm']['utm_campaign'] ?? null, 'ip_address' => $a['ip'],
                ] + ($test ? ['fulfillment_status' => 'cancelled', 'note' => 'TEST PAYMENT via ' . $a['gateway'] . ' (test mode, no real money). Not a real order.'] : []));
                if (!$test) {
                    Shiprocket::kick();      // send it to Shiprocket at the end of this request (if auto-send is on)
                }
                foreach ($s['lines'] as $l) {
                    $v = Database::one('SELECT sku FROM product_variants WHERE id = ?', [(int) $l['variant_id']]);
                    Database::insert('order_items', [
                        'order_id' => $orderId, 'product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'title' => $l['title'],
                        'variant_title' => $l['variant'] !== '' ? $l['variant'] : null, 'sku' => $v['sku'] ?? null, 'quantity' => $l['qty'],
                        'price' => $l['unit'] / 100, 'discount' => $l['off'] / 100,
                        'hsn_code' => ($l['hsn'] ?? '') !== '' ? $l['hsn'] : null, 'gst_rate' => isset($l['gst_rate']) ? $l['gst_rate'] : null,
                        'properties_json' => json_encode(!empty($l['gift']) ? ['gift' => true, 'original_price' => (int) ($l['mrp'] ?? 0) / 100, 'edited' => false, 'custom' => false] : ['bundle_discount' => $l['off'] / 100]),
                    ]);
                }
                // a checkout link from the WhatsApp chat: the link is used, the gift answers go in the order's history (the gift report reads them)
                $gl = array_values(array_filter($s['lines'], static fn($l) => !empty($l['gift'])));
                foreach ($gl as $l) {
                    GiftAddon::logKept($orderId, ['title' => $l['title'], 'ml' => (int) ($l['ml'] ?? 0), 'charge' => (int) $l['unit'], 'mrp' => (int) ($l['mrp'] ?? 0)]);
                }
                if (!$gl && !empty($s['gift_offered'])) {
                    Orders::event($orderId, 'gift', 'Customer removed the gift perfume offer.', ['name' => 'Customer']);
                }
                if ((int) ($s['clink_id'] ?? 0) > 0) {
                    CheckoutLinks::used((int) $s['clink_id'], $orderId);
                }
                if ((int) ($s['clink_id'] ?? 0) > 0 || !empty($s['gift_offered'])) {
                    Database::execute('UPDATE carts SET link_id = NULL, gift_json = NULL WHERE token = ?', [(string) $a['cart_token']]);   // the next visit is a normal cart again
                }
                if (!$test) {
                    self::takeStock($orderId);
                    WhatsAppOrders::queue($orderId);        // "order placed" WhatsApp message, sent after the page (if switched on)
                    MetaCapi::queue($orderId, (array) ($s['mc'] ?? []), (string) $a['gateway']);   // server-side Purchase for Meta (if switched on)
                    OrderPush::queue($orderId, 'web', (string) $a['gateway']);                      // "new order" notification on the owner's phone
                }
                Database::insert('order_payments', ['order_id' => $orderId, 'gateway' => (string) $a['gateway'], 'gateway_txn_id' => mb_substr($txnId, 0, 150), 'amount' => $paidRs, 'status' => 'success']);
                if ($test) {
                    Orders::event($orderId, 'note', 'TEST payment through ' . $a['gateway'] . ' (test mode). No real money, nothing shipped. You can ignore this order.', ['name' => 'Website']);
                } elseif ($customerId) {
                    Database::execute('UPDATE customers SET orders_count = orders_count + 1, total_spent = total_spent + ? WHERE id = ?', [$total, $customerId]);
                }
                if (!$test && ($s['coupon']['ok'] ?? false) && ($s['coupon']['kind'] ?? '') === 'coupon') {
                    // counted only while uses are left, in one step, so two buyers at the same moment cannot both use the last one
                    $code = strtoupper((string) $s['coupon']['code']);
                    $took = Database::execute('UPDATE discounts SET used_count = used_count + 1 WHERE UPPER(code) = ? AND (max_uses IS NULL OR used_count < max_uses)', [$code]);
                    if ($took === 0) {
                        Database::execute('UPDATE discounts SET used_count = used_count + 1 WHERE UPPER(code) = ?', [$code]);
                        $overUsed = $code;
                    }
                }
                if (isset($overUsed)) {
                    Orders::event($orderId, 'note', 'Coupon ' . $overUsed . ' had no uses left when this order was paid (two customers used it at the same moment). The discount was kept.', ['name' => 'Website']);
                }
                Orders::event($orderId, 'created', 'Placed on the website. ' . ($cod ? 'COD: advance ' . Orders::inr($paidRs) . ' paid online, ' . Orders::inr($total - $paidRs) . ' to collect on delivery' : 'Paid online ' . Orders::inr($paidRs)) . '. Total ' . Orders::inr($total) . '.', ['name' => 'Website']);
                Database::execute("UPDATE checkout_attempts SET status = 'paid', order_id = ? WHERE id = ?", [$orderId, (int) $a['id']]);
                Database::execute("UPDATE checkout_attempts SET status = 'abandoned' WHERE cart_token = ? AND status = 'awaiting_payment' AND id <> ?", [(string) $a['cart_token'], (int) $a['id']]);
                // the cart is now an order: empty it
                Database::execute('DELETE ci FROM cart_items ci JOIN carts c ON c.id = ci.cart_id WHERE c.token = ?', [(string) $a['cart_token']]);
                Database::execute('UPDATE carts SET discount_code = NULL WHERE token = ?', [(string) $a['cart_token']]);
                return ['ok' => true, 'order_id' => $orderId, 'number' => $number];
            });
        } catch (\Throwable $e) {
            app_log('checkout confirm error: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            return ['ok' => false, 'error' => 'Could not save the order. If money was deducted, please WhatsApp us with your mobile number.'];
        }
    }

    /**
     * Takes the ordered quantities out of stock, once, when an order is paid. Call it inside the payment transaction.
     * Each variant row is locked first, so two buyers cannot both take the last bottle. Paid orders are never refused
     * here (the money has already moved): if stock goes below zero the order gets a note for the owner.
     */
    public static function takeStock(int $orderId): void
    {
        foreach (Database::all('SELECT variant_id, quantity, title FROM order_items WHERE order_id = ? AND variant_id IS NOT NULL ORDER BY id', [$orderId]) as $it) {
            $vid = (int) $it['variant_id'];
            $v = Database::one('SELECT track_inventory, inventory_qty FROM product_variants WHERE id = ? FOR UPDATE', [$vid]);
            if (!$v || !(int) $v['track_inventory']) {
                continue;                                   // stock not tracked for this variant
            }
            $left = (int) $v['inventory_qty'] - (int) $it['quantity'];
            Database::execute('UPDATE product_variants SET inventory_qty = ? WHERE id = ?', [$left, $vid]);
            if ($left < 0) {
                Orders::event($orderId, 'note', 'Stock short: ' . $it['title'] . ' now shows ' . $left . ' (sold more than was in stock). Check before packing.', ['name' => 'Website']);
            }
        }
    }

    private static function customer(string $phone, string $first, string $last, ?string $email): ?int
    {
        $id = (int) Database::value("SELECT id FROM customers WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? ORDER BY id LIMIT 1", [$phone]);
        if ($id > 0) {
            return $id;
        }
        if ($email !== null && Database::value('SELECT COUNT(*) FROM customers WHERE email = ?', [$email])) {
            $email = null;
        }
        return Database::insert('customers', ['phone' => $phone, 'first_name' => mb_substr($first, 0, 150) ?: null, 'last_name' => mb_substr($last, 0, 150) ?: null, 'email' => $email]);
    }

    /** The "test" gateway's pretend result. */
    public static function testResult(string $token, bool $ok): array
    {
        self::ensure();
        $gw = Gateways::active();
        $a = preg_match('/^[a-f0-9]{32}$/', $token) ? Database::one('SELECT * FROM checkout_attempts WHERE token = ?', [$token]) : null;
        if (!$gw || $gw->id() !== 'test' || !$a) {
            return ['ok' => false, 'error' => 'Test payment is not available.'];
        }
        if (!$ok) {
            Database::execute("UPDATE checkout_attempts SET status = 'failed' WHERE id = ? AND status = 'awaiting_payment'", [(int) $a['id']]);
            return ['ok' => true, 'url' => self::failUrl($a)];
        }
        $r = self::confirm($token, (string) ($a['gateway_ref'] ?: 'TEST'), (int) $a['pay_now']);
        return $r['ok'] ? ['ok' => true, 'url' => '/checkout/thank-you?t=' . $token] : ['ok' => false, 'error' => (string) $r['error']];
    }

    /** Where the customer goes after a failed payment: back to the payment link page, or to the checkout. */
    public static function failUrl(array $attempt): string
    {
        $snap = json_decode((string) ($attempt['snapshot'] ?? ''), true);
        if (is_array($snap) && !empty($snap['link_id'])) {
            return '/pay/' . PayLinks::tokenForLinkId((int) $snap['link_id']) . '?failed=1';
        }
        return '/checkout?failed=1';
    }

    // ------------------------------------------------------------------ thank-you page

    /** @return array<string,mixed>|null */
    public static function order(string $token): ?array
    {
        self::ensure();
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $a = Database::one('SELECT * FROM checkout_attempts WHERE token = ?', [$token]);
        if (!$a) {
            return null;
        }
        // PhonePe / Cashfree payment still open: ask the gateway (at most every 5 seconds per payment), so the page does not depend on the webhook
        $gwId = (string) ($a['gateway'] ?? '');
        if ($a['status'] === 'awaiting_payment' && in_array($gwId, ['phonepe', 'cashfree'], true) && (string) ($a['gateway_ref'] ?? '') !== '') {
            $key = $gwId . '.chk.' . (int) $a['id'];
            if (\App\Core\Cache::get($key) === null) {
                \App\Core\Cache::put($key, 1, 5);
                $gwId === 'cashfree' ? Cashfree::reconcile($a) : PhonePe::reconcile($a);
                $a = Database::one('SELECT * FROM checkout_attempts WHERE token = ?', [$token]) ?: $a;
            }
        }
        if ($a['status'] !== 'paid' || !$a['order_id']) {
            return ['status' => (string) $a['status'], 'total' => (int) $a['total'], 'pay_now' => (int) $a['pay_now']];
        }
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [(int) $a['order_id']]);
        $items = Database::all('SELECT oi.title, oi.variant_id, oi.variant_title, oi.quantity, oi.price, oi.discount, p.featured_image FROM order_items oi
            LEFT JOIN product_variants v ON v.id = oi.variant_id LEFT JOIN products p ON p.id = v.product_id WHERE oi.order_id = ?', [(int) $a['order_id']]);
        if (!$o) {
            return null;
        }
        $st = self::settings();
        $days = strtolower((string) $o['ship_state']) === 'gujarat' ? $st['eta_local'] : $st['eta_rest'];
        $placed = strtotime((string) $o['placed_at']) ?: time();
        // an old thank-you link (more than 30 days) still shows the order, but not the full phone and address
        if ($placed < time() - 30 * 86400) {
            $o['phone'] = '******' . substr(preg_replace('/\D/', '', (string) $o['phone']) ?? '', -4);
            $o['ship_address1'] = '';
            $o['ship_pincode'] = '';
            $o['ship_name'] = (string) (preg_split('/\s+/', trim((string) $o['ship_name']))[0] ?? '');
        }
        return [
            'status' => 'paid', 'test' => Gateways::isTest(), 'number' => (string) $o['order_number'], 'cod' => $o['payment_method'] === 'cod',
            'name' => (string) $o['ship_name'], 'phone' => (string) $o['phone'],
            'address' => trim(implode(', ', array_filter([(string) $o['ship_address1'], (string) $o['ship_city'], (string) $o['ship_state'], (string) $o['ship_pincode']]))),
            'total' => (int) round((float) $o['total'] * 100), 'paid' => (int) round((float) $o['amount_paid'] * 100),
            'cod_fee' => (int) round((float) $o['cod_fee'] * 100), 'saved' => (int) round((float) $o['discount_total'] * 100),
            'tax' => (int) round((float) $o['tax_total'] * 100), 'tax_added' => isset($o['tax_included']) && (string) $o['tax_included'] === '0',
            'eta' => date('D, j M', strtotime('+' . $days . ' days', $placed)),
            'items' => array_map(static fn($i) => ['title' => (string) $i['title'], 'variant_id' => (int) ($i['variant_id'] ?? 0), 'variant' => (string) ($i['variant_title'] ?? ''), 'qty' => (int) $i['quantity'], 'amount' => (int) round(((float) $i['price'] * (int) $i['quantity'] - (float) $i['discount']) * 100), 'image' => self::thumb((string) ($i['featured_image'] ?? ''))], $items),
            'support_wa' => $st['support_wa'],
        ];
    }

    /** A small picture of a product for the thank-you page (the 480px copy of our own pictures). */
    private static function thumb(string $img): ?string
    {
        if ($img !== '' && $img[0] === '/' && !str_starts_with($img, '//')) {
            return (string) preg_replace('/\.webp$/', '-480.webp', $img);
        }
        return str_starts_with($img, 'https://') ? $img : null;
    }
}
