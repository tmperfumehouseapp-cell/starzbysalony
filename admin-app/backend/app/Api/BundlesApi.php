<?php
/** Discounts > Bundle deals. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;
use App\Services\Bundles;

final class BundlesApi
{
    /** Everything the screen needs: the deals and the picker lists. */
    public function list(array $in): array
    {
        $deals = Bundles::all();
        foreach ($deals as &$d) {
            $d['title'] = Bundles::title($d);
            $d['gift'] = \App\Services\OfferPages::gift((int) ($d['gift_variant_id'] ?? 0));
            $box = \App\Services\OfferPages::box($d);
            $d['card_size'] = $box ? (int) $box['size'] : 0;
            $d['card_qty'] = $box ? (int) $box['qty'] : 0;
            $d['live'] = $d['is_active']
                && (!$d['starts_at'] || strtotime((string) $d['starts_at']) <= time())
                && (!$d['ends_at'] || strtotime((string) $d['ends_at']) >= time());
        }
        unset($d);
        return ['deals' => $deals, 'meta' => Bundles::meta()];
    }

    /** Names for the product ids a deal uses (so the screen can show chips). Params: ids (comma list) */
    public function productNames(array $in): array
    {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($in['ids'] ?? ''))), static fn($x) => $x > 0));
        if (!$ids) {
            return ['products' => []];
        }
        $q = implode(',', array_slice($ids, 0, 80));
        return ['products' => array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title']],
            Database::all("SELECT id, title FROM products WHERE id IN ($q)"))];
    }

    public function save(array $in): array
    {
        try {
            $id = Bundles::save($in);
        } catch (\InvalidArgumentException $e) {
            throw new ApiException($e->getMessage(), 422);
        }
        app_log('bundle deal saved #' . $id);
        return ['id' => $id];
    }

    public function toggle(array $in): array
    {
        Bundles::toggle((int) ($in['id'] ?? 0), !empty($in['on']));
        return ['ok' => true];
    }

    public function delete(array $in): array
    {
        Bundles::delete((int) ($in['id'] ?? 0));
        return ['ok' => true];
    }

    public function settingsSave(array $in): array
    {
        Bundles::ensure();
        Bundles::set('bundles.stack_coupons', !empty($in['stack_coupons']) ? '1' : '0');
        return ['ok' => true];
    }

    /**
     * "Try it": prices a pretend cart with the deals as they are saved. Params: items = [{variant_id, qty}], code
     * Changes nothing.
     */
    public function simulate(array $in): array
    {
        $want = [];
        foreach (array_slice((array) ($in['items'] ?? []), 0, 20) as $it) {
            $vid = (int) ($it['variant_id'] ?? 0);
            $qty = max(1, min(20, (int) ($it['qty'] ?? 1)));
            if ($vid > 0) {
                $want[] = [$vid, $qty];
            }
        }
        $lines = [];
        $info = [];
        foreach ($want as $n => [$vid, $qty]) {
            $v = Database::one('SELECT v.id, v.product_id, v.option1, v.price, v.title AS vt, p.title, p.product_type FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [$vid]);
            if (!$v) {
                continue;
            }
            $key = 'l' . $n;
            $lines[] = ['key' => $key, 'variant_id' => (int) $v['id'], 'product_id' => (int) $v['product_id'], 'qty' => $qty,
                'unit' => (int) round((float) $v['price'] * 100), 'option1' => (string) $v['option1'], 'product_type' => (string) $v['product_type']];
            $info[$key] = ['title' => (string) $v['title'] . ($v['vt'] !== 'Default Title' && $v['vt'] !== '' ? ' - ' . $v['vt'] : ''), 'qty' => $qty, 'unit' => (int) round((float) $v['price'] * 100)];
        }
        $r = Bundles::price($lines, (string) ($in['code'] ?? ''));
        $rows = [];
        $total = 0;
        foreach ($info as $k => $x) {
            $gross = $x['unit'] * $x['qty'];
            $off = $r['discounts'][$k] ?? 0;
            $rows[] = ['title' => $x['title'], 'qty' => $x['qty'], 'gross' => $gross, 'off' => $off, 'net' => $gross - $off];
            $total += $gross - $off;
        }
        return ['rows' => $rows, 'total' => $total, 'saving' => $r['saving'], 'applied' => $r['applied'], 'hint' => $r['hint'], 'coupon' => $r['coupon']];
    }
}