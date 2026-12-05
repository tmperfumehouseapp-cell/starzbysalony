<?php
/**
 * StoreData: the products, collections, menus and shop numbers that page templates can use.
 * Everything is loaded only when a template really asks for it (lazy), so a page stays fast.
 * Prices are plain rupees. Names match Shopify's ({{ product.title }}, {{ collections['x'].products }}) so your existing code works.
 */

declare(strict_types=1);

namespace App\Store;

use App\Core\Database;
use App\Services\StoreFacts;

final class StoreData
{
    /** products shown at most from one collection inside a page template (collection pages page through them themselves) */
    private const COLLECTION_PRODUCTS_MAX = 250;

    // ---------------------------------------------------------------- products

    public static function product(array $r): array
    {
        $id = (int) $r['id'];
        $img = (string) ($r['featured_image'] ?? '');
        return [
            'id'                 => $id,
            'title'              => (string) $r['title'],
            'handle'             => (string) $r['handle'],
            'url'                => '/products/' . $r['handle'],
            'vendor'             => (string) ($r['vendor'] ?? ''),
            'type'               => (string) ($r['product_type'] ?? ''),
            'price'              => (float) $r['price_min'],
            'price_min'          => (float) $r['price_min'],
            'price_max'          => (float) $r['price_max'],
            'compare_at_price'   => $r['compare_at_max'] !== null ? (float) $r['compare_at_max'] : null,
            'available'          => true,
            'featured_image'     => $img !== '' ? $img : null,
            'created_at'         => (string) ($r['created_at'] ?? ''),
            'units_sold'         => (int) ($r['units_sold'] ?? 0),
            'rating'             => $r['rating'] !== null ? (float) $r['rating'] : null,
            'rating_count'       => (int) ($r['rating_count'] ?? 0),
            'description'        => static fn() => new \App\Liquid\SafeString((string) Database::value('SELECT description_html FROM products WHERE id = ?', [$id])),
            'tags'               => static fn() => array_column(Database::all('SELECT tag FROM product_tags WHERE product_id = ? ORDER BY tag', [$id]), 'tag'),
            'images'             => static fn() => array_map(
                static fn($i) => ['src' => $i['src_local'] ?: $i['src_original'], 'alt' => (string) $i['alt']],
                Database::all("SELECT src_local, src_original, alt FROM product_images WHERE product_id = ? AND media_type = 'image' ORDER BY position", [$id])
            ),
            'variants'           => static fn() => array_map(static fn($v) => [
                'id' => (int) $v['id'], 'title' => $v['title'], 'price' => (float) $v['price'],
                'compare_at_price' => $v['compare_at_price'] !== null ? (float) $v['compare_at_price'] : null,
                'option1' => $v['option1'], 'option2' => $v['option2'], 'option3' => $v['option3'], 'sku' => $v['sku'],
                'available' => $v['inventory_policy'] === 'continue' || !$v['track_inventory'] || (int) $v['inventory_qty'] > 0,
            ], Database::all("SELECT * FROM product_variants WHERE product_id = ? AND channel <> 'admin' ORDER BY position, id", [$id])),
            'metafields'         => new KeyedDrop(static fn(string $ns) => new KeyedDrop(static fn(string $k) => self::metafield($id, (int) ($r['units_sold'] ?? 0), $ns, $k))),
        ];
    }

    private static function metafield(int $pid, int $units, string $ns, string $key): mixed
    {
        if ($ns === 'custom' && $key === 'units_sold') {
            return ['value' => $units];
        }
        $row = Database::one('SELECT type, value FROM product_metafields WHERE product_id = ? AND namespace = ? AND mkey = ?', [$pid, $ns, $key]);
        if (!$row) {
            return null;
        }
        $v = $row['value'];
        if (str_starts_with((string) $row['type'], 'list.') || in_array($row['type'], ['json', 'rating'], true)) {
            $d = json_decode((string) $v, true);
            $v = $d ?? $v;
        }
        return ['value' => $v, 'type' => $row['type']];
    }

