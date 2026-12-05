<?php
/**
 * Bundles: "bundle deals" like  Any 2 perfumes for Rs 2999  /  2 gels + 1 perfume for Rs 1499  /  Any 4 x 50ml for Rs 2350.
 *
 * One deal =
 *   slots   what the customer must put in the cart. Each slot is "quantity" + optional filters
 *           (product type, size, collection, tag, specific products). Empty filter = anything.
 *           Two slots = a mixed bundle (2 gels + 1 perfume).
 *   price   fixed (the whole bundle costs Rs X), percent (X% off the bundle) or amount (Rs X off the bundle)
 *   repeat  once, or again and again (4 perfumes = 2 bundles of "any 2")
 *   mode    automatic (applies by itself) or coupon (applies when the customer enters the code)
 *   gift    optional "combo item": one product (e.g. a chain) that comes FREE with each bundle when it is in the cart
 *   card    optional: shown as an offer card all over the website ("Any 6 x 20ml ₹1799", see Services/Offers.php),
 *           with its compare-at price (struck through)
 *
 * The cart, the checkout and Create order all call Bundles::price() so they always agree.
 * Money inside the engine is in paise (integers). Nothing here trusts the browser.
 *
 * Tables create themselves the first time (no SQL to run).
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class Bundles
{
    private const SCHEMA = '2';
    private const MAX_UNITS = 120;      // a cart bigger than this is priced without bundles (never happens for real customers)
    private const MAX_ROUNDS = 60;

    private static array $cfg = [];
    /** @var list<array<string,mixed>>|null */
    private static ?array $active = null;
    private static bool $ready = false;

    // ------------------------------------------------------------------ tables + settings

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        if (self::get('bundles.schema', '') !== self::SCHEMA) {
            Database::execute("CREATE TABLE IF NOT EXISTS bundle_deals (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(160) NOT NULL,
                label VARCHAR(200) NOT NULL DEFAULT '',
                noun VARCHAR(40) NOT NULL DEFAULT '',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                mode ENUM('automatic','coupon') NOT NULL DEFAULT 'automatic',
                code VARCHAR(60) NULL,
                price_type ENUM('fixed','percent','amount') NOT NULL DEFAULT 'fixed',
                price_value DECIMAL(10,2) NOT NULL DEFAULT 0,
                slots_json TEXT NOT NULL,
                repeat_mode ENUM('once','repeat') NOT NULL DEFAULT 'repeat',
                max_times SMALLINT UNSIGNED NULL,
                starts_at DATETIME NULL,
                ends_at DATETIME NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_bundle_active (is_active, mode),
                KEY idx_bundle_code (code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            // version 2: combo item (free gift), compare-at price, shown as an offer card on the website
            foreach (['gift_variant_id' => 'BIGINT UNSIGNED NULL', 'compare_price' => 'INT UNSIGNED NULL', 'show_card' => 'TINYINT(1) NOT NULL DEFAULT 0'] as $col => $def) {
                if (!Database::value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bundle_deals' AND COLUMN_NAME = ?", [$col])) {
                    Database::execute("ALTER TABLE bundle_deals ADD COLUMN $col $def");
                }
            }
            self::set('bundles.schema', self::SCHEMA);
        }
        self::$ready = true;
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

    /** Can a normal coupon be used together with a bundle deal? (default: no) */
    public static function stackCoupons(): bool
    {
        return self::get('bundles.stack_coupons', '0') === '1';
    }

    // ------------------------------------------------------------------ reading deals

    /** @return array<string,mixed> */
    private static function shape(array $r): array
    {
        $slots = json_decode((string) $r['slots_json'], true);
        $slots = is_array($slots) ? self::cleanSlots($slots) : [];
        $d = [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'label' => (string) $r['label'], 'noun' => (string) $r['noun'],
            'is_active' => (int) $r['is_active'] === 1, 'mode' => (string) $r['mode'],
            'code' => $r['code'] === null ? '' : strtoupper((string) $r['code']),
            'price_type' => (string) $r['price_type'], 'price_value' => (float) $r['price_value'],
            'slots' => $slots,
            'repeat' => (string) $r['repeat_mode'] === 'repeat',
            'max_times' => $r['max_times'] === null ? null : (int) $r['max_times'],
            'starts_at' => $r['starts_at'], 'ends_at' => $r['ends_at'],
            'sort_order' => (int) $r['sort_order'],
            'gift_variant_id' => isset($r['gift_variant_id']) && $r['gift_variant_id'] ? (int) $r['gift_variant_id'] : null,
            'compare_price' => isset($r['compare_price']) && $r['compare_price'] ? (int) $r['compare_price'] : null,
            'show_card' => !empty($r['show_card']),
        ];
        $d['size'] = array_sum(array_column($slots, 'qty'));
        return $d;
    }

    /** @return list<array<string,mixed>> every deal (admin list) */
    public static function all(): array
    {
        self::ensure();
        return array_map([self::class, 'shape'], Database::all('SELECT * FROM bundle_deals ORDER BY sort_order, id'));
    }

    public static function find(int $id): ?array
    {
        self::ensure();
        $r = Database::one('SELECT * FROM bundle_deals WHERE id = ?', [$id]);
        return $r ? self::shape($r) : null;
    }

    /** @return list<array<string,mixed>> deals that are switched on and inside their dates (cached for the request) */
    public static function active(): array
    {
        if (self::$active === null) {
            self::ensure();
            $now = date('Y-m-d H:i:s');
            self::$active = array_map([self::class, 'shape'], Database::all(
                'SELECT * FROM bundle_deals WHERE is_active = 1 AND (starts_at IS NULL OR starts_at <= ?) AND (ends_at IS NULL OR ends_at >= ?) ORDER BY sort_order, id',
                [$now, $now]
            ));
            self::$active = array_values(array_filter(self::$active, static fn($d) => $d['slots'] !== [] && $d['price_value'] >= 0));
        }
        return self::$active;
    }

    public static function forget(): void
    {
        self::$active = null;
    }

    /** A coupon-mode deal with this code, or null. */
    public static function byCode(string $code): ?array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return null;
        }
        foreach (self::active() as $d) {
            if ($d['mode'] === 'coupon' && $d['code'] === $code) {
                return $d;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ saving deals

    /** @param array<int,mixed> $slots @return list<array<string,mixed>> */
    public static function cleanSlots(array $slots): array
    {
        $out = [];
        foreach (array_slice(array_values($slots), 0, 6) as $s) {
            if (!is_array($s)) {
                continue;
            }
            $qty = max(1, min(20, (int) ($s['qty'] ?? 1)));
            $ints = static fn($v): array => array_values(array_unique(array_filter(array_map('intval', (array) $v), static fn($x) => $x > 0)));
            $strs = static fn($v, int $max = 80): array => array_values(array_unique(array_filter(array_map(static fn($x) => mb_substr(trim((string) $x), 0, $max), (array) $v), static fn($x) => $x !== '')));
            $out[] = [
                'qty' => $qty,
                'types' => $strs($s['types'] ?? []),
                'sizes' => array_values(array_unique(array_filter(array_map([self::class, 'sizeKey'], (array) ($s['sizes'] ?? []))))),
                'collections' => $ints($s['collections'] ?? []),
                'tags' => $strs($s['tags'] ?? [], 255),
                'products' => $ints($s['products'] ?? []),
            ];
        }
        return $out;
    }

    /** "50 ml", "50ML", "50ml Eau de parfum" -> "50ml". Anything else -> ''. */
    public static function sizeKey(mixed $option): string
    {
        if (preg_match('/^\s*(\d{1,4})\s*(ml|gm|g)\b/i', (string) $option, $m)) {
            return $m[1] . strtolower($m[2] === 'g' ? 'gm' : $m[2]);
        }
        return '';
    }

    /**
     * Validates + saves one deal. Returns the id.
     * @param array<string,mixed> $in
     * @throws \InvalidArgumentException with a readable message
     */
    public static function save(array $in): int
    {
        self::ensure();
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Give the deal a name.');
        }
        $slots = self::cleanSlots((array) ($in['slots'] ?? []));
        if (!$slots) {
            throw new \InvalidArgumentException('Add at least one item to the bundle.');
        }
        $type = in_array($in['price_type'] ?? '', ['fixed', 'percent', 'amount'], true) ? (string) $in['price_type'] : 'fixed';
        $val = round((float) ($in['price_value'] ?? 0), 2);
        if ($val < 0) {
            throw new \InvalidArgumentException('The price cannot be below zero.');
        }
        if ($type === 'percent' && ($val <= 0 || $val >= 100)) {
            throw new \InvalidArgumentException('Percent off must be between 1 and 99.');
        }
        if ($type === 'amount' && $val <= 0) {
            throw new \InvalidArgumentException('Enter how many rupees off.');
        }
        if ($type === 'fixed' && $val <= 0) {
            throw new \InvalidArgumentException('Enter the bundle price.');
        }
        $mode = ($in['mode'] ?? '') === 'coupon' ? 'coupon' : 'automatic';
        $code = null;
        if ($mode === 'coupon') {
            $code = strtoupper(trim((string) ($in['code'] ?? '')));
            if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
                throw new \InvalidArgumentException('Coupon code: 3-40 letters, numbers, - or _.');
            }
            $id = (int) ($in['id'] ?? 0);
            if (Database::value('SELECT COUNT(*) FROM bundle_deals WHERE UPPER(code) = ? AND id <> ?', [$code, $id]) > 0
                || Database::value('SELECT COUNT(*) FROM discounts WHERE UPPER(code) = ?', [$code]) > 0) {
                throw new \InvalidArgumentException('This code is already used by another deal or discount.');
            }
        }
        $date = static function (mixed $v): ?string {
            $v = trim((string) $v);
            if ($v === '') {
                return null;
            }
            $t = strtotime(str_replace('T', ' ', $v));
            return $t === false ? null : date('Y-m-d H:i:s', $t);
        };
        $starts = $date($in['starts_at'] ?? '');
        $ends = $date($in['ends_at'] ?? '');
        if ($starts && $ends && $ends < $starts) {
            throw new \InvalidArgumentException('The end date is before the start date.');
        }
        $maxTimes = (int) ($in['max_times'] ?? 0);
        $gift = (int) ($in['gift_variant_id'] ?? 0);
        if ($gift > 0 && !Database::value('SELECT 1 FROM product_variants WHERE id = ?', [$gift])) {
            throw new \InvalidArgumentException('The combo item no longer exists. Choose it again.');
        }
        $compare = (int) round((float) ($in['compare_price'] ?? 0));
        if ($compare < 0 || $compare > 1000000) {
            throw new \InvalidArgumentException('The compare-at price is not valid.');
        }
        $row = [
            'name' => mb_substr($name, 0, 160),
            'label' => mb_substr(trim((string) ($in['label'] ?? '')), 0, 200),
            'noun' => mb_substr(trim((string) ($in['noun'] ?? '')), 0, 40),
            'is_active' => !empty($in['is_active']) ? 1 : 0,
            'mode' => $mode, 'code' => $code,
            'price_type' => $type, 'price_value' => $val,
            'slots_json' => json_encode($slots, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'repeat_mode' => !empty($in['repeat']) ? 'repeat' : 'once',
            'max_times' => !empty($in['repeat']) && $maxTimes > 0 ? min(99, $maxTimes) : null,
            'starts_at' => $starts, 'ends_at' => $ends,
            'sort_order' => (int) ($in['sort_order'] ?? 0),
            'gift_variant_id' => $gift > 0 ? $gift : null,
            'compare_price' => $compare > 0 ? $compare : null,
            'show_card' => !empty($in['show_card']) ? 1 : 0,
        ];
        $id = (int) ($in['id'] ?? 0);
        if ($id > 0 && self::find($id)) {
            $set = implode(', ', array_map(static fn($k) => "`$k` = ?", array_keys($row)));
            Database::execute("UPDATE bundle_deals SET $set WHERE id = ?", [...array_values($row), $id]);
        } else {
            $id = Database::insert('bundle_deals', $row);
        }
        self::forget();
        return $id;
    }

    public static function delete(int $id): void
    {
        self::ensure();
        Database::execute('DELETE FROM bundle_deals WHERE id = ?', [$id]);
        self::forget();
    }

    public static function toggle(int $id, bool $on): void
    {
        self::ensure();
        Database::execute('UPDATE bundle_deals SET is_active = ? WHERE id = ?', [$on ? 1 : 0, $id]);
        self::forget();
    }

    // ------------------------------------------------------------------ text

    public static function rupees(int $paise): string
    {
        return '₹' . number_format($paise / 100, $paise % 100 ? 2 : 0);
    }

    /** The customer-facing name: the label if set, otherwise worked out from the slots. */
    public static function title(array $d): string
    {
        if (trim((string) $d['label']) !== '') {
            return (string) $d['label'];
        }
        $parts = [];
        $one = count($d['slots']) === 1;
        foreach ($d['slots'] as $s) {
            $types = $s['types'] ? strtolower(implode('/', $s['types'])) : '';
            if ($s['sizes'] && $types === '') {
                $parts[] = ($one ? 'Any ' : '') . $s['qty'] . ' × ' . implode('/', $s['sizes']);
                continue;
            }
            $what = ($s['sizes'] ? implode('/', $s['sizes']) . ' ' : '') . ($types !== '' ? $types : 'item');
            $parts[] = ($one ? 'Any ' : '') . $s['qty'] . ' ' . $what . ($s['qty'] > 1 ? 's' : '');
        }
        $price = match ($d['price_type']) {
            'fixed' => ' for ' . self::rupees((int) round($d['price_value'] * 100)),
            'percent' => ' - ' . rtrim(rtrim(number_format($d['price_value'], 2), '0'), '.') . '% off',
            default => ' - ' . self::rupees((int) round($d['price_value'] * 100)) . ' off',
        };
        return implode(' + ', $parts) . $price;
    }

    private static function noun(array $d, int $n): string
    {
        $w = trim((string) $d['noun']);
        if ($w === '') {
            $s = $d['slots'][0] ?? null;
            $w = $s && count($s['types']) === 1 ? strtolower($s['types'][0]) : 'item';
        }
        return $n === 1 ? $w : (str_ends_with($w, 's') ? $w : $w . 's');
    }

    // ------------------------------------------------------------------ the engine

    /**
     * Prices a cart.
     *
     * @param list<array{key:string,variant_id:int,product_id:int,qty:int,unit:int,option1?:string,product_type?:string}> $lines  unit = price of ONE in paise
     * @param string $code coupon code the customer entered (may be '' or a normal coupon: ignored here)
     * @return array{
     *   discounts:array<string,int>,           line key => paise taken off that line
     *   applied:list<array<string,mixed>>,     bundles that are working
     *   saving:int,                            paise saved in total
     *   hint:?array<string,mixed>,             the next bundle the customer is closest to
     *   coupon:?array<string,mixed>            result for a bundle coupon code, if one was entered
     * }
     */
    public static function price(array $lines, string $code = ''): array
    {
        $res = ['discounts' => [], 'applied' => [], 'saving' => 0, 'hint' => null, 'coupon' => null];
        $deals = self::active();
        if (!$lines || !$deals) {
            return $res;
        }
        $code = strtoupper(trim($code));

        // which deals take part: automatic ones + the coupon one the customer typed
        $in = [];
        foreach ($deals as $d) {
            if ($d['mode'] === 'automatic' || ($code !== '' && $d['code'] === $code)) {
                $in[] = $d;
            }
        }
        $couponDeal = $code !== '' ? self::byCode($code) : null;

        // one entry per single unit
        $attrs = self::attributes($lines);
        $units = [];
        foreach ($lines as $i => $L) {
            $a = $attrs[(int) $L['product_id']] ?? ['type' => '', 'collections' => [], 'tags' => []];
            $size = self::sizeKey($L['option1'] ?? '');
            for ($q = 0; $q < max(0, (int) $L['qty']); $q++) {
                $units[] = [
                    'line' => $i, 'key' => (string) $L['key'], 'price' => (int) $L['unit'], 'vid' => (int) ($L['variant_id'] ?? 0),
                    'pid' => (int) $L['product_id'], 'type' => strtolower((string) ($L['product_type'] ?? $a['type'])),
                    'size' => $size, 'col' => $a['collections'], 'tags' => $a['tags'],
                ];
            }
        }
        if (!$units || count($units) > self::MAX_UNITS) {
            return $res;
        }

        $free = array_keys($units);                  // indexes of units not used by a bundle yet
        $used = [];                                  // deal id => times used
        $perLine = [];                               // line key => paise off
        $giftKeys = [];                              // line key => how many of it are a FREE combo item
        $applied = [];

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $best = null;
            foreach ($in as $d) {
                $times = $used[$d['id']] ?? 0;
                if (($times >= 1 && !$d['repeat']) || ($d['max_times'] !== null && $times >= $d['max_times'])) {
                    continue;
                }
                $pick = self::form($d, $units, $free);
                if ($pick === null) {
                    continue;
                }
                $sum = 0;
                foreach ($pick as $u) {
                    $sum += $units[$u]['price'];
                }
                $new = self::bundlePrice($d, $sum);
                $save = $sum - $new;
                if (!empty($d['gift_variant_id'])) {        // a free combo item that is in the cart counts as part of the saving
                    foreach ($free as $u) {
                        if ($units[$u]['vid'] === (int) $d['gift_variant_id'] && !in_array($u, $pick, true)) {
                            $save += $units[$u]['price'];
                            break;
                        }
                    }
                }
                if ($save > 0 && ($best === null || $save > $best['save'])) {
                    $best = ['d' => $d, 'pick' => $pick, 'sum' => $sum, 'save' => $save];
                }
            }
            if ($best === null) {
                break;
            }
            // the bottles share the box price (in proportion to their price); the combo item (one per box) is FREE in the cart.
            // The order still shows every item at its own price with one discount, like Shopify.
            $free = array_values(array_diff($free, $best['pick']));
            $best['save'] = $best['sum'] - self::bundlePrice($best['d'], $best['sum']);
            $left = $best['save'];
            $order = $best['pick'];
            usort($order, static fn($a, $b) => $units[$b]['price'] <=> $units[$a]['price']);
            foreach ($order as $n => $u) {
                $part = $n === count($order) - 1 ? $left : (int) floor($best['save'] * $units[$u]['price'] / max(1, $best['sum']));
                $part = min($part, $left, $units[$u]['price']);
                $left -= $part;
                $perLine[$units[$u]['key']] = ($perLine[$units[$u]['key']] ?? 0) + $part;
            }
            $giftSave = 0;
            if (!empty($best['d']['gift_variant_id'])) {
                foreach ($free as $fi => $u) {
                    if ($units[$u]['vid'] === (int) $best['d']['gift_variant_id']) {
                        $giftSave = $units[$u]['price'];
                        $perLine[$units[$u]['key']] = ($perLine[$units[$u]['key']] ?? 0) + $giftSave;
                        $giftKeys[$units[$u]['key']] = ($giftKeys[$units[$u]['key']] ?? 0) + 1;   // this chain belongs to the box
                        $best['pick'][] = $u;
                        unset($free[$fi]);
                        $free = array_values($free);
                        break;
                    }
                }
            }
            $best['save'] += $giftSave;
            $used[$best['d']['id']] = ($used[$best['d']['id']] ?? 0) + 1;
            $did = $best['d']['id'];
            if (!isset($applied[$did])) {
                $applied[$did] = ['id' => $did, 'name' => $best['d']['name'], 'title' => self::title($best['d']), 'times' => 0, 'saving' => 0,
                    'mode' => $best['d']['mode'], 'code' => $best['d']['code'], 'keys' => []];
            }
            $applied[$did]['times']++;
            $applied[$did]['saving'] += $best['save'];
            if ($giftSave > 0) {
                $applied[$did]['gift'] = ($applied[$did]['gift'] ?? 0) + 1;
            }
            foreach ($best['pick'] as $u) {
                $applied[$did]['keys'][$units[$u]['key']] = ($applied[$did]['keys'][$units[$u]['key']] ?? 0) + 1;
            }
        }

        $res['discounts'] = $perLine;
        $res['gift_keys'] = $giftKeys;
        $res['applied'] = array_values($applied);
        $res['saving'] = array_sum($perLine);

        // the next bundle the customer is closest to (automatic deals only; a coupon deal is not advertised)
        $res['hint'] = self::hint($deals, $units, $free, $used);

        if ($code !== '') {
            if ($couponDeal === null) {
                $res['coupon'] = null;
            } else {
                $working = isset($applied[$couponDeal['id']]);
                $res['coupon'] = $working
                    ? ['ok' => true, 'code' => $code, 'title' => self::title($couponDeal), 'message' => 'Bundle deal applied.']
                    : ['ok' => false, 'code' => $code, 'title' => self::title($couponDeal), 'message' => 'Add the items for "' . self::title($couponDeal) . '" to use this code.'];
            }
        }
        return $res;
    }

    /** Price of one bundle in paise, never above the sum of its items. */
    private static function bundlePrice(array $d, int $sum): int
    {
        $v = (float) $d['price_value'];
        $p = match ($d['price_type']) {
            'fixed' => (int) round($v * 100),
            'percent' => (int) round($sum * (1 - $v / 100)),
            default => $sum - (int) round($v * 100),
        };
        return max(0, min($sum, $p));
    }

    /** Does this unit fit the slot? */
    private static function fits(array $slot, array $u): bool
    {
        if ($slot['products'] && !in_array($u['pid'], $slot['products'], true)) {
            return false;
        }
        if ($slot['types'] && !in_array($u['type'], array_map('strtolower', $slot['types']), true)) {
            return false;
        }
        if ($slot['sizes'] && !in_array($u['size'], $slot['sizes'], true)) {
            return false;
        }
        if ($slot['collections'] && !array_intersect($slot['collections'], $u['col'])) {
            return false;
        }
        if ($slot['tags'] && !array_intersect(array_map('strtolower', $slot['tags']), $u['tags'])) {
            return false;
        }
        return true;
    }

    /**
     * Picks the units for ONE bundle from the free ones, or null when the cart cannot make it.
     * Pickiest slot first; inside a slot the dearest items first (that gives the customer the biggest saving).
     * @param list<int> $free
     * @return list<int>|null
     */
    private static function form(array $d, array $units, array $free): ?array
    {
        $slots = $d['slots'];
        $cand = [];
        foreach ($slots as $si => $s) {
            $cand[$si] = array_values(array_filter($free, fn($u) => self::fits($s, $units[$u])));
        }
        $order = array_keys($slots);
        usort($order, static fn($a, $b) => count($cand[$a]) <=> count($cand[$b]));
        $taken = [];
        foreach ($order as $si) {
            $c = array_values(array_diff($cand[$si], $taken));
            usort($c, static fn($a, $b) => $units[$b]['price'] <=> $units[$a]['price']);
            if (count($c) < $slots[$si]['qty']) {
                return null;
            }
            foreach (array_slice($c, 0, $slots[$si]['qty']) as $u) {
                $taken[] = $u;
            }
        }
        return $taken;
    }

    /**
     * How many more items until the nearest deal works? Only automatic deals, only ones that would really save money.
     * @param list<int> $free
     * @param array<int,int> $used
     */
    private static function hint(array $deals, array $units, array $free, array $used): ?array
    {
        $best = null;
        foreach ($deals as $d) {
            if ($d['mode'] !== 'automatic') {
                continue;
            }
            $times = $used[$d['id']] ?? 0;
            if (($times >= 1 && !$d['repeat']) || ($d['max_times'] !== null && $times >= $d['max_times'])) {
                continue;
            }
            // match free units to slots as far as possible
            $cand = [];
            foreach ($d['slots'] as $si => $s) {
                $cand[$si] = array_values(array_filter($free, fn($u) => self::fits($s, $units[$u])));
            }
            $order = array_keys($d['slots']);
            usort($order, static fn($a, $b) => count($cand[$a]) <=> count($cand[$b]));
            $taken = [];
            $missing = 0;
            foreach ($order as $si) {
                $c = array_values(array_diff($cand[$si], $taken));
                usort($c, static fn($a, $b) => $units[$b]['price'] <=> $units[$a]['price']);
                $need = $d['slots'][$si]['qty'];
                $got = array_slice($c, 0, $need);
                $missing += $need - count($got);
                foreach ($got as $u) {
                    $taken[] = $u;
                }
            }
            if ($missing <= 0 || $missing >= $d['size']) {
                continue;       // nothing missing, or the cart has nothing for this deal at all: do not advertise it
            }
            // would it save money? guess the missing items cost about the same as the average item taken so far
            $have = 0;
            foreach ($taken as $u) {
                $have += $units[$u]['price'];
            }
            $avg = $taken ? (int) round($have / count($taken)) : 0;
            $sum = $have + $missing * $avg;
            $save = $sum - self::bundlePrice($d, $sum);
            if ($save <= 0) {
                continue;
            }
            $score = [$missing, -$save];
            if ($best === null || $score < $best['score']) {
                $best = [
                    'score' => $score,
                    'hint' => [
                        'deal_id' => $d['id'], 'name' => $d['name'], 'title' => self::title($d),
                        'missing' => $missing, 'need' => $d['size'], 'have' => $d['size'] - $missing,
                        'pct' => (int) round(($d['size'] - $missing) / $d['size'] * 100),
                        'noun' => self::noun($d, $missing),
                        'saving_est' => $save,
                        'message' => 'Add ' . $missing . ' more ' . self::noun($d, $missing) . ' to unlock ' . self::title($d) . ' - save about ' . self::rupees($save),
                    ],
                ];
            }
        }
        return $best['hint'] ?? null;
    }

    /**
     * Product type + collections + tags for the products in the cart (3 small queries).
     * @param list<array<string,mixed>> $lines
     * @return array<int,array{type:string,collections:list<int>,tags:list<string>}>
     */
    private static function attributes(array $lines): array
    {
        $ids = array_values(array_unique(array_map(static fn($l) => (int) $l['product_id'], $lines)));
        if (!$ids) {
            return [];
        }
        $in = implode(',', $ids);
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['type' => '', 'collections' => [], 'tags' => []];
        }
        foreach (Database::all("SELECT id, product_type FROM products WHERE id IN ($in)") as $r) {
            $out[(int) $r['id']]['type'] = strtolower((string) $r['product_type']);
        }
        foreach (Database::all("SELECT collection_id, product_id FROM collection_products WHERE product_id IN ($in)") as $r) {
            $out[(int) $r['product_id']]['collections'][] = (int) $r['collection_id'];
        }
        foreach (Database::all("SELECT product_id, tag FROM product_tags WHERE product_id IN ($in)") as $r) {
            $out[(int) $r['product_id']]['tags'][] = strtolower((string) $r['tag']);
        }
        return $out;
    }

    // ------------------------------------------------------------------ for the admin screen

    /** Things the deal form offers in its pickers. */
    public static function meta(): array
    {
        self::ensure();
        $types = array_column(Database::all("SELECT product_type AS t, COUNT(*) c FROM products WHERE status = 'active' AND product_type <> '' GROUP BY product_type ORDER BY c DESC LIMIT 40"), 't');
        $sizes = [];
        foreach (Database::all("SELECT option1 AS o, COUNT(*) c FROM product_variants WHERE option1 REGEXP '^[[:space:]]*[0-9]{1,4}[[:space:]]*(ml|gm|g)' GROUP BY option1 ORDER BY c DESC LIMIT 200") as $r) {
            $k = self::sizeKey($r['o']);
            if ($k !== '') {
                $sizes[$k] = ($sizes[$k] ?? 0) + (int) $r['c'];
            }
        }
        arsort($sizes);
        $cols = array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'] . ' (' . (int) $r['n'] . ')'],
            Database::all('SELECT c.id, c.title, (SELECT COUNT(*) FROM collection_products cp WHERE cp.collection_id = c.id) AS n FROM collections c ORDER BY c.title LIMIT 400'));
        return [
            'types' => array_values($types),
            'sizes' => array_slice(array_keys($sizes), 0, 14),
            'collections' => $cols,
            'stack_coupons' => self::stackCoupons(),
        ];
    }
}