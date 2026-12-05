<?php
/**
 * PayLinks: the "pay this order" link a salesperson sends to a customer.
 *
 *   Staff create the order in Orders > Create order and choose "Payment link". The order gets its TM number at once and waits.
 *   The customer opens  /pay/TOKEN , checks the address and pays through the same gateway as the checkout.
 *   When the gateway reports the payment, settle() marks the order paid (once, even if called twice).
 *
 * Money in this file: the link keeps PAISE (integers). The orders table keeps rupees.
 * One link per order. Cancel / extend change the same link, so the address sent to the customer never changes.
 * The table creates itself the first time (no SQL to run).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class PayLinks
{
    private const SCHEMA = '1';
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';     // no 0/o/1/l/i: easy to read out loud
    public const HOURS = [24, 48, 72, 168];
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Orders::ensure();
        if (Orders::get('paylinks.schema', '') !== self::SCHEMA) {
            Database::execute("CREATE TABLE IF NOT EXISTS pay_links (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                token VARCHAR(20) NOT NULL,
                order_id BIGINT UNSIGNED NOT NULL,
                kind VARCHAR(10) NOT NULL DEFAULT 'full',
                amount INT UNSIGNED NOT NULL DEFAULT 0,
                total INT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(12) NOT NULL DEFAULT 'active',
                hours SMALLINT UNSIGNED NOT NULL DEFAULT 48,
                expires_at DATETIME NOT NULL,
                attempt_token CHAR(32) NULL,
                views INT UNSIGNED NOT NULL DEFAULT 0,
                last_viewed_at DATETIME NULL,
                sent_at DATETIME NULL,
                paid_at DATETIME NULL,
                paid_amount INT UNSIGNED NULL,
                created_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_paylink_token (token),
                UNIQUE KEY uq_paylink_order (order_id),
                KEY idx_paylink_status (status, expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Orders::set('paylinks.schema', self::SCHEMA);
        }
        self::$ready = true;
    }

    // ------------------------------------------------------------------ small helpers

    private static function newToken(): string
    {
        $t = '';
        for ($i = 0; $i < 12; $i++) {
            $t .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        return $t;
    }

    public static function url(string $token): string
    {
        $origin = rtrim((string) config('app.url', ''), '/');
        if ($origin === '') {
            $origin = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        return $origin . '/pay/' . $token;
    }

    /** active | expired | cancelled | paid */
    public static function state(array $l): string
    {
        if ($l['status'] === 'paid') {
            return 'paid';
        }
        if ($l['status'] === 'cancelled') {
            return 'cancelled';
        }
        return strtotime((string) $l['expires_at']) < time() ? 'expired' : 'active';
    }

    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-z0-9]{8,20}$/', $token)) {
            return null;
        }
        self::ensure();
        return Database::one('SELECT * FROM pay_links WHERE token = ?', [$token]) ?: null;
    }

    public static function byOrder(int $orderId): ?array
    {
        self::ensure();
        return Database::one('SELECT * FROM pay_links WHERE order_id = ?', [$orderId]) ?: null;
    }

    private static function when(string $dt): string
    {
        $t = strtotime($dt) ?: time();
        return date('D, j M, g:i a', $t);
    }

    private static function thumb(?string $img): ?string
    {
        $img = (string) $img;
        return $img !== '' && $img[0] === '/' ? (string) preg_replace('/\.webp$/', '-480.webp', $img) : null;
    }

    // ------------------------------------------------------------------ staff side

    /** Called inside the order save (same transaction). One link per order: saving again replaces it. */
    public static function create(int $orderId, string $kind, int $amountPaise, int $totalPaise, int $hours, array $user): array
    {
        $hours = in_array($hours, self::HOURS, true) ? $hours : 48;
        $kind = in_array($kind, ['full', 'advance', 'custom'], true) ? $kind : 'full';
        $token = self::newToken();
        for ($i = 0; $i < 5 && Database::value('SELECT COUNT(*) FROM pay_links WHERE token = ?', [$token]); $i++) {
            $token = self::newToken();
        }
        Database::execute('DELETE FROM pay_links WHERE order_id = ?', [$orderId]);
        Database::insert('pay_links', [
            'token' => $token, 'order_id' => $orderId, 'kind' => $kind, 'amount' => $amountPaise, 'total' => $totalPaise, 'status' => 'active',
            'hours' => $hours, 'expires_at' => date('Y-m-d H:i:s', time() + $hours * 3600), 'created_by' => (int) ($user['id'] ?? 0) ?: null,
        ]);
        return self::byOrder($orderId) ?? [];
    }

    /** What the admin screens show about the link of an order, or null. */
    public static function info(int $orderId): ?array
    {
        $l = self::byOrder($orderId);
        if (!$l) {
            return null;
        }
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [$orderId]) ?: [];
        $items = Database::all('SELECT title, variant_title, quantity, price FROM order_items WHERE order_id = ? ORDER BY id', [$orderId]);
        $wa = self::whatsapp($l, $o, $items);
        return [
            'token' => (string) $l['token'], 'url' => self::url((string) $l['token']), 'kind' => (string) $l['kind'], 'state' => self::state($l),
            'amount' => (int) $l['amount'] / 100, 'total' => (int) $l['total'] / 100, 'later' => max(0, (int) $l['total'] - (int) $l['amount']) / 100,
            'expires' => self::when((string) $l['expires_at']), 'expires_at' => (string) $l['expires_at'], 'hours' => (int) $l['hours'],
            'views' => (int) $l['views'], 'last_viewed' => $l['last_viewed_at'] ? self::when((string) $l['last_viewed_at']) : '',
            'sent' => $l['sent_at'] ? self::when((string) $l['sent_at']) : '', 'paid_at' => $l['paid_at'] ? self::when((string) $l['paid_at']) : '',
            'whatsapp' => $wa,
        ];
    }

    /** The WhatsApp message with the link, and the number to send it to. */
    public static function whatsapp(array $l, array $o, array $items): array
    {
        $lines = [];
        foreach ($items as $i) {
            $lines[] = '- ' . $i['title'] . ($i['variant_title'] ? ' (' . $i['variant_title'] . ')' : '') . ' x ' . $i['quantity'] . ' = ' . Orders::inr((float) $i['price'] * (int) $i['quantity']);
        }
        $amount = (int) $l['amount'] / 100;
        $total = (int) $l['total'] / 100;
        $later = $total - $amount;
        $name = trim((string) ($o['ship_name'] ?? ''));
        $text = 'Hello ' . ($name !== '' ? $name : 'there') . ", here is your order from TM Perfume House.\n\n"
            . 'Order *' . ($o['order_number'] ?? '') . "*\n" . implode("\n", $lines) . "\n\n"
            . ((float) ($o['discount_total'] ?? 0) > 0 ? 'Discount: -' . Orders::inr((float) $o['discount_total']) . "\n" : '')
            . ((float) ($o['shipping_total'] ?? 0) > 0 ? 'Shipping: ' . Orders::inr((float) $o['shipping_total']) . "\n" : '')
            . ((float) ($o['cod_fee'] ?? 0) > 0 ? 'COD fee: ' . Orders::inr((float) $o['cod_fee']) . "\n" : '')
            . '*Total: ' . Orders::inr($total) . "*\n"
            . ($later > 0.004 ? '*Pay now: ' . Orders::inr($amount) . "*\nBalance " . Orders::inr($later) . " to pay on delivery.\n" : '')
            . "\nPay securely here (open it, check your address, pay):\n" . self::url((string) $l['token'])
            . "\n\nThis link works till " . self::when((string) $l['expires_at']) . '.'
            . (self::hasGift((int) ($o['id'] ?? 0)) ? "\n\n🎁 Open the link: a little thank-you gift is waiting for you inside." : '');
        $p = Orders::phone10((string) ($o['phone'] ?? ''));
        return ['phone' => strlen($p) === 10 ? '91' . $p : '', 'text' => $text];
    }

    private static function hasGift(int $orderId): bool
    {
        try {
            return $orderId > 0 && GiftAddon::offer($orderId) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function cancel(int $orderId, array $user): void
    {
        $l = self::mustHave($orderId);
        if ($l['status'] === 'paid') {
            throw new ApiException('This link is already paid.', 409);
        }
        Database::execute("UPDATE pay_links SET status = 'cancelled' WHERE id = ?", [(int) $l['id']]);
        Database::execute("UPDATE checkout_attempts SET status = 'abandoned' WHERE cart_token = ? AND status = 'awaiting_payment'", ['paylink:' . $l['token']]);
        Orders::event($orderId, 'link_cancelled', 'Payment link cancelled.', $user);
    }

    /** Opens the same link again for N more hours (also brings back a cancelled or expired one). */
    public static function extend(int $orderId, int $hours, array $user): void
    {
        $l = self::mustHave($orderId);
        if ($l['status'] === 'paid') {
            throw new ApiException('This link is already paid.', 409);
        }
        $hours = in_array($hours, self::HOURS, true) ? $hours : 48;
        Database::execute("UPDATE pay_links SET status = 'active', hours = ?, expires_at = ? WHERE id = ?", [$hours, date('Y-m-d H:i:s', time() + $hours * 3600), (int) $l['id']]);
        Orders::event($orderId, 'link_extended', 'Payment link opened again for ' . $hours . ' hours.', $user);
    }

    public static function markSent(int $orderId, array $user): void
    {
        $l = self::mustHave($orderId);
        Database::execute('UPDATE pay_links SET sent_at = NOW() WHERE id = ?', [(int) $l['id']]);
        Orders::event($orderId, 'link_sent', 'Payment link sent on WhatsApp.', $user);
    }

    private static function mustHave(int $orderId): array
    {
        $l = self::byOrder($orderId);
        if (!$l) {
            throw new ApiException('This order has no payment link.', 404);
        }
        return $l;
    }

    // ------------------------------------------------------------------ customer side

    /**
     * What the pay page shows. Counts the visit.
     * @return array<string,mixed>|null null = unknown link
     */
    public static function view(string $token, bool $count = true): ?array
    {
        $l = self::byToken($token);
        if (!$l) {
            return null;
        }
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [(int) $l['order_id']]);
        if (!$o) {
            return null;
        }
        if ($count) {
            Database::execute('UPDATE pay_links SET views = views + 1, last_viewed_at = NOW() WHERE id = ?', [(int) $l['id']]);
        }
        $items = Database::all('SELECT oi.title, oi.variant_id, oi.variant_title, oi.quantity, oi.price, p.featured_image FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? ORDER BY oi.id', [(int) $o['id']]);
        $st = Checkout::settings();
        $state = self::state($l);
        $gw = Gateways::active();
        $phone = Orders::phone10((string) $o['phone']);
        $name = trim((string) $o['ship_name']);
        $gift = null;
        if ($state === 'active') {
            try {
                $gift = GiftAddon::offer((int) $o['id']);
            } catch (\Throwable $e) {
                app_log('gift offer failed: ' . $e->getMessage());      // the pay page never breaks because of the gift
            }
        }
        return [
            'gift' => $gift,
            'state' => $state, 'number' => (string) $o['order_number'], 'phone' => strlen($phone) === 10 ? substr($phone, 0, 5) . ' •••' . substr($phone, -2) : '',
            'name' => $name, 'email' => (string) $o['email'],
            'address' => ['line1' => (string) $o['ship_address1'], 'line2' => (string) $o['ship_address2'], 'city' => (string) $o['ship_city'], 'state' => (string) $o['ship_state'], 'pincode' => (string) $o['ship_pincode']],
            'items' => array_map(static fn($i) => ['title' => (string) $i['title'], 'variant_id' => (int) ($i['variant_id'] ?? 0), 'variant' => (string) ($i['variant_title'] ?? ''), 'qty' => (int) $i['quantity'], 'price' => (float) $i['price'], 'amount' => (float) $i['price'] * (int) $i['quantity'], 'thumb' => self::thumb($i['featured_image'])], $items),
            'subtotal' => (float) $o['subtotal'], 'discount' => (float) $o['discount_total'], 'shipping' => (float) $o['shipping_total'], 'cod_fee' => (float) $o['cod_fee'], 'total' => (float) $o['total'],
            'pay_now' => (int) $l['amount'] / 100, 'later' => max(0, (int) $l['total'] - (int) $l['amount']) / 100,
            'expires' => self::when((string) $l['expires_at']), 'gateway_on' => $gw !== null, 'test_mode' => Gateways::isTest(),
            'attempt_token' => (string) ($l['attempt_token'] ?? ''), 'support_wa' => $st['support_wa'],
            'paid_age' => $l['paid_at'] ? (int) Database::value('SELECT TIMESTAMPDIFF(SECOND, paid_at, NOW()) FROM pay_links WHERE id = ?', [(int) $l['id']]) : null,   // seconds since it was paid
        ];
    }

    /**
     * The customer pressed Pay: check the address, remember it, start the payment.
     * @param array<string,mixed> $in name, line1, line2, city, state, pincode, email, website (honeypot)
     * @return array<string,mixed>
     */
    public static function start(string $token, array $in): array
    {
        self::ensure();
        Checkout::ensure();
        $fail = static fn(string $m, array $extra = []): array => ['ok' => false, 'error' => $m] + $extra;
        if (trim((string) ($in['website'] ?? '')) !== '') {
            return $fail('Something went wrong. Please try again.');
        }
        $l = self::byToken($token);
        if (!$l) {
            return $fail('This payment link is not valid.');
        }
        $state = self::state($l);
        if ($state === 'paid') {
            return $fail('This order is already paid. Thank you!', ['state' => 'paid']);
        }
        if ($state === 'cancelled') {
            return $fail('This link was cancelled. Please ask us for a new one.', ['state' => 'cancelled']);
        }
        if ($state === 'expired') {
            return $fail('This link has expired. Please ask us to open it again.', ['state' => 'expired']);
        }
        $gw = Gateways::active();
        if ($gw === null) {
            return $fail('Online payment is not switched on yet. Please WhatsApp us.');
        }
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [(int) $l['order_id']]);
        if (!$o) {
            return $fail('This order was not found.');
        }

        // the address (the customer may have corrected it)
        $err = [];
        $name = self::clean($in['name'] ?? '', 120);
        $line1 = self::clean($in['line1'] ?? '', 300);
        $line2 = self::clean($in['line2'] ?? '', 150);
        $city = self::clean($in['city'] ?? '', 120);
        $stateName = self::clean($in['state'] ?? '', 80);
        $pin = preg_replace('/\D/', '', (string) ($in['pincode'] ?? '')) ?? '';
        $email = trim((string) ($in['email'] ?? ''));
        if (mb_strlen($name) < 2) {
            $err['name'] = 'Enter your name.';
        }
        if (mb_strlen($line1) < 8) {
            $err['line1'] = 'Enter your full address (house no., building, street, area).';
        }
        if (!preg_match('/^[1-9][0-9]{5}$/', $pin)) {
            $err['pincode'] = 'Enter a valid 6-digit pincode.';
        }
        if ($city === '') {
            $err['city'] = 'Enter your city.';
        }
        if ($stateName === '') {
            $err['state'] = 'Enter your state.';
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err['email'] = 'This email does not look right.';
        }
        if ($err) {
            return $fail('Please check the highlighted fields.', ['fields' => $err]);
        }

        // stock (custom items have no product and are skipped)
        $rows = Database::all('SELECT variant_id, quantity, title FROM order_items WHERE order_id = ? AND variant_id IS NOT NULL', [(int) $o['id']]);
        foreach ($rows as $r) {
            $v = Database::one('SELECT v.inventory_policy, v.track_inventory, v.inventory_qty, p.status FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [(int) $r['variant_id']]);
            if ($v && $v['status'] !== 'active') {
                return $fail($r['title'] . ' is not available any more. Please WhatsApp us.');
            }
            if ($v && $v['inventory_policy'] === 'deny' && (int) $v['track_inventory'] && (int) $r['quantity'] > (int) $v['inventory_qty']) {
                return $fail('Only ' . max(0, (int) $v['inventory_qty']) . ' left of ' . $r['title'] . '. Please WhatsApp us.');
            }
        }
        $ip = client_ip_bucket();
        if ((int) Database::value('SELECT COUNT(*) FROM checkout_attempts WHERE ip = ? AND created_at > (NOW() - INTERVAL 1 HOUR)', [$ip]) >= 40) {
            return $fail('Too many tries from this device. Please wait a little and try again.');
        }

        // the complimentary perfumes (the first is ticked when the page opens; the customer may add more of the same size, or remove them all)
        $raw = $in['gift'] ?? [];
        $want = is_array($raw) ? $raw : [$raw];
        $gifts = [];
        $offered = false;
        try {
            $offered = GiftAddon::offer((int) $o['id']) !== null;
            $gifts = GiftAddon::pickMany((int) $o['id'], $want);
        } catch (\Throwable $e) {
            app_log('gift pick failed: ' . $e->getMessage());
            $gifts = null;
        }
        if ($gifts === null) {
            return $fail('A gift perfume you chose is not available any more. Please refresh the page and try again.');
        }
        $extra = array_sum(array_map(static fn($g) => (int) $g['charge'], $gifts));     // the gifts are paid now, with the link amount
        $amount = (int) $l['amount'] + $extra;
        $grand = (int) $l['total'] + $extra;

        $phone = Orders::phone10((string) $o['phone']);
        $later = max(0, (int) $l['total'] - (int) $l['amount']);
        $snap = [
            'gifts' => $gifts, 'gift_offered' => $offered,
            'link_id' => (int) $l['id'], 'order_id' => (int) $o['id'], 'method' => $later > 0 ? 'cod' : 'online',
            'address' => ['name' => $name, 'line1' => $line1, 'line2' => $line2, 'city' => $city, 'state' => $stateName, 'pincode' => $pin],
            'phone' => $phone, 'email' => $email !== '' ? $email : null,
            'mc' => MetaCapi::visitor(),            // browser details for the Meta Conversions API (not part of the "same payment" check)
        ];
        $hash = md5(json_encode([$l['id'], $amount, $snap['address'], $snap['email'], array_column($gifts, 'variant_id')]) ?: '');
        $cartTok = 'paylink:' . $l['token'];
        $att = Database::one("SELECT * FROM checkout_attempts WHERE cart_token = ? AND status = 'awaiting_payment' AND snap_hash = ? AND created_at > (NOW() - INTERVAL 30 MINUTE) ORDER BY id DESC LIMIT 1", [$cartTok, $hash]);
        if (!$att) {
            Database::execute("UPDATE checkout_attempts SET status = 'abandoned' WHERE cart_token = ? AND status = 'awaiting_payment'", [$cartTok]);
            $at = bin2hex(random_bytes(16));
            $id = Database::insert('checkout_attempts', [
                'token' => $at, 'cart_token' => $cartTok, 'phone' => $phone, 'name' => mb_substr($name, 0, 200), 'method' => $snap['method'],
                'total' => $grand, 'pay_now' => $amount, 'status' => 'awaiting_payment', 'gateway' => $gw->id(), 'snap_hash' => $hash,
                'snapshot' => json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'ip' => $ip,
            ]);
            $att = Database::one('SELECT * FROM checkout_attempts WHERE id = ?', [$id]);
        }
        if ($amount <= 0 || !$att) {
            return $fail('Nothing to pay on this link.');
        }
        try {
            $action = $gw->start($att, $amount, ['method' => (string) ($in['pay_method'] ?? 'upi'), 'app' => (string) ($in['pay_app'] ?? '')]);
        } catch (\Throwable $e) {
            app_log('payment start failed (' . $gw->id() . '): ' . $e->getMessage());
            return $fail('We could not open the payment screen. Nothing was charged. Please try again in a minute.');
        }
        Database::execute('UPDATE checkout_attempts SET gateway_ref = ? WHERE id = ?', [$action['ref'], (int) $att['id']]);
        Database::execute('UPDATE pay_links SET attempt_token = ? WHERE id = ?', [(string) $att['token'], (int) $l['id']]);
        return ['ok' => true, 'action' => $action, 'token' => (string) $att['token']];
    }

    private static function clean(mixed $v, int $max): string
    {
        $s = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) $v) ?? '');
        $s = preg_replace('/\s{2,}/u', ' ', $s) ?? '';
        return mb_substr($s, 0, $max);
    }

    /** Where the customer goes when the pretend/real payment failed. */
    public static function tokenForLinkId(int $linkId): string
    {
        return (string) Database::value('SELECT token FROM pay_links WHERE id = ?', [$linkId]);
    }

    // ------------------------------------------------------------------ paid

    /**
     * Called by Checkout::confirm (already inside its transaction, attempt row locked).
     * Marks the order paid. Safe to call twice.
     * @return array{ok:bool,order_id?:int,number?:string,error?:string}
     */
    public static function settle(array $a, array $s, string $txnId, int $paidPaise): array
    {
        $l = Database::one('SELECT * FROM pay_links WHERE id = ? FOR UPDATE', [(int) $s['link_id']]);
        $o = $l ? Database::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [(int) $l['order_id']]) : null;
        if (!$l || !$o) {
            return ['ok' => false, 'error' => 'Order details missing.'];
        }
        $oid = (int) $o['id'];
        $gateway = (string) $a['gateway'];
        $paidRs = min($paidPaise, (int) $l['total']) / 100;

        if ($l['status'] === 'paid') {
            // the same payment reported twice (gateway message + browser return): already recorded, nothing to do
            if ((int) Database::value('SELECT COUNT(*) FROM order_payments WHERE order_id = ? AND gateway_txn_id = ?', [$oid, mb_substr($txnId, 0, 150)]) > 0) {
                return ['ok' => true, 'order_id' => $oid, 'number' => (string) $o['order_number']];
            }
            // a second payment for a link that is already paid (two tabs, double tap): keep a record so the money can be refunded
            Database::insert('order_payments', ['order_id' => $oid, 'gateway' => $gateway, 'gateway_txn_id' => mb_substr($txnId, 0, 150), 'amount' => $paidPaise / 100, 'status' => 'duplicate']);
            Orders::event($oid, 'duplicate_payment', 'Paid a second time on the same link (' . Orders::inr($paidPaise / 100) . ', ref ' . $txnId . '). Refund it.', ['name' => 'Customer']);
            Database::execute("UPDATE checkout_attempts SET status = 'paid', order_id = ? WHERE id = ?", [$oid, (int) $a['id']]);
            return ['ok' => true, 'order_id' => $oid, 'number' => (string) $o['order_number']];
        }

        // the complimentary perfumes the customer kept: add them to the order (and the link) before the money is counted
        $gifts = !empty($s['gifts']) && is_array($s['gifts']) ? $s['gifts'] : (!empty($s['gift']) && is_array($s['gift']) ? [$s['gift']] : []);     // 'gift' = a payment started before several gifts were possible
        if ($gifts) {
            $add = 0;
            foreach ($gifts as $g) {
                GiftAddon::addToOrder($oid, $g);
                $add += (int) $g['charge'];
            }
            Database::execute('UPDATE pay_links SET total = total + ?, amount = amount + ? WHERE id = ?', [$add, $add, (int) $l['id']]);
            $l['total'] = (int) $l['total'] + $add;
            $l['amount'] = (int) $l['amount'] + $add;
            $o = Database::one('SELECT * FROM orders WHERE id = ?', [$oid]) ?? $o;
            $paidRs = min($paidPaise, (int) $l['total']) / 100;
        } elseif (!empty($s['gift_offered'])) {
            Orders::event($oid, 'gift', 'Customer removed the gift perfume offer.', ['name' => 'Customer']);
        }

        // the order gets its real number now (it was LINK-<id> while waiting for the payment)
        if (Orders::isTempNumber((string) $o['order_number'])) {
            $temp = (string) $o['order_number'];
            $o['order_number'] = Orders::takeNumber($oid);
            Orders::event($oid, 'number', 'Paid: order number ' . $o['order_number'] . ' given (was ' . $temp . ' while waiting for the payment).', ['name' => 'Customer']);
        }

        $adr = (array) $s['address'];
        $total = (float) $o['total'];
        $fully = $paidRs + 0.004 >= $total;
        $email = $s['email'] ?? null;
        Shiprocket::kick();
        Database::execute(
            'UPDATE orders SET amount_paid = ?, payment_status = ?, payment_method = ?, payment_ref = ?, email = COALESCE(?, email), ship_name = ?, ship_address1 = ?, ship_address2 = ?, ship_city = ?, ship_state = ?, ship_pincode = ? WHERE id = ?',
            [$paidRs, $fully ? 'paid' : 'pending', $fully ? 'prepaid' : 'cod', mb_substr($txnId, 0, 150), $email, mb_substr((string) $adr['name'], 0, 255), mb_substr((string) $adr['line1'], 0, 500),
                (string) $adr['line2'] !== '' ? mb_substr((string) $adr['line2'], 0, 500) : null, (string) $adr['city'], (string) $adr['state'], (string) $adr['pincode'], $oid]
        );
        Database::insert('order_payments', ['order_id' => $oid, 'gateway' => $gateway, 'gateway_txn_id' => mb_substr($txnId, 0, 150), 'amount' => $paidRs, 'status' => 'success']);
        if ((int) $o['customer_id'] > 0) {
            Database::execute('UPDATE customers SET orders_count = orders_count + 1, total_spent = total_spent + ? WHERE id = ?', [$total, (int) $o['customer_id']]);
        }
        if ((string) $o['discount_code'] !== '') {
            Database::execute('UPDATE discounts SET used_count = used_count + 1 WHERE code = ?', [(string) $o['discount_code']]);
        }
        $was = self::state($l);
        Orders::event($oid, 'paid', 'Customer paid ' . Orders::inr($paidRs) . ' on the payment link (ref ' . $txnId . ')' . ($fully ? '. Fully paid.' : '. Balance ' . Orders::inr($total - $paidRs) . ' to collect on delivery.') . ($was === 'cancelled' || $was === 'expired' ? ' The link had been ' . $was . ': check the order, and refund it if it should stay cancelled.' : ''), ['name' => 'Customer']);
        Database::execute("UPDATE pay_links SET status = 'paid', paid_at = NOW(), paid_amount = ?, attempt_token = ? WHERE id = ?", [$paidPaise, (string) $a['token'], (int) $l['id']]);
        Database::execute("UPDATE checkout_attempts SET status = 'paid', order_id = ? WHERE id = ?", [$oid, (int) $a['id']]);
        Database::execute("UPDATE checkout_attempts SET status = 'abandoned' WHERE cart_token = ? AND status = 'awaiting_payment' AND id <> ?", [(string) $a['cart_token'], (int) $a['id']]);
        Checkout::takeStock($oid);          // the first payment on this link places the order: take the bottles out of stock
        MetaCapi::queue($oid, (array) ($s['mc'] ?? []), $gateway);     // server-side Purchase for Meta (if switched on)
        OrderPush::queue($oid, 'link', $gateway);                       // "payment link paid" notification on the owner's phone
        if ($gateway !== 'test') {
            ShipAsk::queue($oid, (int) ($o['created_by'] ?? 0));       // the person who made the order: "tap OK to send the AWB"
        }
        return ['ok' => true, 'order_id' => $oid, 'number' => (string) $o['order_number']];
    }
}