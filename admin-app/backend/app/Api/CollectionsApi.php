<?php
/** Collections for the admin: list, open one with its products in order, save the product order / removals. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;

final class CollectionsApi
{
    private const MAX_PRODUCTS = 3000;

    private const SORTS = [
        'products' => 'cnt DESC, c.id ASC',
        'title'    => 'c.title ASC',
        'updated'  => 'c.updated_at DESC, c.id DESC',
        'newest'   => 'c.id DESC',
    ];

    /** Params: q, status (all|published|hidden|empty), sort, page, per */
    public function list(array $in): array
    {
        $per  = max(10, min(100, (int) ($in['per'] ?? 50)));
        $page = max(1, (int) ($in['page'] ?? 1));

        $where = ['1=1'];
        $args  = [];

        $status = (string) ($in['status'] ?? 'all');
        if ($status === 'published') {
            $where[] = 'c.is_published = 1';
        } elseif ($status === 'hidden') {
            $where[] = 'c.is_published = 0';
        } elseif ($status === 'empty') {
            $where[] = 'NOT EXISTS (SELECT 1 FROM collection_products x WHERE x.collection_id = c.id)';
        }

        $q = trim((string) ($in['q'] ?? ''));
        if ($q !== '') {
            $like    = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
            $where[] = '(c.title LIKE ? OR c.handle LIKE ?)';
            array_push($args, $like, $like);
        }

        $order = self::SORTS[(string) ($in['sort'] ?? 'products')] ?? self::SORTS['products'];
        $w     = implode(' AND ', $where);

        $total  = (int) Database::value("SELECT COUNT(*) FROM collections c WHERE $w", $args);
        $pages  = max(1, (int) ceil($total / $per));
        $page   = min($page, $pages);
        $offset = ($page - 1) * $per;

        $rows = Database::all(
            "SELECT c.id, c.handle, c.title, c.collection_type, c.is_published, c.updated_at, c.image_local, c.image_original,
                    (SELECT COUNT(*) FROM collection_products cp WHERE cp.collection_id = c.id) AS cnt
               FROM collections c WHERE $w ORDER BY $order LIMIT " . (int) $per . ' OFFSET ' . (int) $offset,
            $args
        );

        $items = array_map(fn(array $r): array => [
            'id'        => (int) $r['id'],
            'handle'    => $r['handle'],
            'title'     => $r['title'],
            'products'  => (int) $r['cnt'],
            'type'      => $r['collection_type'],
            'published' => (bool) $r['is_published'],
            'updated'   => $r['updated_at'],
            'thumb'     => $this->image($r['image_local'], $r['image_original']),
        ], $rows);

        $c = Database::one(
            'SELECT COUNT(*) AS n, COALESCE(SUM(is_published = 1), 0) AS pub, COALESCE(SUM(is_published = 0), 0) AS hid,
                    COALESCE(SUM(NOT EXISTS (SELECT 1 FROM collection_products x WHERE x.collection_id = collections.id)), 0) AS emp
               FROM collections'
        ) ?? [];

        return [
            'items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per,
            'counts' => ['all' => (int) ($c['n'] ?? 0), 'published' => (int) ($c['pub'] ?? 0), 'hidden' => (int) ($c['hid'] ?? 0), 'empty' => (int) ($c['emp'] ?? 0)],
        ];
    }

    /** Params: id. Returns the collection and ALL its products in their saved order. */
    public function get(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        $c  = Database::one('SELECT * FROM collections WHERE id = ?', [$id]);
        if (!$c) {
            throw new ApiException('Collection not found.', 404);
        }

        $rows = Database::all(
            'SELECT p.id, p.title, p.status, p.price_min, p.price_max, p.featured_image
               FROM collection_products cp JOIN products p ON p.id = cp.product_id
              WHERE cp.collection_id = ? ORDER BY cp.position ASC, p.id ASC LIMIT ' . self::MAX_PRODUCTS,
            [$id]
        );

        return [
            'collection' => [
                'id'          => (int) $c['id'],
                'handle'      => $c['handle'],
                'title'       => $c['title'],
                'description' => (string) ($c['description_html'] ?? ''),
                'type'        => $c['collection_type'],
                'sortOrder'   => $c['sort_order'],
                'published'   => (bool) $c['is_published'],
                'seoTitle'    => (string) ($c['seo_title'] ?? ''),
                'seoDescription' => (string) ($c['seo_description'] ?? ''),
                'template'    => (string) ($c['template_suffix'] ?? ''),
                'image'       => $this->image($c['image_local'], $c['image_original'], false),
                'banner'      => (string) ($c['banner_image'] ?? ''),
            ],
            'products' => array_map(static function (array $r): array {
                $img = (string) ($r['featured_image'] ?? '');
                return [
                    'id'       => (int) $r['id'],
                    'title'    => $r['title'],
                    'status'   => $r['status'],
                    'priceMin' => (float) $r['price_min'],
                    'priceMax' => (float) $r['price_max'],
                    'thumb'    => $img !== '' ? preg_replace('/\.webp$/', '-480.webp', $img) : null,
                ];
            }, $rows),
        ];
    }

    /**
     * Params: id, ids[] = the product ids that should stay, in the new order.
     * Only reorders and removes. It can never add a product that was not in the collection.
     */
    /** Collections > Add collection: a new hand-picked collection, then the editor opens to add products. Params: title, hidden (bool) */
    public function create(array $in): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 255) {
            throw new ApiException('Type the collection name (up to 255 characters).', 422);
        }
        $base = substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-') ?: 'collection', 0, 230);
        $handle = $base;
        for ($n = 2; Database::value('SELECT id FROM collections WHERE handle = ?', [$handle]) || Database::value('SELECT 1 FROM redirects WHERE from_path = ?', ['/collections/' . $handle]); $n++) {
            $handle = $base . '-' . $n;
        }
        $id = Database::insert('collections', ['handle' => $handle, 'title' => $title, 'collection_type' => 'manual', 'sort_order' => 'manual',
            'is_published' => empty($in['hidden']) ? 1 : 0, 'products_count' => 0]);
        \App\Core\Cache::flush('data');
        app_log('Collection #' . $id . ' "' . $title . '" added in the admin');
        return ['id' => $id, 'handle' => $handle];
    }

    /** Collection > Delete (owner only). The products stay; only the collection and its list go. Params: id */
    public function delete(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        $c = Database::one('SELECT id, title FROM collections WHERE id = ?', [$id]);
        if (!$c) {
            throw new ApiException('Collection not found.', 404);
        }
        try {
            if (Database::value('SELECT 1 FROM offer_pages WHERE collection_id = ? LIMIT 1', [$id])) {
                throw new ApiException('An offer page uses this collection (Discounts > Offer pages). Change that page first.', 409);
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable) {
        }
        Database::transaction(function () use ($id): void {
            Database::execute('DELETE FROM collection_products WHERE collection_id = ?', [$id]);
            Database::execute('DELETE FROM collections WHERE id = ?', [$id]);
        });
        \App\Core\Cache::flush('data');
        \App\Core\Cache::flush('pages');
        app_log('Collection #' . $id . ' "' . $c['title'] . '" deleted in the admin');
        return ['deleted' => true];
    }

    public function saveProducts(array $in): array
    {
        $id  = (int) ($in['id'] ?? 0);
        $raw = $in['ids'] ?? null;
        if ($id < 1 || !is_array($raw) || count($raw) > self::MAX_PRODUCTS) {
            throw new ApiException('Invalid request.', 422);
        }
        $ids = [];
        foreach ($raw as $v) {
            $n = filter_var($v, FILTER_VALIDATE_INT);
            if ($n === false || $n < 1) {
                throw new ApiException('Invalid product list.', 422);
            }
            $ids[$n] = $n;                       // also removes duplicates
        }
        $ids = array_values($ids);

        return Database::transaction(function () use ($id, $ids): array {
            if (!Database::value('SELECT id FROM collections WHERE id = ? FOR UPDATE', [$id])) {
                throw new ApiException('Collection not found.', 404);
            }
            $current = array_map('intval', array_column(
                Database::all('SELECT product_id FROM collection_products WHERE collection_id = ?', [$id]),
                'product_id'
            ));
            if (array_diff($ids, $current)) {
                throw new ApiException('The list contains a product that is not in this collection. Refresh the page.', 422);
            }

            $removed = array_values(array_diff($current, $ids));
            foreach (array_chunk($removed, 500) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                Database::execute("DELETE FROM collection_products WHERE collection_id = ? AND product_id IN ($ph)", array_merge([$id], $chunk));
            }

            foreach (array_chunk($ids, 500, true) as $start => $chunk) {
                $case = '';
                $args = [];
                foreach ($chunk as $i => $pid) {
                    $case  .= ' WHEN ? THEN ?';
                    array_push($args, $pid, $i + 1);
                }
                $ph   = implode(',', array_fill(0, count($chunk), '?'));
                $args = array_merge($args, [$id], array_values($chunk));
                Database::execute("UPDATE collection_products SET position = CASE product_id $case END WHERE collection_id = ? AND product_id IN ($ph)", $args);
            }

            // A hand-made order only counts when the collection is sorted manually.
            Database::execute("UPDATE collections SET sort_order = 'manual', products_count = ? WHERE id = ?", [count($ids), $id]);

            return ['saved' => count($ids), 'removed' => count($removed)];
        });
    }

    /** Our own copy when we have it, otherwise the original address (temporary, until the image import has run). */
    private function image(?string $local, ?string $original, bool $thumb = true): ?string
    {
        $local = (string) $local;
        if ($local !== '' && $local[0] === '/') {
            return $thumb ? preg_replace('/\.webp$/', '-480.webp', $local) : $local;
        }
        $original = (string) $original;
        return preg_match('#^https://#', $original) ? $original : null;
    }
}