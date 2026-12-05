<?php
/** Settings > Taxes (GST): prices include / exclude GST, default rate + HSN, rate + HSN per collection. Owner only. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;
use App\Services\Gst;

final class TaxesApi
{
    public function get(array $in): array
    {
        return [
            'config' => Gst::config(),
            'rates' => Gst::RATES,
            'collections' => array_map(static fn($c) => ['handle' => (string) $c['handle'], 'title' => (string) $c['title'], 'count' => (int) $c['n']],
                Database::all('SELECT c.handle, c.title, (SELECT COUNT(*) FROM collection_products cp WHERE cp.collection_id = c.id) n FROM collections c ORDER BY c.title')),
            // every product type in the shop, with how many products (all / active)
            'types' => array_map(static fn($t) => ['type' => (string) $t['t'], 'count' => (int) $t['n'], 'active' => (int) $t['a']],
                Database::all("SELECT TRIM(product_type) t, COUNT(*) n, SUM(status = 'active') a FROM products WHERE TRIM(COALESCE(product_type, '')) <> '' GROUP BY TRIM(product_type) ORDER BY n DESC")),
        ];
    }

    /** Params: on, included, rate, hsn, overrides[{handle, rate, hsn}] (order = priority) */
    public function save(array $in): array
    {
        Gst::save($in);
        \App\Core\Cache::flush('pages');
        return $this->get([]);
    }

    /** Params: q. Which rate and HSN code products get (to check the settings). */
    public function check(array $in): array
    {
        $q = trim((string) ($in['q'] ?? ''));
        if (mb_strlen($q) < 2) {
            return ['rows' => []];
        }
        $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
        $rows = Database::all('SELECT id, title, price_min FROM products WHERE title LIKE ? OR handle LIKE ? ORDER BY title LIMIT 12', [$like, $like]);
        $g = Gst::forProducts(array_map(static fn($r) => (int) $r['id'], $rows));
        $cfg = Gst::config();
        return ['rows' => array_map(static function ($r) use ($g, $cfg) {
            $x = $g[(int) $r['id']];
            $price = (float) $r['price_min'];
            return ['title' => (string) $r['title'], 'price' => $price, 'rate' => $x['rate'], 'hsn' => $x['hsn'], 'from' => $x['from'],
                'gst' => round(Gst::tax($price, $x['rate'], $cfg['included']), 2), 'final' => round($cfg['included'] ? $price : $price + Gst::tax($price, $x['rate'], false), 2)];
        }, $rows)];
    }
}
