<?php
/**
 * Customers > Segments (owner only: the lists hold mobile numbers).
 * preview: count + one page of people; export: all people in parts; products: picker; list / save / delete saved segments.
 */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;
use App\Services\Segments;

final class SegmentsApi
{
    private const PER_PAGE = 50;
    private const CHUNK = 2000;

    private static function filters(array $in): array
    {
        $f = $in['filters'] ?? [];
        if (is_string($f)) {
            $f = json_decode($f, true) ?: [];
        }
        return is_array($f) ? $f : [];
    }

    /** product id => title, for the "looked at" column */
    private static function titles(array $f): array
    {
        $ids = Segments::clean($f)['viewed'];
        return $ids ? array_column(Database::all('SELECT id, title FROM products WHERE id IN (' . implode(',', $ids) . ')'), 'title', 'id') : [];
    }

    /** Params: filters (JSON), page */
    public function preview(array $in): array
    {
        $f = self::filters($in);
        $all = Segments::people($f);
        $page = max(1, (int) ($in['page'] ?? 1));
        $t = self::titles($f);
        $buyers = array_filter($all, static fn($x) => $x['orders'] > 0);
        return [
            'total' => count($all), 'page' => $page, 'per_page' => self::PER_PAGE,
            'buyers' => count($buyers), 'spent' => round(array_sum(array_column($all, 'spent'))),
            'orders' => array_sum(array_column($all, 'orders')),
            'rows' => array_map(static fn($x) => Segments::row($x, $t), array_slice($all, ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
            'linked' => (int) Database::value('SELECT COUNT(DISTINCT phone) FROM visitor_phones'),
        ];
    }

    /** Params: filters (JSON), offset. Returns rows in parts of 2,000. */
    public function export(array $in): array
    {
        $f = self::filters($in);
        $all = Segments::people($f);
        $offset = max(0, (int) ($in['offset'] ?? 0));
        $t = self::titles($f);
        app_log('segments.export ' . count($all) . ' people (from ' . $offset . ') by ' . (\App\Core\Auth::user()['email'] ?? '?'));
        return [
            'rows' => array_map(static fn($x) => Segments::row($x, $t), array_slice($all, $offset, self::CHUNK)),
            'total' => count($all), 'next' => $offset + self::CHUNK < count($all) ? $offset + self::CHUNK : null,
        ];
    }

    /** Params: q. Products for the "bought" / "looked at" pickers. */
    public function products(array $in): array
    {
        $q = trim(mb_substr((string) ($in['q'] ?? ''), 0, 60));
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $rows = Database::all("SELECT id, title, featured_image FROM products WHERE status <> 'archived' AND (? = '' OR title LIKE ? OR handle LIKE ?) ORDER BY units_sold DESC, title LIMIT 20", [$q, $like, $like]);
        return ['products' => array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'image' => (string) $r['featured_image']], $rows)];
    }

    /** Params: ids (comma list) -> titles, to show saved picks again */
    public function names(array $in): array
    {
        $ids = array_slice(array_filter(array_map('intval', explode(',', (string) ($in['ids'] ?? ''))), static fn($n) => $n > 0), 0, 100);
        return ['products' => $ids ? array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title']], Database::all('SELECT id, title FROM products WHERE id IN (' . implode(',', $ids) . ')')) : []];
    }

    // ---- old Shopify customers (copied read-only, used only here)

    public function shopifyStatus(array $in): array
    {
        return \App\Services\ShopifyHistory::status();
    }

    public function shopifyStart(array $in): array
    {
        return \App\Services\ShopifyHistory::start();
    }

    public function shopifyStep(array $in): array
    {
        return \App\Services\ShopifyHistory::step();
    }

    public function list(array $in): array
    {
        return ['segments' => Segments::saved(), 'sizes' => Segments::SIZES, 'channels' => Segments::CHANNELS];
    }

    /** Params: id (0 = new), name, filters */
    public function save(array $in): array
    {
        $id = Segments::save((int) ($in['id'] ?? 0), (string) ($in['name'] ?? ''), self::filters($in));
        return ['id' => $id, 'segments' => Segments::saved()];
    }

    /** Params: id */
    public function delete(array $in): array
    {
        Segments::delete((int) ($in['id'] ?? 0));
        return ['segments' => Segments::saved()];
    }
}
