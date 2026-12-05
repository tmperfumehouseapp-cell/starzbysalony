<?php
/**
 * CartDrawerFront: the public side of your own cart drawer.
 *
 *   GET  /tm-cart/drawer?v=N   the drawer script (design + texts inside). Every page loads it with one <script> tag.
 *   GET  /tm-cart/engine       the same script without settings (the admin preview uses it)
 *   GET  /tm-cart/extra        what the drawer shows besides the cart lines: the upsell products and the applied coupon
 *   POST /tm-cart/coupon       apply or remove a coupon code
 *
 * The lines, quantities and prices come from the existing /cart.js, /cart/add.js and /cart/change.js (see Cart.php).
 * When the drawer is switched off in the admin nothing changes on the website: no script tag, the theme's own drawer works.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Database;
use App\Services\CartDrawer;

final class CartDrawerFront
{
    /** The one script tag added to every page, or '' when the drawer is off. */
    public static function tag(): string
    {
        if (!CartDrawer::enabled()) {
            return '';
        }
        // settings version + the script file's date: a new design or a new script both give a new address
        return '<script src="/tm-cart/drawer?v=' . CartDrawer::load()['version'] . '.' . (int) @filemtime(__DIR__ . '/cart-drawer.js') . '" defer></script>';
    }

    /** Adds the tag before </body>. Pages that are not HTML pass through untouched. */
    public static function inject(string $html): string
    {
        $tag = self::tag();
        if ($tag === '' || stripos($html, '</body>') === false || str_contains($html, '/tm-cart/drawer')) {
            return $html;
        }
        $pos = strripos($html, '</body>');
        return substr($html, 0, $pos) . $tag . substr($html, $pos);
    }

    /** Answers a /tm-cart/... address. Returns false when it is not one. */
    public static function handle(string $method, string $path): bool
    {
        if (!str_starts_with($path, '/tm-cart/')) {
            return false;
        }
        try {
            if ($method === 'GET' && $path === '/tm-cart/drawer') {
                self::script();
            } elseif ($method === 'GET' && $path === '/tm-cart/engine') {
                header('Content-Type: application/javascript; charset=utf-8');
                header('Cache-Control: no-cache');
                echo self::engine();
                exit;
            } elseif ($method === 'GET' && $path === '/tm-cart/extra') {
                self::json(self::extra());
            } elseif ($method === 'GET' && $path === '/tm-cart/suggest') {
                self::json(self::suggest());
            } elseif ($method === 'POST' && $path === '/tm-cart/coupon') {
                self::json(self::coupon(self::body()));
            } else {
                self::json(['error' => 'Not found'], 404);
            }
        } catch (\Throwable $e) {
            app_log('tm-cart error: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            self::json(['error' => 'Something went wrong. Please try again.'], 500);
        }
        return true;
    }

    // ------------------------------------------------------------------
    // The script
    // ------------------------------------------------------------------

    private static function script(): never
    {
        $row = CartDrawer::load();
        $file = __DIR__ . '/cart-drawer.js';
        if (!$row['enabled'] || !is_file($file)) {
            http_response_code(200);
            header('Content-Type: application/javascript; charset=utf-8');
            header('Cache-Control: no-cache');
            echo '/* cart drawer is off */';
            exit;
        }
        $cfg = json_encode(CartDrawer::forScript($row['config'], $row['version']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
        $body = (string) file_get_contents($file) . "\nwindow.TMCart && window.TMCart.init(" . $cfg . ");\n";
        $etag = '"' . md5($body) . '"';
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        header('ETag: ' . $etag);
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            exit;
        }
        echo $body;
        exit;
    }

    /** The engine alone (no settings): the admin preview loads it. Not used by the website. */
    public static function engine(): string
    {
        $file = __DIR__ . '/cart-drawer.js';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    // ------------------------------------------------------------------
    // Upsell + coupon
    // ------------------------------------------------------------------

    private static function extra(): array
    {
        $cfg = CartDrawer::load()['config'];
        if (isset($_GET['store'])) {                // the new store's cart: always a row of 8 products to add
            $cfg['upsell']['on'] = true;
            $cfg['upsell']['limit'] = max(8, (int) $cfg['upsell']['limit']);
        }
        $cart = Cart::json();
        $inCart = array_values(array_unique(array_map('intval', array_column($cart['items'], 'product_id'))));
        $empty = $cart['item_count'] === 0 || isset($_GET['empty']);
        $upsell = [];
        if ($empty ? $cfg['empty']['show_products'] : $cfg['upsell']['on']) {
            $upsell = self::upsell($cfg, $inCart, $empty);
        }
        $c = self::row();
        $coupon = null;
        if ($c && (string) $c['discount_code'] !== '' && $cfg['coupon']['on']) {
            $r = self::check((string) $c['discount_code'], (int) $cart['total_price'], $cfg['coupon']['mode']);
            $coupon = $r['ok'] ? ['code' => $r['code'], 'amount' => $r['amount'], 'free_shipping' => $r['free_shipping'], 'note' => $r['note']] : null;
            if ($coupon === null && $cfg['coupon']['mode'] === 'store') {
                // a code that stopped being valid (cart changed, code ended): keep it saved, show it as waiting
                $coupon = ['code' => (string) $c['discount_code'], 'amount' => 0, 'free_shipping' => false, 'note' => $r['message'], 'waiting' => true];
            }
        }
        // for the store's cart: reward steps (free delivery ...) and the combo offers that are on
        $tiers = [];
        if ($cfg['progress']['on']) {
            foreach ((array) $cfg['progress']['tiers'] as $t) {
                $amt = (int) round((float) ($t['amount'] ?? 0) * 100);
                if ($amt > 0) {
                    $tiers[] = ['amount' => $amt, 'label' => (string) ($t['label'] ?? ''), 'before' => (string) ($t['before'] ?? ''), 'after' => (string) ($t['after'] ?? ''), 'icon' => (string) ($t['icon'] ?? '')];
                }
            }
            usort($tiers, static fn($a, $b) => $a['amount'] <=> $b['amount']);
        }
        // the combo list shows only public deals: never code deals (like a staff test code); when some deals are
        // ticked "Show as offer card" in Discounts > Bundle deals, only those
        $pub = array_values(array_filter(\App\Services\Bundles::active(), static fn(array $d) => ($d['mode'] ?? '') !== 'coupon' && ($d['code'] ?? '') === ''));
        $picked = array_values(array_filter($pub, static fn(array $d) => !empty($d['show_card'])));
        // each deal also gets its box: bottles, size, price, the usual price ("was") and the price per bottle, so the cart can show the saving
        $deals = array_map(static function (array $d): array {
            $out = ['id' => (int) $d['id'], 'title' => \App\Services\Bundles::title($d), 'box' => null];
            try {
                $box = \App\Services\OfferPages::box($d);
                if ($box !== null && $box['qty'] > 0) {
                    $was = (int) ($d['compare_price'] ?? 0);
                    if ($was <= $box['price']) {
                        $was = $box['qty'] * \App\Services\OfferPages::usualPrice($box['size']);
                    }
                    $out['box'] = ['qty' => $box['qty'], 'size' => $box['size'], 'price' => $box['price'], 'each' => (int) round($box['price'] / $box['qty']), 'was' => $was > $box['price'] ? $was : 0];
                }
            } catch (\Throwable $e) {
                app_log('cart deals box: ' . $e->getMessage());
            }
            return $out;
        }, array_slice($picked ?: $pub, 0, 6));
        return ['upsell' => $upsell, 'coupon' => $coupon, 'tiers' => $tiers, 'deals' => $deals];
    }

    /** The "You may also like" row of the /cart page (does not depend on the drawer being on). Params: empty=1 for best sellers. */
    private static function suggest(): array
    {
        $cart = Cart::json();
        $inCart = array_values(array_unique(array_map('intval', array_column($cart['items'], 'product_id'))));
        $empty = $cart['item_count'] === 0 || isset($_GET['empty']);
        $cfg = ['upsell' => ['limit' => 8, 'source' => 'auto', 'collection' => '', 'product_ids' => []], 'empty' => ['collection' => '']];
        return ['items' => self::upsell($cfg, $inCart, $empty)];
    }

    /** @return array<string,mixed> */
    private static function coupon(array $in): array
    {
        $cfg = CartDrawer::load()['config'];
        if (!$cfg['coupon']['on']) {
            return ['ok' => false, 'message' => 'Coupons are not available.'];
        }
        $c = self::row();
        if (!$c) {
            return ['ok' => false, 'message' => 'Add something to your cart first.'];
        }
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        if ($code === '') {                                               // remove
            Database::execute('UPDATE carts SET discount_code = NULL WHERE id = ?', [(int) $c['id']]);
            return ['ok' => true, 'removed' => true];
        }
        if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code)) {
            return ['ok' => false, 'message' => 'This code does not look right. Check it and try again.'];
        }
        if (\App\Core\Throttle::blocked('coupon', 15, 600)) {          // stops guessing private codes by trying many
            return ['ok' => false, 'message' => 'Too many codes tried. Please wait 10 minutes and try again.'];
        }
        $total = (int) Cart::json()['total_price'];
        $r = self::check($code, $total, $cfg['coupon']['mode']);
        if (!$r['ok']) {
            \App\Core\Throttle::hit('coupon');
            return ['ok' => false, 'message' => $r['message']];
        }
        Database::execute('UPDATE carts SET discount_code = ? WHERE id = ?', [$r['code'], (int) $c['id']]);
        return ['ok' => true, 'coupon' => ['code' => $r['code'], 'amount' => $r['amount'], 'free_shipping' => $r['free_shipping'], 'note' => $r['note']]];
    }

    /**
     * Is the code usable for this cart, and what does it save (an estimate, in paise)?
     * mode "store": checked against the discounts table. mode "checkout": any well formed code is kept and checked later at checkout.
     * @return array{ok:bool,code:string,amount:int,free_shipping:bool,note:string,message:string}
     */
    private static function check(string $code, int $totalPaise, string $mode): array
    {
        $code = strtoupper(trim($code));
        $no = static fn(string $m): array => ['ok' => false, 'code' => $code, 'amount' => 0, 'free_shipping' => false, 'note' => '', 'message' => $m];
        $deal = \App\Services\Bundles::byCode($code);
        if ($deal !== null) {                     // a bundle-deal coupon: the price change is already inside the cart total
            $r = \App\Services\Bundles::price(Cart::priceLines(Cart::json()['items']), $code);
            if ($r['coupon'] && $r['coupon']['ok']) {
                return ['ok' => true, 'code' => $code, 'amount' => 0, 'free_shipping' => false, 'note' => 'Bundle price applied', 'message' => ''];
            }
            return $no($r['coupon']['message'] ?? 'Add the items for this bundle to use this code.');
        }
        if (!\App\Services\Bundles::stackCoupons() && (int) (Cart::json()['tm_bundle']['saving'] ?? 0) > 0) {
            return $no('Your bundle price already includes the savings, so a coupon cannot be added on top.');
        }
        if ($mode === 'checkout') {
            return ['ok' => true, 'code' => $code, 'amount' => 0, 'free_shipping' => false, 'note' => 'Checked at checkout', 'message' => ''];
        }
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
        $min = $d['min_subtotal'] === null ? 0 : (int) round((float) $d['min_subtotal'] * 100);
        if ($totalPaise < $min) {
            return $no('Add ' . self::rupees($min - $totalPaise) . ' more to use this code.');
        }
        $amount = 0;
        $free = false;
        $note = '';
        $restricted = trim((string) ($d['applies_to_json'] ?? '')) !== '' && trim((string) $d['applies_to_json']) !== '[]' && trim((string) $d['applies_to_json']) !== '{}';
        if ($d['type'] === 'free_shipping') {
            $free = true;
        } elseif ($restricted || $d['type'] === 'bxgy') {
            $note = 'Applied at checkout';
        } elseif ($d['type'] === 'percent') {
            $amount = (int) round($totalPaise * (float) $d['value'] / 100);
        } else {
            $amount = min($totalPaise, (int) round((float) $d['value'] * 100));
        }
        return ['ok' => true, 'code' => strtoupper((string) $d['code']), 'amount' => $amount, 'free_shipping' => $free, 'note' => $note, 'message' => ''];
    }

    private static function rupees(int $paise): string
    {
        return '₹' . number_format($paise / 100, $paise % 100 ? 2 : 0);
    }

    /** @return array<string,mixed>|null */
    private static function row(): ?array
    {
        $t = Cart::token();
        return $t === '' ? null : Database::one('SELECT id, discount_code FROM carts WHERE token = ?', [$t]);
    }

    // ------------------------------------------------------------------
    // Which products the drawer suggests (also used by the admin preview)
    // ------------------------------------------------------------------

    /**
     * @param array<int,int> $exclude product ids already in the cart
     * @return array<int,array<string,mixed>>
     */
    public static function upsell(array $cfg, array $exclude, bool $empty): array
    {
        $limit = $empty ? 6 : (int) $cfg['upsell']['limit'];
        $ids = [];
        $handle = $empty ? (string) $cfg['empty']['collection'] : ($cfg['upsell']['source'] === 'collection' ? (string) $cfg['upsell']['collection'] : '');
        $src = $empty ? ($handle !== '' ? 'collection' : 'best') : (string) $cfg['upsell']['source'];

        if ($src === 'products') {
            $ids = array_map('intval', $cfg['upsell']['product_ids']);
        } elseif ($src === 'collection' && $handle !== '') {
            $ids = array_map('intval', array_column(Database::all(
                'SELECT cp.product_id FROM collection_products cp JOIN collections c ON c.id = cp.collection_id WHERE c.handle = ? ORDER BY cp.position LIMIT 60', [$handle]), 'product_id'));
        } elseif ($src === 'auto' && $exclude) {
            $in = implode(',', array_map('intval', $exclude));
            $ids = array_map('intval', array_column(Database::all(
                "SELECT related_product_id AS id FROM product_relations WHERE product_id IN ($in)
                  ORDER BY (relation = 'complementary') DESC, position LIMIT 60"), 'id'));
        }
        $ids = array_values(array_diff(array_unique($ids), array_map('intval', $exclude)));

        $out = self::cards($ids, $limit);
        if (count($out) < $limit && in_array($src, ['auto', 'best'], true)) {      // fill with best sellers
            $have = array_merge($exclude, array_column($out, 'id'));
            $extra = array_map('intval', array_column(Database::all(
                "SELECT id FROM products WHERE status = 'active' ORDER BY units_sold DESC, id LIMIT 40"), 'id'));
            $out = array_merge($out, self::cards(array_values(array_diff($extra, $have)), $limit - count($out)));
        }
        return $out;
    }

    /**
     * Product cards for the drawer, in the order of $ids. A product with no available variant is skipped.
     * @param array<int,int> $ids
     * @return array<int,array<string,mixed>>
     */
    /** Product cards (same shape as the upsell) for these product ids, for other pages (e.g. the checkout). */
    public static function cardsFor(array $ids, int $limit): array
    {
        return $ids ? self::cards($ids, $limit) : [];
    }

    private static function cards(array $ids, int $limit): array
    {
        $out = [];
        foreach (array_chunk($ids, 24) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            $rows = Database::all(
                "SELECT p.id, p.handle, p.title, p.featured_image, p.units_sold, p.rating,
                        (SELECT v.id FROM product_variants v WHERE v.product_id = p.id AND v.channel <> 'admin' AND (v.track_inventory = 0 OR v.inventory_qty > 0 OR v.inventory_policy = 'continue') ORDER BY REPLACE(LOWER(v.option1), ' ', '') = '50ml' DESC, v.position, v.id LIMIT 1) AS vid
                   FROM products p WHERE p.status = 'active' AND p.id IN ($in) ORDER BY FIELD(p.id, $in)"
            );
            foreach ($rows as $r) {
                if ($r['vid'] === null) {
                    continue;
                }
                $v = Database::one('SELECT price, compare_at_price, title, option1, (SELECT COUNT(*) FROM product_variants x WHERE x.product_id = ? AND x.channel <> \'admin\') AS n FROM product_variants WHERE id = ?', [(int) $r['id'], (int) $r['vid']]);
                $img = (string) $r['featured_image'];
                if ($img === '' || $img[0] !== '/') {
                    $o = Database::value("SELECT src_original FROM product_images WHERE product_id = ? AND media_type = 'image' ORDER BY position, id LIMIT 1", [(int) $r['id']]);
                    $img = is_string($o) && preg_match('#^https://cdn\.shopify\.com/#', $o) ? $o . (str_contains($o, '?') ? '&' : '?') . 'width=400' : '';
                } else {
                    $img = (string) preg_replace('/\.webp$/', '-480.webp', $img);
                }
                $out[] = [
                    'id' => (int) $r['id'], 'handle' => (string) $r['handle'], 'title' => (string) $r['title'], 'image' => $img,
                    'variant_id' => (int) $r['vid'], 'price' => (int) round((float) $v['price'] * 100),
                    'compare' => $v['compare_at_price'] === null ? null : (int) round((float) $v['compare_at_price'] * 100),
                    'options' => (int) $v['n'] > 1,
                    'sold' => (int) $r['units_sold'], 'rating' => $r['rating'] === null ? null : round((float) $r['rating'], 1),
                    'vtitle' => (int) $v['n'] > 1 ? (string) ($v['option1'] ?: $v['title']) : '',
                ];
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------

    private static function body(): array
    {
        $raw = (string) file_get_contents('php://input');
        $j = json_decode($raw, true);
        return is_array($j) ? $j : $_POST;
    }

    private static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}