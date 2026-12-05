<?php
/**
 * Store API: the live numbers the HTML pages need, as small JSON answers. Read-only, cached.
 *
 *   /store/api.php?a=home           best sellers, units sold, new arrivals counts
 *   /store/api.php?a=search&q=oud  up to 8 matching products (search suggestions)
 *   /store/api.php?a=circles           the menu circles (picture, name, link)
 *   /store/api.php?a=top_searches      what customers searched most in the last 24 hours (for the search box)
 *   /store/api.php?a=game              perfumes for the memory match game (picture, name, original)
 *   /store/api.php?a=product&handle=X  everything the product page shows
 *   /store/api.php?a=collection&handle=X&page=1&sort_by=..&filter.*=..  one page of a collection + its filters
 */

declare(strict_types=1);

require __DIR__ . '/../backend/app/bootstrap.php';

use App\Core\Cache;
use App\Core\Database;

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/lib.php';

$a = (string) ($_GET['a'] ?? '');

try {
    if ($a === 'home') {
        header('Cache-Control: public, max-age=300');
        echo json_encode(Cache::remember('store.home.v5', 300, static function (): array {
            // units sold in the last 30 days, per week (oldest first), from real orders
            $weeks = [];
            for ($w = 3; $w >= 0; $w--) {
                $weeks[] = (int) Database::value(
                    "SELECT COALESCE(SUM(oi.quantity),0) FROM order_items oi JOIN orders o ON o.id = oi.order_id
                     WHERE o.is_draft = 0 AND o.fulfillment_status <> 'cancelled'
                       AND o.placed_at >= (NOW() - INTERVAL ? DAY) AND o.placed_at < (NOW() - INTERVAL ? DAY)",
                    [($w + 1) * 7 + ($w === 3 ? 2 : 0), $w * 7]
                );
            }
            return [
                'best' => store_top20(),
                'sold30' => array_sum($weeks),
                'weeks' => $weeks,
                'new90' => (int) Database::value("SELECT COUNT(*) FROM products WHERE status = 'active' AND created_at >= (NOW() - INTERVAL 90 DAY)"),
                'newMonth' => (int) Database::value("SELECT COUNT(*) FROM products WHERE status = 'active' AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"),
                'newPics' => array_column(store_products('1=1', [], 'COALESCE(p.published_at, p.created_at) DESC, p.id DESC', 2), 'img'),
                // "482 fragrances": the "Number of fragrances" in Admin > Store facts (owner, 2 Dec 2026: All Perfume / Bundle, 469 today);
                // the full collection only when that is empty
                'total' => (int) preg_replace('/\D/', '', (string) (\App\Services\StoreFacts::map()['fragrance_count'] ?? '')) ?: (int) (Database::value(
                    "SELECT COUNT(*) FROM collection_products cp JOIN collections c ON c.id = cp.collection_id JOIN products p ON p.id = cp.product_id
                     WHERE c.handle = 'tmperfumehouse-full-collection' AND p.status = 'active'"
                ) ?: Database::value("SELECT COUNT(*) FROM products WHERE status = 'active'")),
                // "Total units sold": the same number the old theme shows (shop metafield custom.total_units_sold)
                'units' => (int) (\App\Theme\Data::shopMetafield('custom', 'total_units_sold')?->value ?? 0),
            ];
        }), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($a === 'game') {      // the memory match game: perfumes with a picture (the page picks 6 at random)
        header('Cache-Control: public, max-age=600');
        echo json_encode(['items' => Cache::remember('store.game.v3', 600, static fn(): array => store_game_pool(40))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($a === 'top_searches') {   // the names that slide in the empty search box: the most searched words of the last 24 hours
        header('Cache-Control: public, max-age=1800');
        echo json_encode(['terms' => Cache::remember('store.topsearch.v2', 1800, static function (): array {
            $out = [];
            try {
                foreach (Database::all("SELECT LOWER(TRIM(detail)) t, COUNT(DISTINCT visitor) people FROM analytics_notes
                        WHERE kind = 'search' AND n1 > 0 AND at >= NOW() - INTERVAL 24 HOUR AND CHAR_LENGTH(TRIM(detail)) BETWEEN 3 AND 28
                        GROUP BY LOWER(TRIM(detail)) HAVING people >= 2 ORDER BY people DESC LIMIT 40") as $r) {
                    $t = preg_replace('/\s+/u', ' ', (string) $r['t']) ?? '';
                    if ($t === '' || preg_match('/^[\d\W]+$/u', $t)) {
                        continue;
                    }
                    // only whole names: no half-typed last word ("blue de", "kam"), and every word must be a whole word
                    // in the name or search words of a product on the site
                    $words = explode(' ', $t);
                    if (mb_strlen((string) end($words)) < 3) {
                        continue;
                    }
                    $where = [];
                    $args = [];
                    foreach ($words as $w) {
                        $where[] = "CONCAT(' ', LOWER(p.title), ' ', LOWER(COALESCE(p.search_text, '')), ' ') REGEXP ?";
                        $args[] = '[^[:alnum:]]' . preg_quote($w, '/') . '[^[:alnum:]]';
                    }
                    if (!Database::value("SELECT 1 FROM products p WHERE p.status = 'active' AND " . implode(' AND ', $where) . ' LIMIT 1', $args)) {
                        continue;
                    }
                    // a shorter word inside a longer name already in the list ("edge" / "savage edge"): keep the longer one
                    $in = static fn(string $small, string $big): bool => str_contains(' ' . $big . ' ', ' ' . $small . ' ');
                    foreach ($out as $k => $have) {
                        $h = mb_strtolower($have);
                        if ($in($t, $h)) {
                            continue 2;
                        }
                        if ($in($h, $t)) {
                            unset($out[$k]);
                        }
                    }
                    $out[] = mb_convert_case($t, MB_CASE_TITLE, 'UTF-8');
                    if (count($out) >= 14) {
                        break;
                    }
                }
            } catch (\Throwable) {
                return [];
            }
            return array_values($out);
        })], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($a === 'circles') {   // the round collection pictures of the menu / collection page (edited in the admin)
        header('Cache-Control: public, max-age=300');
        echo json_encode(['circles' => \App\Services\MenuCircles::forShop()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($a === 'product') {
        header('Cache-Control: public, max-age=120');
        $handle = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($_GET['handle'] ?? '')));
        $out = Cache::remember('store.prod2.' . $handle, 120, static fn(): array => store_product($handle));
        if (isset($out['error'])) {
            http_response_code(404);
        }
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($a === 'collection') {
        header('Cache-Control: public, max-age=120');
        $handle = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($_GET['handle'] ?? '')));
        // the filters chosen (filter.p.m.custom.gender=Male ...), sorting and page: same names as Shopify
        $raw = (string) ($_SERVER['QUERY_STRING'] ?? '');
        $key = 'store.col.' . md5($raw);
        $out = Cache::remember($key, 120, static fn(): array => store_collection($handle, $raw));
        if (isset($out['error'])) {
            http_response_code(404);   // also when the answer comes from the cache
        }
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($a === 'brand_shelves') {   // "Our Most Sold" + one shelf per brand (All Perfume page)
        header('Cache-Control: public, max-age=300');
        echo json_encode(Cache::remember('store.brandshelves.1', 300, static fn(): array => store_brand_shelves()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($a === 'search') {
        $q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 60));
        if (mb_strlen($q) < 2) {
            echo '{"items":[]}';
            exit;
        }
        header('Cache-Control: public, max-age=120');
        // every word must match; small typing mistakes are forgiven ("Aj*mal", "ajmall", "savage dior": see Data::searchWords)
        $items = Cache::remember('store.search3.' . md5(mb_strtolower($q)), 120, static function () use ($q): array {
            $words = \App\Theme\Data::searchWords($q);
            if (!$words) {
                return [];
            }
            $esc = static fn(string $t): string => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $t) . '%';
            $where = [];
            $par = [];
            foreach ($words as $w) {
                $where[] = '(p.title LIKE ? OR p.search_text LIKE ? OR p.vendor LIKE ?)';
                array_push($par, $esc($w), $esc($w), $esc($w));
            }
            $par[] = $esc(implode(' ', $words));
            return store_products(implode(' AND ', $where), $par, '(p.title LIKE ?) DESC, p.units_sold DESC, p.id', 12);
        });
        // bigger pictures for the search cards
        $items = array_map(static function (array $p): array {
            $p['img'] = str_replace('?width=160', '?width=500', (string) $p['img']);
            return $p;
        }, $items);
        echo json_encode(['items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code(404);
    echo '{"error":"Unknown request"}';
} catch (\Throwable $e) {
    app_log('store api ' . $a . ': ' . $e->getMessage());
    http_response_code(500);
    echo '{"error":"Please try again in a moment."}';
}
