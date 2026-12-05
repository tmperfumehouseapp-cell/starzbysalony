<?php
/**
 * Cart: the visitor's shopping cart (tables carts + cart_items, found by the "cart" cookie) and the Shopify cart
 * endpoints the theme's JavaScript calls: /cart.js, /cart/add(.js), /cart/change(.js), /cart/update(.js), /cart/clear(.js),
 * and /discount/CODE. Also builds the `cart` object that Liquid sees.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Database;

final class Cart
{
    private const COOKIE = 'cart';
    private const DAYS = 60;

    private static ?array $row = null;
    private static bool $loaded = false;

    // ------------------------------------------------------------------ cart row

    public static function token(): string
    {
        $t = (string) ($_COOKIE[self::COOKIE] ?? '');
        return preg_match('/^[a-f0-9]{40}$/', $t) ? $t : '';
    }

    /** @return array<string,mixed>|null */
    private static function row(bool $create = false): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $t = self::token();
            self::$row = $t !== '' ? Database::one('SELECT * FROM carts WHERE token = ?', [$t]) : null;
        }
        if (self::$row === null && $create) {
            $t = bin2hex(random_bytes(20));
            $id = Database::insert('carts', ['token' => $t]);
            self::$row = Database::one('SELECT * FROM carts WHERE id = ?', [$id]);
            $_COOKIE[self::COOKIE] = $t;
            if (!headers_sent()) {
                setcookie(self::COOKIE, $t, ['expires' => time() + self::DAYS * 86400, 'path' => '/', 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
            }
        }
        return self::$row;
    }

    /** Forget what was loaded (after a change). */
    private static function reset(): void
    {
        self::$loaded = false;
        self::$row = null;
    }

    /**
     * A checkout link from the WhatsApp chat (Services/CheckoutLinks.php) was opened: this browser's cart becomes exactly the link's perfumes,
     * with its one-time discount code, and remembers the link (so the checkout shows the gift perfume offer and the order is tied to the link).
     * @param list<array{variant_id:int, qty:int}> $lines
     */
    public static function fillFromLink(array $lines, ?string $code, int $linkId): void
    {
        $c = self::row(true);
        $id = (int) $c['id'];
        Database::execute('DELETE FROM cart_items WHERE cart_id = ?', [$id]);
        foreach ($lines as $l) {
            Database::insert('cart_items', ['cart_id' => $id, 'variant_id' => (int) $l['variant_id'], 'quantity' => max(1, (int) $l['qty'])]);
        }
        Database::execute('UPDATE carts SET discount_code = ?, link_id = ?, gift_json = NULL WHERE id = ?', [$code, $linkId, $id]);
        self::reset();
    }

    /** The link and the gift choice saved on this browser's cart: [link_id, gift choice or null = "not chosen yet"]. */
    public static function linkState(): array
    {
        $c = self::row();
        if (!$c || !array_key_exists('link_id', $c)) {
            return [0, null];
        }
        $g = $c['gift_json'] ?? null;
        $g = $g === null ? null : (json_decode((string) $g, true) ?: []);
        return [(int) ($c['link_id'] ?? 0), is_array($g) ? array_values(array_map('intval', $g)) : null];
    }

    /** Saves the gift perfumes the customer chose at checkout (variant ids; [] = removed). */
    public static function setGifts(array $vids): void
    {
        $c = self::row();
        if ($c) {
            Database::execute('UPDATE carts SET gift_json = ? WHERE id = ?', [json_encode(array_values(array_map('intval', $vids))), (int) $c['id']]);
            self::reset();
        }
    }

    public static function hasCart(): bool
    {
        return self::token() !== '';
    }

    // ------------------------------------------------------------------ reading

    /**
     * Lines with everything the cart needs.
     * @return list<array<string,mixed>>
     */
    private static function lines(): array
    {
        $c = self::row();
        if (!$c) {
            return [];
        }
        // owner (2 Dec 2026): 10 ml (admin-only sizes) is never sold on the website. A customer cart (not opened from a
        // sales team checkout link) loses such a line, also one saved before 10 ml became admin only.
        if (empty($c['link_id'])) {
            Database::execute("DELETE ci FROM cart_items ci JOIN product_variants v ON v.id = ci.variant_id WHERE ci.cart_id = ? AND v.channel = 'admin'", [(int) $c['id']]);
        }
        $items = Database::all('SELECT * FROM cart_items WHERE cart_id = ? ORDER BY id', [(int) $c['id']]);
        if (!$items) {
            return [];
        }
        // Two quick "Add to cart" taps can save the same item twice. Two rows with the same line key would each get the
        // whole bundle discount (charging too little), so they are joined into one row here.
        $seen = [];
        foreach ($items as $i => $it) {
            $k = $it['variant_id'] . '|' . ($it['properties_json'] ?? '') . '|' . ($it['bundle_key'] ?? '');
            if (!isset($seen[$k])) {
                $seen[$k] = $i;
                continue;
            }
            $first = $seen[$k];
            $items[$first]['quantity'] = (int) $items[$first]['quantity'] + (int) $it['quantity'];
            Database::execute('UPDATE cart_items SET quantity = ? WHERE id = ?', [$items[$first]['quantity'], (int) $items[$first]['id']]);
            Database::execute('DELETE FROM cart_items WHERE id = ?', [(int) $it['id']]);
            unset($items[$i]);
        }
        $items = array_values($items);
        $vids = array_values(array_unique(array_map(fn($i) => (int) $i['variant_id'], $items)));
        $in = implode(',', array_fill(0, count($vids), '?'));
        $variants = [];
        foreach (Database::all("SELECT v.*, p.title AS p_title, p.handle AS p_handle, p.vendor AS p_vendor, p.product_type AS p_type FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id IN ($in)", $vids) as $v) {
            $variants[(int) $v['id']] = $v;
        }
        $out = [];
        foreach ($items as $it) {
            $v = $variants[(int) $it['variant_id']] ?? null;
            if (!$v) {
                continue;
            }
            $out[] = ['item' => $it, 'v' => $v];
        }
        return $out;
    }

    /** One picture row for a variant: its own, otherwise the product's first. */
    private static function picture(array $v): ?array
    {
        $im = null;
        if (!empty($v['image_id'])) {
            $im = Database::one('SELECT * FROM product_images WHERE id = ?', [(int) $v['image_id']]);
        }
        return $im ?: Database::one("SELECT * FROM product_images WHERE product_id = ? AND media_type = 'image' ORDER BY position, id LIMIT 1", [(int) $v['product_id']]);
    }

    /** @return array<string,mixed> one line as /cart.js shows it */
    private static function lineJson(array $L, int $index): array
    {
        $it = $L['item'];
        $v = $L['v'];
        $qty = (int) $it['quantity'];
        $price = Data::cents($v['price']);
        $props = $it['properties_json'] ? (json_decode((string) $it['properties_json'], true) ?: []) : [];
        $pic = self::picture($v);
        $src = $pic ? Data::imgSrc($pic) : null;
        $w = (int) ($pic['width'] ?? 0);
        $h = (int) ($pic['height'] ?? 0);
        $opts = array_values(array_filter([$v['option1'], $v['option2'], $v['option3']], fn($x) => $x !== null && $x !== ''));
        $names = array_column(Database::all('SELECT name FROM product_options WHERE product_id = ? ORDER BY position', [(int) $v['product_id']]), 'name');
        $owv = [];
        foreach ($opts as $i => $o) {
            $owv[] = ['name' => (string) ($names[$i] ?? 'Option ' . ($i + 1)), 'value' => $o];
        }
        $default = count($names) === 0 || (count($names) === 1 && ($names[0] ?? '') === 'Title');
        $title = (string) $v['p_title'];
        $vt = $default ? '' : (string) $v['title'];
        return [
            'id' => (int) $v['id'],
            'key' => (int) $v['id'] . ':' . md5((string) ($it['properties_json'] ?? '') . '|' . (string) ($it['bundle_key'] ?? '')),
            'properties' => $props ?: new \stdClass(),
            'quantity' => $qty,
            'variant_id' => (int) $v['id'],
            'product_id' => (int) $v['product_id'],
            'sku' => $v['sku'] !== '' ? $v['sku'] : null,
            'title' => $vt !== '' ? $title . ' - ' . $vt : $title,
            'vendor' => (string) $v['p_vendor'],
            'product_title' => $title,
            'product_description' => '',
            'product_type' => (string) $v['p_type'],
            'url' => '/products/' . $v['p_handle'] . '?variant=' . (int) $v['id'],
            'handle' => (string) $v['p_handle'],
            'image' => $src,
            'featured_image' => $src ? ['aspect_ratio' => $w && $h ? round($w / $h, 6) : 1.0, 'alt' => (string) ($pic['alt'] ?? ''), 'height' => $h ?: null, 'url' => $src, 'width' => $w ?: null] : null,
            'price' => $price,
            'original_price' => $price,
            'discounted_price' => $price,
            'line_price' => $price * $qty,
            'original_line_price' => $price * $qty,
            'final_price' => $price,
            'final_line_price' => $price * $qty,
            'total_discount' => 0,
            'discounts' => [],
            'grams' => (int) $v['weight_grams'],
            'requires_shipping' => (bool) $v['requires_shipping'],
            'taxable' => (bool) $v['taxable'],
            'gift_card' => false,
            'options_with_values' => $owv,
            'variant_options' => $opts,
            'variant_title' => $vt !== '' ? $vt : null,
            'product_has_only_default_variant' => $default,
            'quantity_rule' => ['min' => 1, 'max' => null, 'increment' => 1],
            'has_components' => false,
            'unit_price_measurement' => null,
            'selling_plan_allocation' => null,
            'line_level_discount_allocations' => [],
            'line_level_total_discount' => 0,
            'index' => $index,
        ];
    }

    /** @return array<string,mixed> the cart as /cart.js shows it */
    public static function json(): array
    {
        $c = self::row();
        $items = [];
        $i = 0;
        foreach (self::lines() as $L) {
            $items[] = self::lineJson($L, $i++);
        }
        $bundle = self::bundles($items, $c ? (string) ($c['discount_code'] ?? '') : '');
        $gross = array_sum(array_column($items, 'line_price'));
        $total = array_sum(array_column($items, 'final_line_price'));
        $count = array_sum(array_column($items, 'quantity'));
        return [
            'tm_bundle' => $bundle,
            'token' => $c ? (string) $c['token'] : '',
            'note' => $c && $c['note'] !== null && $c['note'] !== '' ? (string) $c['note'] : null,
            'attributes' => new \stdClass(),
            'original_total_price' => $gross,
            'total_price' => $total,
            'total_discount' => $gross - $total,
            'total_weight' => (float) array_sum(array_map(fn($x) => $x['grams'] * $x['quantity'], $items)),
            'item_count' => $count,
            'items' => $items,
            'requires_shipping' => (bool) array_filter($items, fn($x) => $x['requires_shipping']),
            'currency' => 'INR',
            'items_subtotal_price' => $total,
            'cart_level_discount_applications' => [],
        ];
    }

    /**
     * Cart lines in the shape the bundle engine wants.
     * @param list<array<string,mixed>> $items lines as json() builds them
     * @return list<array<string,mixed>>
     */
    public static function priceLines(array $items): array
    {
        $lines = [];
        foreach ($items as $x) {
            $lines[] = ['key' => (string) $x['key'], 'variant_id' => (int) $x['variant_id'], 'product_id' => (int) $x['product_id'],
                'qty' => (int) $x['quantity'], 'unit' => (int) $x['price'], 'option1' => (string) ($x['variant_options'][0] ?? ''),
                'product_type' => (string) $x['product_type']];
        }
        return $lines;
    }

    /**
     * Applies the bundle deals (Discounts > Bundle deals) to the lines: lowers final_price / final_line_price and
     * fills the discount fields the theme already reads. Returns what the drawer needs (saving, working deals, next goal).
     * If anything goes wrong the cart is shown at normal prices rather than breaking.
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    private static function bundles(array &$items, string $code): array
    {
        $none = ['saving' => 0, 'applied' => [], 'hint' => null, 'coupon' => null];
        if (!$items) {
            return $none;
        }
        try {
            $r = \App\Services\Bundles::price(self::priceLines($items), $code);
        } catch (\Throwable $e) {
            app_log('bundles error: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            return $none;
        }
        $titleByKey = [];
        foreach ($r['applied'] as $a) {
            foreach (array_keys($a['keys']) as $k) {
                $titleByKey[$k][] = $a['title'];
            }
        }
        foreach ($items as &$x) {
            // owner, 28 Nov 2026: the free chain of a combo cannot be taken out while the combo is complete
            if (!empty($r['gift_keys'][$x['key']])) {
                $x['combo_gift'] = (int) $r['gift_keys'][$x['key']];
            }
            $off = (int) ($r['discounts'][$x['key']] ?? 0);
            if ($off <= 0) {
                continue;
            }
            $off = min($off, (int) $x['line_price']);                // a line can never cost less than nothing
            $line = (int) $x['line_price'] - $off;
            $x['final_line_price'] = $line;
            $x['discounted_price'] = (int) round($line / max(1, (int) $x['quantity']));
            $x['final_price'] = $x['discounted_price'];
            $x['total_discount'] = $off;
            $x['line_level_total_discount'] = $off;
            $title = implode(' + ', array_unique($titleByKey[$x['key']] ?? ['Bundle deal']));
            $x['discounts'] = [['amount' => $off, 'title' => $title]];
            $x['line_level_discount_allocations'] = [['amount' => $off, 'discount_application' => ['type' => 'automatic', 'key' => 'bundle', 'title' => $title, 'description' => $title, 'value' => $off, 'value_type' => 'fixed_amount', 'allocation_method' => 'across', 'target_selection' => 'entitled', 'target_type' => 'line_item', 'total_allocated_amount' => $off]]];
        }
        unset($x);
        return ['saving' => (int) $r['saving'], 'applied' => $r['applied'], 'hint' => $r['hint'], 'coupon' => $r['coupon']];
    }

    /** The `cart` object for Liquid: like json(), plus product / variant / image objects on every line. */
    public static function liquid(): array
    {
        $j = self::json();
        $vmap = [];
        foreach (self::lines() as $L) {
            $vmap[] = $L['v'];
        }
        $items = [];
        foreach ($j['items'] as $n => $it) {
            $v = $vmap[$n] ?? null;
            if ($v) {
                $pid = (int) $v['product_id'];
                $vid = (int) $v['id'];
                $it['product'] = function () use ($pid) {
                    $r = Database::one('SELECT * FROM products WHERE id = ?', [$pid]);
                    return $r ? Data::product($r) : null;
                };
                $it['variant'] = function () use ($pid, $vid) {
                    $r = Database::one('SELECT * FROM products WHERE id = ?', [$pid]);
                    if (!$r) {
                        return null;
                    }
                    foreach (Data::product($r)['variants']() as $x) {
                        if ($x['id'] === $vid) {
                            return $x;
                        }
                    }
                    return null;
                };
                $pic = self::picture($v);
                $it['image'] = $pic ? Data::image($pic, $pid) : null;
                $it['featured_image'] = $it['image'];
            }
            $it['properties'] = is_object($it['properties']) ? [] : $it['properties'];
            $items[] = $it;
        }
        $j['items'] = $items;
        $j['empty?'] = !$items;
        $j['empty'] = !$items;
        $j['currency'] = ['iso_code' => 'INR', 'symbol' => '₹'];
        $j['attributes'] = [];
        $j['taxes_included'] = true;
        $j['discount_applications'] = [];
        return $j;
    }

    // ------------------------------------------------------------------ changing

    /** @return array{0:int,1:string}|null [status, message] when the line cannot be added */
    private static function addLine(int $variantId, int $qty, array $props): ?array
    {
        $v = Database::one('SELECT v.*, p.status FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [$variantId]);
        if (!$v || $v['status'] !== 'active' || ($v['channel'] ?? 'all') === 'admin') {      // admin-only sizes are sold by the sales team only
            return [404, 'Cannot find variant'];
        }
        if ($qty < 1) {
            return [422, 'Quantity must be 1 or more'];
        }
        $cart = self::row(true);
        $pj = $props ? json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $ex = Database::one('SELECT * FROM cart_items WHERE cart_id = ? AND variant_id = ? AND ' . ($pj === null ? 'properties_json IS NULL' : 'properties_json = ?'), $pj === null ? [(int) $cart['id'], $variantId] : [(int) $cart['id'], $variantId, $pj]);
        $have = $ex ? (int) $ex['quantity'] : 0;
        $new = $have + $qty;
        if ($v['inventory_policy'] === 'deny' && $v['track_inventory']) {
            $stock = (int) $v['inventory_qty'];
            $others = (int) Database::value('SELECT COALESCE(SUM(quantity),0) FROM cart_items WHERE cart_id = ? AND variant_id = ? AND id <> ?', [(int) $cart['id'], $variantId, (int) ($ex['id'] ?? 0)]);
            if ($new + $others > $stock) {
                return [422, $stock <= 0 ? 'This item is sold out.' : 'You can only add ' . max(0, $stock - $others) . ' of this item to your cart.'];
            }
        }
        if ($ex) {
            Database::execute('UPDATE cart_items SET quantity = ? WHERE id = ?', [$new, (int) $ex['id']]);
        } else {
            Database::insert('cart_items', ['cart_id' => (int) $cart['id'], 'variant_id' => $variantId, 'quantity' => $qty, 'properties_json' => $pj]);
        }
        Database::execute('UPDATE carts SET updated_at = NOW() WHERE id = ?', [(int) $cart['id']]);
        self::reset();
        return null;
    }

    /** Set the quantity of line N (1-based); 0 removes it. */
    private static function setLine(int $line, int $qty): ?array
    {
        $c = self::row();
        if (!$c) {
            return [404, 'Cart is empty'];
        }
        $items = Database::all('SELECT ci.*, v.inventory_policy, v.track_inventory, v.inventory_qty FROM cart_items ci JOIN product_variants v ON v.id = ci.variant_id WHERE ci.cart_id = ? ORDER BY ci.id', [(int) $c['id']]);
        $it = $items[$line - 1] ?? null;
        if (!$it) {
            return [404, 'Cannot find line ' . $line];
        }
        $err = null;
        // the FREE combo item (e.g. the chain of 5 x 50 ml) stays while its box is complete: remove a perfume first
        $now = self::json()['items'][$line - 1] ?? null;
        $keep = (int) ($now['combo_gift'] ?? 0);
        if ($keep > 0 && $qty < $keep) {
            $qty = $keep;
            $err = [422, 'This item is FREE with your combo and stays in the cart. To change it, remove a perfume from the combo first.'];
            if ($qty === (int) $it['quantity']) {
                return $err;
            }
        }
        if ($qty <= 0) {
            Database::execute('DELETE FROM cart_items WHERE id = ?', [(int) $it['id']]);
        } else {
            if ($it['inventory_policy'] === 'deny' && $it['track_inventory'] && $qty > (int) $it['inventory_qty']) {
                $qty = max(0, (int) $it['inventory_qty']);
                $err = [422, 'You can only add ' . $qty . ' of this item to your cart.'];
            }
            if ($qty <= 0) {
                Database::execute('DELETE FROM cart_items WHERE id = ?', [(int) $it['id']]);
            } else {
                Database::execute('UPDATE cart_items SET quantity = ? WHERE id = ?', [$qty, (int) $it['id']]);
            }
        }
        Database::execute('UPDATE carts SET updated_at = NOW() WHERE id = ?', [(int) $c['id']]);
        self::reset();
        return $err;
    }

    private static function lineByKeyOrId(string $k): int
    {
        $n = 0;
        foreach (self::json()['items'] as $it) {
            $n++;
            if ((string) $it['key'] === $k || (string) $it['variant_id'] === $k) {
                return $n;
            }
        }
        return 0;
    }

    // ------------------------------------------------------------------ HTTP

    /** Reads the request body: JSON, or form fields (properties[x]=y, items[0][id]=...). */
    private static function input(): array
    {
        $raw = (string) file_get_contents('php://input');
        $ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if ($raw !== '' && str_contains($ct, 'json')) {
            $j = json_decode($raw, true);
            return is_array($j) ? $j : [];
        }
        return array_merge($_GET, $_POST);
    }

    private static function json_out(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        exit;
    }

    private static function fail(int $status, string $desc): never
    {
        self::json_out(['status' => $status, 'message' => $status === 404 ? 'Cart Error' : 'Cart Error', 'description' => $desc], $status);
    }

    /** Section Rendering API for cart answers: render the wanted sections of sections_url (default: the page the visitor is on). */
    private static function sections(array $in): array
    {
        $want = $in['sections'] ?? '';
        $ids = [];
        foreach ((array) $want as $w) {
            foreach (explode(',', (string) $w) as $x) {
                $x = trim($x);
                if ($x !== '' && preg_match('/^[A-Za-z0-9_\-]+$/', $x)) {
                    $ids[$x] = true;
                }
            }
        }
        if (!$ids) {
            return [];
        }
        $url = (string) ($in['sections_url'] ?? '');
        if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//')) {
            $ref = (string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH);
            $url = $ref !== '' ? $ref : '/';
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('#^/cart(\.js|/)#', $path) || $path === '/cart.js') {
            $path = '/';
        }
        $savedGet = $_GET;
        parse_str((string) parse_url($url, PHP_URL_QUERY), $_GET);
        try {
            $dir = ThemeBuilder::ensure();
            $origin = rtrim((string) config('app.url', ''), '/');
            if ($origin === '') {
                $origin = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
            }
            $site = new Site($dir, ThemeBuilder::cacheDir());
            $r = $site->respond('GET', $path . '?' . http_build_query(array_merge($_GET, ['sections' => implode(',', array_keys($ids))])), $origin);
            $j = json_decode((string) $r['body'], true);
            return is_array($j) ? $j : [];
        } catch (\Throwable) {
            return [];
        } finally {
            $_GET = $savedGet;
        }
    }

    /** Lines to add from a request: one (id, quantity, properties) or many (items[]). */
    private static function wanted(array $in): array
    {
        $list = isset($in['items']) && is_array($in['items']) ? array_values($in['items']) : [$in];
        $out = [];
        foreach ($list as $x) {
            if (!is_array($x) || !isset($x['id'])) {
                continue;
            }
            $p = $x['properties'] ?? [];
            $props = [];
            foreach (is_array($p) ? $p : [] as $k => $val) {
                if ($val !== '' && $val !== null && !is_array($val)) {
                    $props[(string) $k] = (string) $val;
                }
            }
            $out[] = [(int) $x['id'], max(1, (int) ($x['quantity'] ?? 1)), $props];
        }
        return $out;
    }

    /** @return array<string,mixed> a variant the way /variants/ID.js and /products/X.js show it */
    private static function variantJson(array $v, string $productTitle, array $names, ?string $imgSrc): array
    {
        $opts = array_values(array_filter([$v['option1'], $v['option2'], $v['option3']], fn($x) => $x !== null && $x !== ''));
        $pt = (string) $v['title'];
        $default = count($names) === 0 || (count($names) === 1 && ($names[0] ?? '') === 'Title');
        return [
            'id' => (int) $v['id'],
            'title' => $pt,
            'option1' => $v['option1'], 'option2' => $v['option2'], 'option3' => $v['option3'],
            'sku' => $v['sku'] !== '' ? $v['sku'] : null,
            'requires_shipping' => (bool) $v['requires_shipping'],
            'taxable' => (bool) $v['taxable'],
            'featured_image' => $imgSrc ? ['src' => $imgSrc] : null,
            'available' => $v['inventory_policy'] === 'continue' || !$v['track_inventory'] || (int) $v['inventory_qty'] > 0,
            'name' => $default ? $productTitle : $productTitle . ' - ' . $pt,
            'public_title' => $default ? null : $pt,
            'options' => $opts,
            'price' => Data::cents($v['price']),
            'weight' => (int) $v['weight_grams'],
            'compare_at_price' => $v['compare_at_price'] !== null && (float) $v['compare_at_price'] > (float) $v['price'] ? Data::cents($v['compare_at_price']) : null,
            'inventory_management' => $v['track_inventory'] ? 'shopify' : null,
            'barcode' => $v['barcode'] !== '' ? $v['barcode'] : null,
            'quantity_rule' => ['min' => 1, 'max' => null, 'increment' => 1],
            'quantity_price_breaks' => [],
            'requires_selling_plan' => false,
            'selling_plan_allocations' => [],
        ];
    }

    /** /variants/ID.js and /products/HANDLE.js */
    private static function catalogJson(array $m): void
    {
        $vid = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
        if ($vid) {
            $v = Database::one('SELECT v.*, p.title AS p_title FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [$vid]);
            if (!$v) {
                self::json_out(['status' => 404, 'message' => 'Not Found', 'description' => 'Not Found'], 404);
            }
            $names = array_column(Database::all('SELECT name FROM product_options WHERE product_id = ? ORDER BY position', [(int) $v['product_id']]), 'name');
            $pic = self::picture($v);
            self::json_out(self::variantJson($v, (string) $v['p_title'], $names, $pic ? Data::imgSrc($pic) : null));
        }
        $p = Database::one("SELECT * FROM products WHERE handle = ? AND status = 'active'", [$m[3] ?? '']);
        if (!$p) {
            self::json_out(['status' => 404, 'message' => 'Not Found', 'description' => 'Not Found'], 404);
        }
        $pid = (int) $p['id'];
        $names = array_column(Database::all('SELECT name FROM product_options WHERE product_id = ? ORDER BY position', [$pid]), 'name');
        $imgs = Database::all("SELECT i.* FROM product_images i WHERE i.product_id = ? AND i.media_type = 'image' AND NOT (EXISTS (SELECT 1 FROM product_variants av WHERE av.image_id = i.id AND av.channel = 'admin') AND NOT EXISTS (SELECT 1 FROM product_variants wv WHERE wv.image_id = i.id AND wv.channel <> 'admin')) ORDER BY i.position, i.id", [$pid]);   // no 10 ml (admin-only) photos
        $byId = [];
        foreach ($imgs as $i) {
            $byId[(int) $i['id']] = Data::imgSrc($i);
        }
        $variants = [];
        foreach (Database::all("SELECT * FROM product_variants WHERE product_id = ? AND channel <> 'admin' ORDER BY position, id", [$pid]) as $v) {
            $variants[] = self::variantJson($v, (string) $p['title'], $names, $v['image_id'] ? ($byId[(int) $v['image_id']] ?? null) : null);
        }
        $price = Data::cents($p['price_min']);
        $max = Data::cents($p['price_max']);
        self::json_out([
            'id' => $pid,
            'title' => (string) $p['title'],
            'handle' => (string) $p['handle'],
            'description' => (string) ($p['description_html'] ?? ''),
            'published_at' => (string) ($p['published_at'] ?? $p['created_at'] ?? ''),
            'created_at' => (string) ($p['created_at'] ?? ''),
            'vendor' => (string) ($p['vendor'] ?? ''),
            'type' => (string) ($p['product_type'] ?? ''),
            'tags' => array_column(Database::all('SELECT tag FROM product_tags WHERE product_id = ? ORDER BY tag', [$pid]), 'tag'),
            'price' => $price,
            'price_min' => $price,
            'price_max' => $max,
            'available' => (bool) array_filter($variants, fn($x) => $x['available']),
            'price_varies' => $price !== $max,
            'compare_at_price' => null,
            'compare_at_price_min' => 0,
            'compare_at_price_max' => 0,
            'compare_at_price_varies' => false,
            'variants' => $variants,
            'images' => array_values($byId),
            'featured_image' => $imgs ? Data::imgSrc($imgs[0]) : null,
            'options' => array_map(fn($n, $i) => ['name' => $n, 'position' => $i + 1, 'values' => array_values(array_unique(array_filter(array_column($variants, 'option' . ($i + 1)), fn($x) => $x !== null)))], $names, array_keys($names)),
            'url' => '/products/' . $p['handle'],
        ]);
    }

    /**
     * Answers a cart address; returns false when the address is not a cart one.
     */
    public static function handle(string $method, string $path): bool
    {
        if (str_starts_with($path, '/discount/') && $method === 'GET') {
            $code = trim(rawurldecode(substr($path, 10)));
            if ($code !== '' && strlen($code) < 100) {
                $c = self::row(true);
                Database::execute('UPDATE carts SET discount_code = ? WHERE id = ?', [$code, (int) $c['id']]);
            }
            $to = (string) ($_GET['redirect'] ?? '/');
            redirect(local_path($to, '/'), 302);
        }
        if ($method === 'GET' && preg_match('#^/(variants/(\d+)|products/([A-Za-z0-9_\-]+))\.js(?:on)?$#', $path, $pm)) {
            self::catalogJson($pm);
            return true;
        }
        // the cart page form posts to /cart itself (Shopify does the same): save the quantities, then checkout or back to the cart
        if (!preg_match('#^/cart(?:/(add|change|update|clear))?(\.js)?$#', $path, $m) || ($path === '/cart' && $method !== 'POST')) {
            return false;
        }
        $action = $path === '/cart' ? 'update' : ($m[1] ?? '');
        $acc = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        $js = ($m[2] ?? '') === '.js' || $action === 'change' || $method === 'POST' && (str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'json') || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest' || str_contains($acc, 'json') && !str_contains($acc, 'html'));
        header('Cache-Control: no-store');

        if ($action === '') { // /cart.js
            self::json_out(self::json());
        }
        $in = self::input();

        switch ($action) {
            case 'add':
                $lines = self::wanted($in);
                if (!$lines) {
                    $js ? self::fail(422, 'Parameter Missing or Invalid: id') : redirect('/cart', 302);
                }
                $added = [];
                foreach ($lines as [$vid, $qty, $props]) {
                    if ($err = self::addLine($vid, $qty, $props)) {
                        if ($js) {
                            self::fail($err[0], $err[1]);
                        }
                        break;
                    }
                    $added[] = $vid;
                }
                if (!$js) {
                    $to = (string) ($in['return_to'] ?? '');
                    redirect($to === 'back' ? local_referer('/cart') : local_path($to, '/cart'), 302);
                }
                $cart = self::json();
                $last = [];
                foreach ($cart['items'] as $it) {
                    if (in_array($it['variant_id'], $added, true)) {
                        $last[] = $it;
                    }
                }
                $out = isset($in['items']) && is_array($in['items']) ? ['items' => $last] : (end($last) ?: []);
                if ($sec = self::sections($in)) {
                    $out['sections'] = $sec;
                }
                self::json_out($out);

                // no break
            case 'change':
                $line = (int) ($in['line'] ?? 0);
                if (!$line && isset($in['id'])) {
                    $line = self::lineByKeyOrId((string) $in['id']);
                }
                if ($line < 1) {
                    self::fail(404, 'Cannot find line item');
                }
                $err = self::setLine($line, (int) ($in['quantity'] ?? 0));
                break;

            case 'update':
                $err = null;
                $u = $in['updates'] ?? null;
                if (is_array($u)) {
                    $isList = array_is_list($u);
                    $lineNo = 0;
                    $items = self::json()['items'];
                    $ops = [];
                    foreach ($u as $k => $q) {
                        $ln = $isList ? ++$lineNo : self::lineByKeyOrId((string) $k);
                        if ($ln > 0) {
                            $ops[$ln] = (int) $q;
                        }
                    }
                    krsort($ops); // remove from the end so line numbers stay valid
                    foreach ($ops as $ln => $q) {
                        $err = self::setLine($ln, $q) ?? $err;
                    }
                    unset($items);
                }
                if (array_key_exists('note', $in) && ($c = self::row(true))) {
                    Database::execute('UPDATE carts SET note = ? WHERE id = ?', [(string) $in['note'], (int) $c['id']]);
                    self::reset();
                }
                if (isset($in['discount']) && is_string($in['discount']) && ($c = self::row(true))) {
                    $code = trim(explode(',', $in['discount'])[0]);
                    Database::execute('UPDATE carts SET discount_code = ? WHERE id = ?', [$code !== '' ? substr($code, 0, 100) : null, (int) $c['id']]);
                    self::reset();
                }
                if (!$js) {
                    redirect(isset($in['checkout']) ? '/checkout' : '/cart', 302);
                }
                break;

            case 'clear':
                if ($c = self::row()) {
                    Database::execute('DELETE FROM cart_items WHERE cart_id = ?', [(int) $c['id']]);
                    self::reset();
                }
                $err = null;
                break;
        }
        if (!$js && $action !== 'clear') {
            redirect('/cart', 302);
        }
        $out = self::json();
        $out['discount_codes'] = [];
        if ($sec = self::sections($in)) {
            $out['sections'] = $sec;
        }
        if (!empty($err)) {
            $out['status'] = $err[0];
            $out['message'] = 'Cart Error';
            $out['errors'] = $err[1];
            $out['description'] = $err[1];
        }
        self::json_out($out);
    }
}