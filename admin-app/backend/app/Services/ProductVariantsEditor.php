<?php
/**
 * ProductVariantsEditor: options + variants of one product, like Shopify's Variants box.
 *
 * The admin sends the whole list at once:
 *   options:  [{name: "Size", values: ["20 ml", "50 ml"]}, ...]   up to 3 options
 *   variants: [{id: 12 | null, options: ["20 ml"], price, compareAt, sku, stock, imageId}, ...]
 * Variants with an id are updated, new ones (id null) are added, the product's other variants are deleted
 * (carts drop them; old orders keep their own copy of the name and price). Runs inside the product save.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class ProductVariantsEditor
{
    /**
     * Owner (3 Dec 2026): many perfumes have the same size several times (one per award text: 7 x 50 ml, same price).
     * One entry per size for pickers: the size, its usual price (the price most of its variants have) and the variant to
     * use (the first one with that price). Order: 10, 20, 50, 100 ml, then the rest.
     * @param list<array{id:int,option1:?string,price:float|string|null,title?:string,channel?:string}> $variants
     * @return list<array{size:string,price:float,variant_id:int,count:int,channel:string}>
     */
    public static function sizeGroups(array $variants): array
    {
        $by = [];
        foreach ($variants as $v) {
            $size = trim((string) ($v['option1'] ?? ''));
            if ($size === '' || $size === 'Default Title') {
                $size = trim((string) ($v['title'] ?? '')) ?: 'One size';
            }
            $key = strtolower(str_replace(' ', '', $size));
            $by[$key]['size'] ??= $size;
            $by[$key]['list'][] = $v;
        }
        $out = [];
        foreach ($by as $key => $g) {
            $count = [];
            foreach ($g['list'] as $v) {
                $pk = number_format((float) $v['price'], 2, '.', '');
                $count[$pk] = ($count[$pk] ?? 0) + 1;
            }
            arsort($count);
            $price = (string) array_key_first($count);
            $pick = null;
            foreach ($g['list'] as $v) {
                if (number_format((float) $v['price'], 2, '.', '') === $price) {
                    $pick = $v;
                    break;
                }
            }
            $out[] = ['size' => $g['size'], 'price' => (float) $price, 'variant_id' => (int) $pick['id'], 'count' => count($g['list']),
                'channel' => (string) ($pick['channel'] ?? 'all'), '_ml' => preg_match('/^(\d+(?:\.\d+)?)ml$/', $key, $m) ? (float) $m[1] : 99999.0];
        }
        usort($out, static fn($a, $b) => $a['_ml'] <=> $b['_ml']);
        return array_map(static function (array $x): array {
            unset($x['_ml']);
            return $x;
        }, $out);
    }

    /** Rs price of every 10 ml (owner, 3 Dec 2026). */
    public const TEN_ML_PRICE = 99.0;

    /**
     * Prices that look like a mistake (owner, 3 Dec 2026: 42 sizes of 10 ml had the 50 ml price and a wrong 10 ml went
     * into an order). The page asks "save anyway?" before saving them. $s = clean()'s answer.
     * @return list<string>
     */
    public static function priceWarnings(array $s): array
    {
        $opts = $s['options'] ?? [];
        $si = -1;
        foreach ($opts as $i => $o) {
            foreach ($o['values'] as $val) {
                if (preg_match('/^\s*\d+(\.\d+)?\s*ml\s*$/i', (string) $val)) {
                    $si = $i;
                    break 2;
                }
            }
        }
        $w = [];
        $bySize = [];
        $rs = static fn(float $x): string => 'Rs ' . rtrim(rtrim(number_format($x, 2, '.', ''), '0'), '.');
        foreach ($s['variants'] ?? [] as $v) {
            $name = implode(' / ', $v['options']) ?: 'the product';
            if ((float) $v['price'] <= 0) {
                $w[] = $name . ': the price is Rs 0.';
            }
            if ($v['compareAt'] !== null && (float) $v['compareAt'] > 0 && (float) $v['compareAt'] < (float) $v['price']) {
                $w[] = $name . ': the crossed-out price (' . $rs((float) $v['compareAt']) . ') is lower than the price (' . $rs((float) $v['price']) . ').';
            }
            if ($si < 0) {
                continue;
            }
            $ml = (float) preg_replace('/[^0-9.]/', '', (string) ($v['options'][$si] ?? ''));
            if ($ml <= 0) {
                continue;
            }
            if (abs($ml - 10) < 0.01 && abs((float) $v['price'] - self::TEN_ML_PRICE) > 0.004) {
                $w[] = $name . ': 10 ml costs ' . $rs((float) $v['price']) . ' (10 ml is ' . $rs(self::TEN_ML_PRICE) . ').';
            }
            $k = (string) $ml;
            $bySize[$k]['ml'] = $ml;
            $bySize[$k]['min'] = min($bySize[$k]['min'] ?? PHP_FLOAT_MAX, (float) $v['price']);
            $bySize[$k]['max'] = max($bySize[$k]['max'] ?? 0.0, (float) $v['price']);
        }
        uasort($bySize, static fn($a, $b) => $a['ml'] <=> $b['ml']);
        $prev = null;
        foreach ($bySize as $b) {
            if ($prev !== null && $b['min'] < $prev['max'] - 0.004) {
                $w[] = 'A ' . rtrim(rtrim(number_format($b['ml'], 2, '.', ''), '0'), '.') . ' ml size costs ' . $rs($b['min']) . ', less than a ' . rtrim(rtrim(number_format($prev['ml'], 2, '.', ''), '0'), '.') . ' ml size (' . $rs($prev['max']) . ').';
            }
            $prev = $b;
        }
        return array_values(array_unique($w));
    }

    /** Owner (30 Nov + 2 Dec 2026): 10 ml is sold only by the sales team, so a NEW 10 ml size is admin only by itself. */
    public static function sizeChannel(?string $size): string
    {
        return preg_replace('/\s+/', '', strtolower((string) $size)) === '10ml' ? 'admin' : 'all';
    }

    public const MAX_VARIANTS = 250;
    private const MAX_VALUES = 100;

    /** Checks the page's list. @return array{options: array, variants: array} */
    public static function clean(array $in): array
    {
        $opts = [];
        $names = [];
        foreach (array_values((array) ($in['options'] ?? [])) as $i => $o) {
            $name = trim(preg_replace('/\s+/', ' ', (string) ($o['name'] ?? '')) ?? '');
            if ($name === '') {
                throw new ApiException('Option ' . ($i + 1) . ' needs a name (like Size).', 422);
            }
            if (mb_strlen($name) > 255 || isset($names[mb_strtolower($name)])) {
                throw new ApiException('Option names must be different (and up to 255 characters).', 422);
            }
            $names[mb_strtolower($name)] = true;
            $vals = [];
            $seen = [];
            foreach ((array) ($o['values'] ?? []) as $v) {
                $v = trim(preg_replace('/\s+/', ' ', (string) $v) ?? '');
                if ($v === '' || mb_strlen($v) > 255) {
                    throw new ApiException('Option "' . $name . '": every value needs 1 to 255 characters.', 422);
                }
                if (isset($seen[mb_strtolower($v)])) {
                    throw new ApiException('Option "' . $name . '": the value "' . $v . '" is there twice.', 422);
                }
                $seen[mb_strtolower($v)] = true;
                $vals[] = $v;
            }
            if (!$vals) {
                throw new ApiException('Option "' . $name . '" needs at least one value.', 422);
            }
            if (count($vals) > self::MAX_VALUES) {
                throw new ApiException('Option "' . $name . '" can have up to ' . self::MAX_VALUES . ' values.', 422);
            }
            $opts[] = ['name' => $name, 'values' => $vals];
        }
        if (count($opts) > 3) {
            throw new ApiException('A product can have up to 3 options.', 422);
        }

        $rows = array_values((array) ($in['variants'] ?? []));
        if (!$rows) {
            throw new ApiException('A product needs at least one variant.', 422);
        }
        if (count($rows) > self::MAX_VARIANTS) {
            throw new ApiException('A product can have up to ' . self::MAX_VARIANTS . ' variants.', 422);
        }
        if (!$opts && count($rows) > 1) {
            throw new ApiException('Add an option (like Size) to have more than one variant.', 422);
        }
        $out = [];
        $combos = [];
        foreach ($rows as $n => $v) {
            if (!is_array($v)) {
                throw new ApiException('Variant list is not valid. Reload the page.', 422);
            }
            $label = 'Variant ' . ($n + 1) . ': ';
            $vo = array_values(array_map(static fn($x) => trim(preg_replace('/\s+/', ' ', (string) $x) ?? ''), (array) ($v['options'] ?? [])));
            if (count($vo) !== count($opts)) {
                throw new ApiException($label . 'choose a value for every option.', 422);
            }
            foreach ($vo as $i => $x) {
                if (!in_array($x, $opts[$i]['values'], true)) {
                    throw new ApiException($label . '"' . $x . '" is not a value of ' . $opts[$i]['name'] . '.', 422);
                }
            }
            $ck = mb_strtolower(implode("\0", $vo));
            if (isset($combos[$ck])) {
                throw new ApiException('Two variants are both "' . implode(' / ', $vo) . '". Each variant must be different.', 422);
            }
            $combos[$ck] = true;

            $price = $v['price'] ?? '';
            if (!is_numeric($price) || (float) $price < 0 || (float) $price > 10000000) {
                throw new ApiException($label . 'type a price (a number like 499).', 422);
            }
            $cmp = $v['compareAt'] ?? null;
            if ($cmp === '' || $cmp === null) {
                $cmp = null;
            } elseif (!is_numeric($cmp) || (float) $cmp < 0 || (float) $cmp > 10000000) {
                throw new ApiException($label . 'the compare-at price must be a number (or empty).', 422);
            } else {
                $cmp = round((float) $cmp, 2);
            }
            $sku = trim((string) ($v['sku'] ?? ''));
            if (mb_strlen($sku) > 100) {
                throw new ApiException($label . 'SKU can be up to 100 characters.', 422);
            }
            $stock = $v['stock'] ?? null;
            if ($stock === '' || $stock === null) {
                $stock = null;          // stock not tracked
            } elseif (!is_numeric($stock) || (float) $stock != (int) $stock || abs((int) $stock) > 10000000) {
                throw new ApiException($label . 'stock must be a whole number (or empty = not tracked).', 422);
            } else {
                $stock = (int) $stock;
            }
            $id = $v['id'] ?? null;
            $img = $v['imageId'] ?? null;
            $out[] = [
                'id' => $id === null || $id === '' ? null : (int) $id,
                'options' => $vo, 'price' => round((float) $price, 2), 'compareAt' => $cmp,
                'sku' => $sku === '' ? null : $sku, 'stock' => $stock,
                'imageId' => $img === null || $img === '' ? null : (int) $img,
                'channel' => ($v['channel'] ?? 'all') === 'admin' ? 'admin' : 'all',     // admin = only the sales team sells it
            ];
        }
        return ['options' => $opts, 'variants' => $out];
    }

    /** Saves a cleaned list for one product. Call inside the product save transaction. */
    public static function apply(int $pid, array $s): void
    {
        $opts = $s['options'];
        $mine = [];
        foreach (Database::all('SELECT id FROM product_variants WHERE product_id = ?', [$pid]) as $r) {
            $mine[(int) $r['id']] = true;
        }
        $imgs = [];
        foreach (Database::all('SELECT id FROM product_images WHERE product_id = ?', [$pid]) as $r) {
            $imgs[(int) $r['id']] = true;
        }

        // options and their values (the shop's buttons and filters read these)
        Database::execute('DELETE FROM product_options WHERE product_id = ?', [$pid]);     // values go with them
        foreach ($opts as $i => $o) {
            $oid = Database::insert('product_options', ['product_id' => $pid, 'position' => $i + 1, 'name' => $o['name']]);
            foreach ($o['values'] as $j => $val) {
                Database::insert('product_option_values', ['option_id' => $oid, 'position' => $j, 'value' => $val]);
            }
        }

        $keep = [];
        $defaults = Database::one('SELECT taxable, requires_shipping, weight_grams, inventory_policy FROM product_variants WHERE product_id = ? ORDER BY position, id LIMIT 1', [$pid])
            ?: ['taxable' => 1, 'requires_shipping' => 1, 'weight_grams' => null, 'inventory_policy' => 'continue'];
        foreach ($s['variants'] as $pos => $v) {
            $o = $v['options'];
            $title = $o ? implode(' / ', $o) : 'Default Title';
            $data = [
                'position' => $pos + 1, 'title' => mb_substr($title, 0, 500),
                'option1' => $o[0] ?? ($opts ? null : 'Default Title'), 'option2' => $o[1] ?? null, 'option3' => $o[2] ?? null,
                'price' => $v['price'], 'compare_at_price' => $v['compareAt'], 'sku' => $v['sku'],
                'track_inventory' => $v['stock'] === null ? 0 : 1,
                'image_id' => $v['imageId'] !== null && isset($imgs[$v['imageId']]) ? $v['imageId'] : null,
                'channel' => $v['channel'] ?? 'all',
            ];
            if ($v['stock'] !== null) {
                $data['inventory_qty'] = $v['stock'];
            }
            if ($v['id'] !== null) {
                if (!isset($mine[$v['id']])) {
                    throw new ApiException('A variant belongs to another product. Reload the page.', 409);
                }
                $set = implode(', ', array_map(static fn($c) => "`$c` = ?", array_keys($data)));
                Database::execute("UPDATE product_variants SET $set WHERE id = ? AND product_id = ?", [...array_values($data), $v['id'], $pid]);
                $keep[$v['id']] = true;
            } else {
                if (self::sizeChannel($data['option1']) === 'admin') {
                    $data['channel'] = 'admin';       // a new 10 ml: admin only
                }
                $newId = Database::insert('product_variants', $data + [
                    'product_id' => $pid, 'inventory_qty' => $v['stock'] ?? 0,
                    'inventory_policy' => $defaults['inventory_policy'] ?? 'continue', 'taxable' => (int) ($defaults['taxable'] ?? 1),
                    'requires_shipping' => (int) ($defaults['requires_shipping'] ?? 1), 'weight_grams' => $defaults['weight_grams'] ?? null,
                ]);
                $keep[(int) $newId] = true;
            }
        }
        foreach (array_keys($mine) as $vid) {
            if (!isset($keep[$vid])) {
                Database::execute('DELETE FROM product_variants WHERE id = ? AND product_id = ?', [$vid, $pid]);
            }
        }
    }

    /** Options with their values, for the admin page. @return array<int,array{name:string,values:string[]}> */
    public static function options(int $pid): array
    {
        $out = [];
        foreach (Database::all('SELECT id, name FROM product_options WHERE product_id = ? ORDER BY position', [$pid]) as $o) {
            $vals = array_column(Database::all('SELECT value FROM product_option_values WHERE option_id = ? ORDER BY position, id', [(int) $o['id']]), 'value');
            $out[] = ['name' => (string) $o['name'], 'values' => array_map('strval', $vals)];
        }
        // values used by variants but missing in the option list (older copies): added so nothing is lost
        $vars = Database::all('SELECT option1, option2, option3 FROM product_variants WHERE product_id = ? ORDER BY position, id', [$pid]);
        if (!$out) {         // variants with values but no option names saved: show them as "Option 1" ... (can be renamed)
            for ($i = 1; $i <= 3; $i++) {
                $has = array_filter($vars, static fn($v) => $v['option' . $i] !== null && $v['option' . $i] !== '' && $v['option' . $i] !== 'Default Title');
                if ($has) {
                    $out[] = ['name' => 'Option ' . $i, 'values' => []];
                }
            }
        }
        foreach ($out as $i => $o) {
            foreach ($vars as $v) {
                $x = $v['option' . ($i + 1)];
                if ($x !== null && $x !== '' && !in_array((string) $x, $out[$i]['values'], true)) {
                    $out[$i]['values'][] = (string) $x;
                }
            }
        }
        return $out;
    }
}
