<?php
/**
 * AllTop30 (owner, 1 Dec 2026): the "All Perfume" collection (/collections/inspired-perfume-collection-copy) starts with
 * the same 30 products, in the same order, as Admin > Analytics > "Products: reach and clicks" (most times shown first).
 *   - every day by itself: the first visit of a new day takes the list of the last 7 days
 *   - Admin > Analytics, button "Put this top 30 first in All Perfume": the list of the dates chosen on that page, now
 * Setting "col.top30" = {"ids":[...], "from", "to", "at", "by"}; "col.top30.auto" = "off" stops the daily update
 * (the saved list stays). Only the normal order changes: a sort or filter the customer picks works as before.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class AllTop30
{
    public const COLLECTION = 'inspired-perfume-collection-copy';
    private const KEY = 'col.top30';

    /** The product ids to show first in All Perfume, in order (updated once a day by itself). @return int[] */
    public static function ids(): array
    {
        $s = self::saved();
        if (Orders::get(self::KEY . '.auto', 'on') !== 'off' && substr((string) ($s['at'] ?? ''), 0, 10) !== date('Y-m-d')) {
            try {
                $s = self::apply(date('Y-m-d', strtotime('-6 days')), date('Y-m-d'), 'every day (last 7 days)');
            } catch (\Throwable $e) {
                app_log('all top 30: ' . $e->getMessage());
            }
        }
        return array_values(array_filter(array_map('intval', (array) ($s['ids'] ?? []))));
    }

    /** Takes the Analytics top 30 of these dates and saves it as the All Perfume order. */
    public static function apply(string $from, string $to, string $by): array
    {
        $handles = Analytics::topProductHandles($from, $to, 30);
        $ids = [];
        if ($handles) {
            $in = implode(',', array_fill(0, count($handles), '?'));
            $byHandle = [];
            foreach (Database::all("SELECT p.id, p.handle FROM products p JOIN collection_products cp ON cp.product_id = p.id JOIN collections c ON c.id = cp.collection_id
                WHERE c.handle = ? AND p.status = 'active' AND p.handle IN ($in)", array_merge([self::COLLECTION], $handles)) as $r) {
                $byHandle[strtolower((string) $r['handle'])] = (int) $r['id'];
            }
            foreach ($handles as $h) {
                if (isset($byHandle[strtolower($h)])) {
                    $ids[] = $byHandle[strtolower($h)];          // the Analytics order, only products of All Perfume
                }
            }
        }
        $s = ['ids' => $ids, 'from' => $from, 'to' => $to, 'at' => date('Y-m-d H:i'), 'by' => $by];
        if ($ids || !self::saved()) {                              // an empty list (no visits yet) never wipes a good one
            Orders::set(self::KEY, (string) json_encode($s));
            \App\Core\Cache::flush('pages');            // saved shop pages; the collection lists themselves live 2 minutes
        }
        return $s;
    }

    /** For the Analytics page: when and how the list was last set, and how many products. */
    public static function status(): array
    {
        $s = self::saved();
        return ['collection' => '/collections/' . self::COLLECTION, 'count' => count((array) ($s['ids'] ?? [])), 'at' => (string) ($s['at'] ?? ''),
            'from' => (string) ($s['from'] ?? ''), 'to' => (string) ($s['to'] ?? ''), 'by' => (string) ($s['by'] ?? ''),
            'auto' => Orders::get(self::KEY . '.auto', 'on') !== 'off'];
    }

    private static function saved(): array
    {
        $s = json_decode(Orders::get(self::KEY, ''), true);
        return is_array($s) ? $s : [];
    }
}