    public static function productByHandle(string $handle): ?array
    {
        $r = Database::one("SELECT * FROM products WHERE handle = ? AND status = 'active'", [$handle]);
        return $r ? self::product($r) : null;
    }

    // ---------------------------------------------------------------- collections

    public static function collection(array $r): array
    {
        $id = (int) $r['id'];
        return [
            'id'             => $id,
            'title'          => (string) $r['title'],
            'handle'         => (string) $r['handle'],
            'url'            => '/collections/' . $r['handle'],
            'description'    => new \App\Liquid\SafeString((string) ($r['description_html'] ?? '')),
            'image'          => ($r['image_local'] ?: $r['image_original']) ?: null,
            'banner_image'   => $r['banner_image'] ?: null,
            'products_count' => (int) $r['products_count'],
            'price_min'      => static fn() => (float) Database::value("SELECT COALESCE(MIN(p.price_min),0) FROM collection_products cp JOIN products p ON p.id = cp.product_id WHERE cp.collection_id = ? AND p.status = 'active'", [$id]),
            'products'       => static fn() => array_map([self::class, 'product'], Database::all(
                "SELECT p.* FROM collection_products cp JOIN products p ON p.id = cp.product_id WHERE cp.collection_id = ? AND p.status = 'active' ORDER BY cp.position, p.id LIMIT " . self::COLLECTION_PRODUCTS_MAX,
                [$id]
            )),
        ];
    }

    public static function collectionByHandle(string $handle): ?array
    {
        $r = Database::one('SELECT * FROM collections WHERE handle = ? AND is_published = 1', [$handle]);
        return $r ? self::collection($r) : null;
    }

    // ---------------------------------------------------------------- menus

    /** @return array<int,array{title:string,url:string,links:array}> */
    public static function menu(string $handle): array
    {
        $rows = Database::all('SELECT mi.id, mi.parent_id, mi.title, mi.url FROM menu_items mi JOIN menus m ON m.id = mi.menu_id WHERE m.handle = ? ORDER BY mi.parent_id, mi.position, mi.id', [$handle]);
        $by = [];
        foreach ($rows as $r) {
            $by[(int) ($r['parent_id'] ?? 0)][] = $r;
        }
        $build = static function (int $pid) use (&$build, $by): array {
            $out = [];
            foreach ($by[$pid] ?? [] as $r) {
                $out[] = ['title' => (string) $r['title'], 'url' => (string) $r['url'], 'links' => $build((int) $r['id'])];
            }
            return $out;
        };
        return $build(0);
    }

    // ---------------------------------------------------------------- shop

    public static function shop(): array
    {
        return [
            'name'       => (string) config('app.name', 'TM Perfume House'),
            'url'        => rtrim((string) config('app.url', ''), '/'),
            'currency'   => 'INR',
            'metafields' => new KeyedDrop(static fn(string $ns) => new KeyedDrop(static function (string $k) {
                return match ($k) {
                    'top20_handles'    => ['value' => array_column(Database::all("SELECT handle FROM products WHERE status = 'active' ORDER BY units_sold DESC, id LIMIT 20"), 'handle')],
                    'total_units_sold' => ['value' => (int) Database::value('SELECT COALESCE(SUM(units_sold),0) FROM products')],
                    default            => null,
                };
            })),
        ];
    }

    // ---------------------------------------------------------------- everything a template can read

    public static function globals(): array
    {
        return [
            'shop'         => self::shop(),
            'facts'        => StoreFacts::map(),
            'collections'  => new KeyedDrop(static fn(string $h) => self::collectionByHandle($h)),
            'all_products' => new KeyedDrop(static fn(string $h) => self::productByHandle($h)),
            'linklists'    => new KeyedDrop(static fn(string $h) => ['title' => $h, 'links' => self::menu($h)]),
            'settings'     => self::settings(),
        ];
    }

    /** Free settings saved from Store Controls (site_settings rows starting with "theme.") */
    public static function settings(): array
    {
        $out = [];
        foreach (Database::all("SELECT skey, svalue FROM site_settings WHERE skey LIKE 'theme.%'") as $r) {
            $out[substr((string) $r['skey'], 6)] = $r['svalue'];
        }
        return $out;
    }
}