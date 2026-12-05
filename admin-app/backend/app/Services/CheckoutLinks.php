<?php
/**
 * CheckoutLinks: a ready cart sent from the WhatsApp chat (HRMS "Website order", owner 24 Nov).
 *
 *   HRMS (API key with create_orders) sends the perfumes, the quantities and an agreed discount  ->  POST /api/v1/checkout-links
 *   The website keeps them and answers with a short link  https://SHOP/o/TOKEN  and the WhatsApp text. NO ORDER IS MADE YET.
 *   The customer opens the link: the cart becomes exactly those perfumes, the discount is applied (a one-time code made for this link),
 *   and the normal checkout opens (address, prepaid or COD as the checkout settings allow, the gift perfume offer).
 *   The order is made only when the customer places it, like every website order. The link then shows "already ordered".
 *
 * A link works for 72 hours and gives one order. The table creates itself.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class CheckoutLinks
{
    public const HOURS = 72;
    private const SCHEMA = '1';
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Orders::ensure();
        if (Orders::get('checkoutlinks.schema', '') !== self::SCHEMA) {
            Database::execute("CREATE TABLE IF NOT EXISTS checkout_links (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                token VARCHAR(20) NOT NULL,
                ref VARCHAR(100) NULL,
                key_id INT UNSIGNED NULL,
                items_json TEXT NOT NULL,
                code VARCHAR(40) NULL,
                discount INT UNSIGNED NOT NULL DEFAULT 0,
                subtotal INT UNSIGNED NOT NULL DEFAULT 0,
                phone VARCHAR(20) NULL,
                name VARCHAR(150) NULL,
                salesperson_id INT UNSIGNED NULL,
                status VARCHAR(10) NOT NULL DEFAULT 'active',
                order_id BIGINT UNSIGNED NULL,
                views INT UNSIGNED NOT NULL DEFAULT 0,
                opened_at DATETIME NULL,
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_cl_token (token),
                UNIQUE KEY uq_cl_ref (ref),
                KEY idx_cl_status (status, expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            foreach (['link_id' => 'BIGINT UNSIGNED NULL', 'gift_json' => 'TEXT NULL'] as $col => $def) {
                if (!(int) Database::value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['carts', $col])) {
                    Database::execute("ALTER TABLE carts ADD COLUMN `$col` $def");
                }
            }
            Orders::set('checkoutlinks.schema', self::SCHEMA);
        }
        self::$ready = true;
    }

    public static function url(string $token): string
    {
        $origin = rtrim((string) config('app.url', ''), '/');
        if ($origin === '') {
            $origin = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        return $origin . '/o/' . $token;
    }

    /**
     * The perfumes and the money of a link, checked against the catalogue (prices always from the store).
     * @param list<array{variant_id:int, qty:int}> $lines
     * @param array{amount?:float, percent?:float} $disc
     * @return array{lines:list<array<string,mixed>>, subtotal:int, discount:int, total:int, problems:list<string>}
     */
    public static function work(array $lines, array $disc): array
    {
        $out = [];
        $sub = 0;
        $problems = [];
        foreach ($lines as $l) {
            $v = Database::one('SELECT v.id, v.title, v.price, v.inventory_policy, v.track_inventory, v.inventory_qty, p.title AS ptitle, p.status FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [(int) $l['variant_id']]);
            if (!$v) {
                $problems[] = 'A perfume was not found (variant ' . (int) $l['variant_id'] . ').';
                continue;
            }
            $qty = max(1, min(99, (int) $l['qty']));
            if ($v['status'] !== 'active') {
                $problems[] = $v['ptitle'] . ' is not on sale now.';
            } elseif ($v['inventory_policy'] === 'deny' && (int) $v['track_inventory'] && $qty > (int) $v['inventory_qty']) {
                $problems[] = 'Only ' . max(0, (int) $v['inventory_qty']) . ' left of ' . $v['ptitle'] . ' (' . $v['title'] . ').';
            }
            $unit = (int) round((float) $v['price'] * 100);
            $sub += $unit * $qty;
            $out[] = ['variant_id' => (int) $v['id'], 'title' => (string) $v['ptitle'], 'variant_title' => (string) $v['title'], 'quantity' => $qty, 'price' => $unit / 100, 'line_total' => $unit * $qty / 100];
        }
        $off = 0;
        if ((float) ($disc['amount'] ?? 0) > 0) {
            $off = (int) round((float) $disc['amount'] * 100);
        } elseif ((float) ($disc['percent'] ?? 0) > 0) {
            $off = (int) round($sub * min(100.0, (float) $disc['percent']) / 100);
        }
        $off = max(0, min($sub, $off));
        if (!$out) {
            $problems[] = 'Add at least one perfume.';
        }
        return ['lines' => $out, 'subtotal' => $sub, 'discount' => $off, 'total' => $sub - $off, 'problems' => $problems];
    }

    /**
     * Makes the link (or gives back the one made with the same reference, so a double tap never makes two).
     * @return array<string,mixed>
     */
    public static function create(array $lines, array $disc, string $phone, string $name, int $spId, string $ref, int $keyId): array
    {
        self::ensure();
        if ($ref !== '') {
            $old = Database::one('SELECT * FROM checkout_links WHERE ref = ?', [$ref]);
            if ($old) {
                return self::out($old) + ['created' => false];
            }
        }
        $w = self::work($lines, $disc);
        if ($w['problems']) {
            throw new ApiException(implode(' ', $w['problems']), 422);
        }
        $expires = date('Y-m-d H:i:s', time() + self::HOURS * 3600);
        $code = null;
        if ($w['discount'] > 0) {
            // a one-time code for this link only: the checkout's own coupon rules apply it (and count it as used when the order is paid)
            for ($i = 0; $i < 5; $i++) {
                $code = 'WA' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
                if (!Database::value('SELECT COUNT(*) FROM discounts WHERE code = ?', [$code])) {
                    break;
                }
            }
            Database::insert('discounts', ['code' => $code, 'type' => 'fixed', 'value' => $w['discount'] / 100, 'max_uses' => 1, 'used_count' => 0, 'ends_at' => $expires, 'is_active' => 1]);
        }
        $alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
        $token = '';
        for ($t = 0; $t < 5; $t++) {
            $token = '';
            for ($i = 0; $i < 10; $i++) {
                $token .= $alpha[random_int(0, strlen($alpha) - 1)];
            }
            if (!Database::value('SELECT COUNT(*) FROM checkout_links WHERE token = ?', [$token])) {
                break;
            }
        }
        $id = Database::insert('checkout_links', [
            'token' => $token, 'ref' => $ref !== '' ? $ref : null, 'key_id' => $keyId ?: null,
            'items_json' => json_encode(array_map(static fn($l) => ['variant_id' => $l['variant_id'], 'qty' => $l['quantity']], $w['lines'])),
            'code' => $code, 'discount' => $w['discount'], 'subtotal' => $w['subtotal'], 'phone' => $phone !== '' ? $phone : null, 'name' => $name !== '' ? mb_substr($name, 0, 150) : null,
            'salesperson_id' => $spId ?: null, 'expires_at' => $expires,
        ]);
        return self::out(Database::one('SELECT * FROM checkout_links WHERE id = ?', [$id]) ?? []) + ['created' => true];
    }

    /** active | used | expired */
    public static function state(array $l): string
    {
        if ($l['status'] === 'used' || (int) ($l['order_id'] ?? 0) > 0) {
            return 'used';
        }
        return strtotime((string) $l['expires_at']) < time() ? 'expired' : 'active';
    }

    /** What the API answers about a link (also the WhatsApp text to send). */
    public static function out(array $l): array
    {
        $items = json_decode((string) $l['items_json'], true) ?: [];
        $w = self::work(array_map(static fn($x) => ['variant_id' => (int) $x['variant_id'], 'qty' => (int) $x['qty']], $items), ['amount' => (int) $l['discount'] / 100]);
        $rows = [];
        foreach ($w['lines'] as $x) {
            $rows[] = '- ' . $x['title'] . ($x['variant_title'] !== '' && $x['variant_title'] !== 'Default Title' ? ' (' . $x['variant_title'] . ')' : '') . ' x ' . $x['quantity'] . ' = ' . Orders::inr((float) $x['line_total']);
        }
        $name = trim((string) ($l['name'] ?? ''));
        $first = $name !== '' ? (string) strtok($name, ' ') : 'there';
        $url = self::url((string) $l['token']);
        $text = 'Hello ' . $first . ", your order from TM Perfume House is ready 🛍️\n\n" . implode("\n", $rows) . "\n"
            . ($w['discount'] > 0 ? 'Discount: -' . Orders::inr($w['discount'] / 100) . "\n" : '')
            . '*Total: ' . Orders::inr($w['total'] / 100) . "*\n\n"
            . "Tap to checkout (add your address, pay online or choose COD):\n" . $url
            . "\n\n🎁 Open the link: a little thank-you gift is waiting for you inside."
            . "\n\nThis link works till " . date('D, j M, g:i a', strtotime((string) $l['expires_at']) ?: time()) . '.';
        return ['token' => (string) $l['token'], 'url' => $url, 'state' => self::state($l), 'expires_at' => (string) $l['expires_at'], 'items' => $w['lines'],
            'subtotal' => $w['subtotal'] / 100, 'discount' => $w['discount'] / 100, 'total' => $w['total'] / 100, 'order_id' => $l['order_id'] === null ? null : (int) $l['order_id'],
            'order_number' => $l['order_id'] ? (string) Database::value('SELECT order_number FROM orders WHERE id = ?', [(int) $l['order_id']]) : null,
            'opened_at' => $l['opened_at'] ?? null, 'views' => (int) ($l['views'] ?? 0), 'created_at' => (string) ($l['created_at'] ?? ''),
            'whatsapp' => ['text' => $text]];
    }

    /** GET /o/TOKEN: fill this browser's cart and go to the checkout (or say why not). */
    public static function open(string $token): never
    {
        self::ensure();
        $l = preg_match('/^[a-z0-9]{6,20}$/', $token) ? Database::one('SELECT * FROM checkout_links WHERE token = ?', [$token]) : null;
        $bot = (bool) preg_match('/bot|crawl|spider|preview|facebookexternalhit|whatsapp|slurp/i', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $wa = Checkout::settings()['support_wa'] ?? '';
        $msg = static function (string $em, string $h, string $p) use ($wa): never {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: private, no-store');
            header('X-Robots-Tag: noindex, nofollow');
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . htmlspecialchars($h) . ' - TM Perfume House</title>'
                . '<style>body{margin:0;font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#FFF8F1;color:#2B2622;display:grid;place-items:center;min-height:100vh;padding:16px;box-sizing:border-box}'
                . '.c{background:#fff;border:1px solid #F0E4D8;border-radius:22px;padding:30px 20px;max-width:420px;width:100%;text-align:center;box-shadow:0 12px 32px -18px rgba(150,70,10,.35)}.e{font-size:44px}h1{font-size:22px;margin:8px 0}p{color:#7A6E64;margin:6px 0}'
                . 'a{display:inline-block;margin-top:14px;background:#1FB855;color:#fff;border-radius:14px;padding:11px 18px;font-weight:800;text-decoration:none}a.s{background:#FF7A2F}</style></head><body><div class="c"><div class="e">' . $em . '</div><h1>' . htmlspecialchars($h) . '</h1><p>' . $p . '</p>'
                . ($wa !== '' ? '<a href="https://wa.me/' . htmlspecialchars((string) $wa) . '">Chat with us on WhatsApp</a>' : '') . '<br><a class="s" href="/">Visit the shop</a></div></body></html>';
            exit;
        };
        if (!$l) {
            http_response_code(404);
            $msg('🔗', 'This link is not valid', 'Please check the link, or WhatsApp us and we will send a new one.');
        }
        $st = self::state($l);
        if ($st === 'used') {
            $msg('✅', 'This order is already placed', 'Thank you! Your order ' . htmlspecialchars((string) Database::value('SELECT order_number FROM orders WHERE id = ?', [(int) $l['order_id']])) . ' is confirmed.');
        }
        if ($st === 'expired') {
            $msg('⏳', 'This link has expired', 'Please WhatsApp us and we will send you a new one.');
        }
        if ($bot) {           // a link preview (WhatsApp / Facebook): do not touch any cart
            $msg('🛍️', 'Your order is ready', 'Tap to open your checkout.');
        }
        $items = json_decode((string) $l['items_json'], true) ?: [];
        \App\Theme\Cart::fillFromLink(array_map(static fn($x) => ['variant_id' => (int) $x['variant_id'], 'qty' => (int) $x['qty']], $items), $l['code'] !== null ? (string) $l['code'] : null, (int) $l['id']);
        Database::execute('UPDATE checkout_links SET views = views + 1, opened_at = COALESCE(opened_at, NOW()) WHERE id = ?', [(int) $l['id']]);
        header('Cache-Control: private, no-store');
        header('Location: /checkout', true, 303);
        exit;
    }

    public static function byId(int $id): ?array
    {
        self::ensure();
        return $id > 0 ? (Database::one('SELECT * FROM checkout_links WHERE id = ?', [$id]) ?: null) : null;
    }

    /**
     * The total agreed on a link (paise), when the cart still holds exactly the link's perfumes and the link is still open; else null.
     * @param list<array<string,mixed>> $lines the checkout's own lines (variant_id, qty)
     */
    public static function agreedFor(int $linkId, array $lines): ?int
    {
        $l = self::byId($linkId);
        if (!$l || self::state($l) !== 'active') {
            return null;
        }
        $want = [];
        foreach (json_decode((string) $l['items_json'], true) ?: [] as $x) {
            $want[(int) $x['variant_id']] = ($want[(int) $x['variant_id']] ?? 0) + (int) $x['qty'];
        }
        $have = [];
        foreach ($lines as $x) {
            if (empty($x['gift'])) {
                $have[(int) $x['variant_id']] = ($have[(int) $x['variant_id']] ?? 0) + (int) $x['qty'];
            }
        }
        ksort($want);
        ksort($have);
        return $want && $want === $have ? max(0, (int) $l['subtotal'] - (int) $l['discount']) : null;
    }

    /** Called by Checkout::confirm when the order of a link is paid / placed (inside its transaction). */
    public static function used(int $linkId, int $orderId): void
    {
        $l = self::byId($linkId);
        if (!$l) {
            return;
        }
        Database::execute("UPDATE checkout_links SET status = 'used', order_id = ? WHERE id = ? AND order_id IS NULL", [$orderId, $linkId]);
        if ((int) ($l['salesperson_id'] ?? 0) > 0) {
            try {
                Database::execute('UPDATE orders SET salesperson_id = ? WHERE id = ?', [(int) $l['salesperson_id'], $orderId]);
            } catch (\Throwable) {
            }
        }
        $sp = (int) ($l['salesperson_id'] ?? 0) > 0 ? (string) Database::value('SELECT name FROM salespeople WHERE id = ?', [(int) $l['salesperson_id']]) : '';
        Orders::event($orderId, 'note', 'Placed from a checkout link sent in the WhatsApp chat' . ($sp !== '' ? ' by ' . $sp : '') . ($l['code'] ? ' (agreed discount ' . Orders::inr((int) $l['discount'] / 100) . ', code ' . $l['code'] . ')' : '') . '.', ['name' => 'Website']);
    }
}
