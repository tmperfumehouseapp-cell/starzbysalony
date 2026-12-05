<?php
/**
 * Gst: the GST rate and HSN code of every product, and the GST inside (or on top of) a price.
 *
 *   Settings > Taxes (GST), like Shopify's "Product overrides":
 *     - Prices include GST (normal in India: the price on the website is the final price) or exclude it (GST is added at checkout)
 *     - a default rate + HSN code, and a rate + HSN code per collection (the first collection in the list that has the product wins)
 *     - a rate + HSN code per product type (Perfume, Attar, Shower Gel, chain ...): wins over the collections
 *   A product's own metafields custom.gst (rate) and custom.hsn_code win over everything.
 *
 *   The formula (one line, amount in paise, rate in %):
 *     included:  GST = amount × rate / (100 + rate)      (the price stays the same; GST is the part inside it)
 *     excluded:  GST = amount × rate / 100               (added on top of the price)
 *   A coupon is shared over the lines by their value before GST is worked out, so GST is on what the customer really pays.
 *   COD fee and shipping are not taxed here.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class Gst
{
    private const KEY = 'gst.config';
    public const RATES = [0, 0.25, 3, 5, 12, 18, 28, 40];

    private static ?array $cfg = null;
    private static array $memo = [];

    /** What the owner saw in Shopify (Settings > Taxes > India > Product overrides). Used the very first time only. */
    private const SHOPIFY_START = [
        'Inspired Perfume Collection' => 18, 'Attar Collection' => 18, 'Shower gel' => 5, 'chain' => 3, 'Soaps' => 5, 'Beard Balms' => 18,
    ];

    public static function config(): array
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }
        $j = json_decode(Orders::get(self::KEY, ''), true);
        if (!is_array($j)) {
            $over = [];
            foreach (self::SHOPIFY_START as $title => $rate) {
                $c = Database::one('SELECT handle, title FROM collections WHERE LOWER(title) = LOWER(?) LIMIT 1', [$title]);
                if ($c) {
                    $over[] = ['handle' => (string) $c['handle'], 'rate' => (float) $rate, 'hsn' => ''];
                }
            }
            $j = ['on' => true, 'included' => true, 'rate' => 5.0, 'hsn' => '', 'overrides' => $over];
        }
        return self::$cfg = [
            'on' => (bool) ($j['on'] ?? true),
            'included' => (bool) ($j['included'] ?? true),
            'rate' => (float) ($j['rate'] ?? 5),
            'hsn' => (string) ($j['hsn'] ?? ''),
            'overrides' => array_values(array_filter((array) ($j['overrides'] ?? []), 'is_array')),
            'types' => array_values(array_filter((array) ($j['types'] ?? []), 'is_array')),
        ];
    }

    public static function save(array $in): array
    {
        $rate = static function (mixed $v, string $what): float {
            if (!is_numeric($v) || (float) $v < 0 || (float) $v > 40) {
                throw new ApiException($what . ': the GST rate must be a number from 0 to 40.', 422);
            }
            return round((float) $v, 2);
        };
        $hsn = static function (mixed $v, string $what): string {
            $s = preg_replace('/\s+/', '', (string) $v) ?? '';
            if ($s !== '' && !preg_match('/^\d{4}(\d{2}){0,2}$/', $s)) {
                throw new ApiException($what . ': an HSN code has 4, 6 or 8 digits.', 422);
            }
            return $s;
        };
        $over = [];
        $seen = [];
        foreach (array_slice((array) ($in['overrides'] ?? []), 0, 200) as $i => $o) {
            $h = trim((string) ($o['handle'] ?? ''));
            if ($h === '') {
                continue;
            }
            if (isset($seen[$h])) {
                throw new ApiException('A collection is in the list twice.', 422);
            }
            $title = (string) Database::value('SELECT title FROM collections WHERE handle = ?', [$h]);
            if ($title === '') {
                throw new ApiException('Collection not found: ' . $h, 422);
            }
            $seen[$h] = true;
            $over[] = ['handle' => $h, 'rate' => $rate($o['rate'] ?? '', $title), 'hsn' => $hsn($o['hsn'] ?? '', $title)];
        }
        $types = [];
        foreach (array_slice((array) ($in['types'] ?? []), 0, 100) as $t) {
            $name = trim(mb_substr((string) ($t['type'] ?? ''), 0, 100));
            $r = trim((string) ($t['rate'] ?? ''));
            if ($name === '' || $r === '') {
                continue;                       // an empty rate = this type follows the collections / default
            }
            $types[mb_strtolower($name)] = ['type' => $name, 'rate' => $rate($r, $name), 'hsn' => $hsn($t['hsn'] ?? '', $name)];
        }
        $cfg = [
            'on' => filter_var($in['on'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'included' => filter_var($in['included'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'rate' => $rate($in['rate'] ?? 5, 'Default'),
            'hsn' => $hsn($in['hsn'] ?? '', 'Default'),
            'overrides' => $over,
            'types' => array_values($types),
        ];
        Orders::set(self::KEY, json_encode($cfg, JSON_UNESCAPED_UNICODE));
        self::$cfg = null;
        self::$memo = [];
        return self::config();
    }

    /** True when GST is added on top of the prices (shown as its own line, and the total goes up). */
    public static function addsToTotal(): bool
    {
        $c = self::config();
        return $c['on'] && !$c['included'];
    }

    /**
     * Rate and HSN code for each product id.
     * @param int[] $productIds
     * @return array<int, array{rate:float, hsn:string, from:string}>
     */
    public static function forProducts(array $productIds): array
    {
        $c = self::config();
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        $need = array_values(array_filter($ids, static fn($id) => !isset(self::$memo[$id])));
        if ($need) {
            $in = implode(',', array_fill(0, count($need), '?'));
            $own = [];
            foreach (Database::all("SELECT product_id, mkey, value FROM product_metafields WHERE namespace = 'custom' AND mkey IN ('gst', 'hsn_code', 'hsn') AND product_id IN ($in)", $need) as $m) {
                $own[(int) $m['product_id']][$m['mkey']] = trim((string) $m['value']);
            }
            $ptype = [];
            foreach (Database::all("SELECT id, product_type FROM products WHERE id IN ($in)", $need) as $r) {
                $ptype[(int) $r['id']] = mb_strtolower(trim((string) $r['product_type']));
            }
            $byType = [];
            foreach ($c['types'] as $t) {
                $byType[mb_strtolower(trim((string) $t['type']))] = $t;
            }
            $cols = [];
            foreach (Database::all("SELECT cp.product_id, c.handle FROM collection_products cp JOIN collections c ON c.id = cp.collection_id WHERE cp.product_id IN ($in)", $need) as $r) {
                $cols[(int) $r['product_id']][(string) $r['handle']] = true;
            }
            foreach ($need as $id) {
                $rate = $c['rate'];
                $hsn = $c['hsn'];
                $from = 'default';
                foreach ($c['overrides'] as $o) {
                    if (isset($cols[$id][$o['handle']])) {
                        $rate = (float) $o['rate'];
                        $hsn = $o['hsn'] !== '' ? $o['hsn'] : $hsn;
                        $from = 'collection:' . $o['handle'];
                        break;
                    }
                }
                $tp = $byType[$ptype[$id] ?? ''] ?? null;      // the product type wins over the collections
                if ($tp !== null && ($ptype[$id] ?? '') !== '') {
                    $rate = (float) $tp['rate'];
                    $hsn = (string) $tp['hsn'] !== '' ? (string) $tp['hsn'] : $hsn;
                    $from = 'type:' . $tp['type'];
                }
                $g = (string) ($own[$id]['gst'] ?? '');
                if ($g !== '' && is_numeric(rtrim($g, '%')) && (float) rtrim($g, '%') >= 0 && (float) rtrim($g, '%') <= 40) {
                    $rate = (float) rtrim($g, '%');
                    $from = 'product';
                }
                $h = preg_replace('/\D/', '', (string) ($own[$id]['hsn_code'] ?? $own[$id]['hsn'] ?? '')) ?? '';
                if (strlen($h) >= 4 && strlen($h) <= 8) {
                    $hsn = $h;
                }
                self::$memo[$id] = ['rate' => $rate, 'hsn' => $hsn, 'from' => $from];
            }
        }
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = self::$memo[$id];
        }
        return $out;
    }

    /** GST in (or on) one amount, in the same unit as the amount (paise -> paise, rupees with 2 decimals -> rupees). */
    public static function tax(float $amount, float $rate, ?bool $included = null): float
    {
        $included ??= self::config()['included'];
        if ($rate <= 0 || $amount <= 0) {
            return 0.0;
        }
        return $included ? $amount * $rate / (100 + $rate) : $amount * $rate / 100;
    }

    /**
     * GST for a set of lines that share one order discount.
     * @param array<int, array{product_id:?int, amount:float}> $lines  amount = what the line costs after its own discounts (paise or rupees)
     * @param float $orderDiscount  a discount on the whole order (coupon), shared over the lines by value
     * @return array{lines: array<int, array{rate:float, hsn:string, tax:float}>, total: float, included: bool, on: bool}
     *         tax values are rounded to whole units of the input (use paise for exact money)
     */
    public static function lines(array $lines, float $orderDiscount = 0.0, bool $paise = true): array
    {
        $c = self::config();
        $rates = self::forProducts(array_map(static fn($l) => (int) ($l['product_id'] ?? 0), $lines));
        $sum = array_sum(array_map(static fn($l) => max(0.0, (float) $l['amount']), $lines));
        $out = [];
        $total = 0.0;
        foreach ($lines as $k => $l) {
            $pid = (int) ($l['product_id'] ?? 0);
            $r = $pid > 0 ? $rates[$pid] : ['rate' => $c['rate'], 'hsn' => $c['hsn']];
            $amt = max(0.0, (float) $l['amount']);
            $share = $sum > 0 ? $orderDiscount * $amt / $sum : 0.0;
            $base = max(0.0, $amt - $share);
            $t = $c['on'] ? self::tax($base, (float) $r['rate'], $c['included']) : 0.0;
            $t = $paise ? round($t) : round($t, 2);
            $out[$k] = ['rate' => (float) $r['rate'], 'hsn' => (string) $r['hsn'], 'tax' => $t];
            $total += $t;
        }
        return ['lines' => $out, 'total' => $paise ? round($total) : round($total, 2), 'included' => $c['included'], 'on' => $c['on']];
    }
}
