<?php
/**
 * PhotoText: fills the empty photo descriptions (alt text) of active products from the product name, so Google
 * Images and screen readers know what each photo shows. Photos that already have a text are never touched.
 *   1st photo: "Savage Edge inspired perfume by TM Perfume House", others: "Savage Edge inspired perfume, photo 2 - TM Perfume House"
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class PhotoText
{
    public static function text(string $title, int $n, string $type = ''): string
    {
        $t = trim((string) preg_replace('/\s*\|\s*TM ?Perfume ?h?ouse\s*$/i', '', $title));
        $t = trim((string) preg_replace('/\s+/u', ' ', $t));
        // "Dave Aqua Water - DG Inspired perfume" -> name "Dave Aqua Water", kind "inspired perfume"
        $name = $t;
        $kind = '';
        if (preg_match('/^(.+?)\s+[-|\x{2013}]\s+(.+)$/u', $t, $m)) {
            $name = trim($m[1]);
            $kind = strtolower(trim((string) preg_replace('/^(DG|LG|WH|AT)\s+/i', '', $m[2])));
        }
        if (preg_match('/chain|bracelet|jewel/i', $type) || preg_match('/chain|bracelet|combo/i', $name)) {
            $kind = preg_match('/chain|bracelet|combo/i', $name) ? '' : 'chain';     // jewellery: never "perfume"
        } elseif ($kind === '') {
            $kind = match (true) {
                (bool) preg_match('/shower ?gel/i', $t) => 'shower gel',
                (bool) preg_match('/attar/i', $t) => 'inspired attar',
                (bool) preg_match('/solid perfume/i', $t) => 'solid perfume',
                (bool) preg_match('/beard/i', $t) => 'beard balm',
                (bool) preg_match('/chain|bracelet|combo|ring/i', $t) => '',
                default => 'perfume',
            };
        }
        $what = trim($name . ($kind !== '' && stripos($name, $kind) === false ? ' ' . $kind : ''));
        return mb_substr($n <= 1 ? $what . ' by TM Perfume House' : $what . ', photo ' . $n . ' - TM Perfume House', 0, 250);
    }

    /** @return array{count:int,sample:array,ids:int[]} the photos that get a text (saved when $apply) */
    public static function fill(bool $apply): array
    {
        $rows = Database::all("SELECT i.id, i.product_id, p.title, p.product_type FROM product_images i JOIN products p ON p.id = i.product_id
            WHERE p.status = 'active' AND (i.alt IS NULL OR TRIM(i.alt) = '') ORDER BY i.product_id, i.position, i.id");
        $n = [];
        $ids = [];
        $sample = [];
        foreach ($rows as $r) {
            $pid = (int) $r['product_id'];
            $n[$pid] = ($n[$pid] ?? (int) Database::value("SELECT COUNT(*) FROM product_images WHERE product_id = ? AND alt IS NOT NULL AND TRIM(alt) <> ''", [$pid])) + 1;
            $alt = self::text((string) $r['title'], $n[$pid], (string) ($r['product_type'] ?? ''));
            if ($apply) {
                Database::execute("UPDATE product_images SET alt = ? WHERE id = ? AND (alt IS NULL OR TRIM(alt) = '')", [$alt, (int) $r['id']]);
            }
            $ids[] = (int) $r['id'];
            if (count($sample) < 8) {
                $sample[] = $alt;
            }
        }
        return ['count' => count($ids), 'sample' => $sample, 'ids' => $ids];
    }
}
