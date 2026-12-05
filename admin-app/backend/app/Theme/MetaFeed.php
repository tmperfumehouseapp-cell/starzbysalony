<?php
/**
 * MetaFeed: the product list for the Facebook / Instagram catalog (Meta Commerce Manager > Data sources > Data feed,
 * scheduled every hour from https://tmperfumehouse.com/tm-feed/facebook.csv).
 *
 * One row per variant (every size). The IDs are the SAME as the catalog made by the Shopify Facebook app:
 *   id = Shopify variant number, item_group_id = Shopify product number (own numbers for products made here later),
 * so the running ads and product sets keep their products; only the links (now tmperfumehouse.com), prices,
 * stock and photos come from this website. Active products with a price only. Cached 30 minutes.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Cache;
use App\Core\Database;

final class MetaFeed
{
    private const SITE = 'https://tmperfumehouse.com';
    private const BRAND = 'TM Perfume House';
    /** Google / Meta category "Health & Beauty > Personal Care > Cosmetics > Perfume & Cologne" */
    private const PERFUME_CATEGORY = '479';

    public static function handle(string $method, string $path): bool
    {
        if (!in_array($method, ['GET', 'HEAD'], true) || $path !== '/tm-feed/facebook.csv') {
            return false;
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: inline; filename="facebook.csv"');
        header('Cache-Control: public, max-age=1800');
        header('X-Robots-Tag: noindex');
        header('X-Cache-Tags: ' . \App\Services\Varnish::TAG);
        if ($method === 'GET') {
            echo (string) Cache::remember('feed.facebook', 1800, static fn(): string => self::csv());
        }
        exit;
    }

    private static function img(string $src): string
    {
        if ($src === '') {
            return '';
        }
        if (str_starts_with($src, '/uploads/')) {
            return self::SITE . '/cdn/img/' . substr($src, 9) . '?width=1080';
        }
        if (str_starts_with($src, '//')) {
            return 'https:' . $src;
        }
        if ($src[0] === '/') {
            return self::SITE . $src;
        }
        return preg_match('#^https://#', $src) ? $src : '';
    }

    private static function plain(string $html, int $max): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], [' <br', ' </p>', ' </li>'], $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)) . '…' : $t;
    }

    /** @return string[] one CSV row per variant */
    public static function rows(): array
    {
        $images = [];
        foreach (Database::all("SELECT i.id, i.product_id, COALESCE(NULLIF(i.src_local, ''), i.src_original) src FROM product_images i
                JOIN products p ON p.id = i.product_id WHERE p.status = 'active' AND (i.media_type IS NULL OR i.media_type = '' OR i.media_type = 'image')
                ORDER BY i.product_id, i.position, i.id") as $r) {
            $images[(int) $r['product_id']][(int) $r['id']] = self::img((string) $r['src']);
        }
        $rows = Database::all("SELECT p.id pid, p.shopify_id psid, p.handle, p.title, p.description_html, p.product_type,
                v.id vid, v.shopify_id vsid, v.title vtitle, v.option1, v.price, v.compare_at_price, v.image_id, v.sku,
                v.track_inventory, v.inventory_qty, v.inventory_policy
            FROM product_variants v JOIN products p ON p.id = v.product_id
            WHERE p.status = 'active' AND v.price > 0 AND v.channel <> 'admin' ORDER BY p.units_sold DESC, p.id, v.position, v.id");
        $out = [];
        foreach ($rows as $r) {
            $pid = (int) $r['pid'];
            $pics = array_values(array_filter($images[$pid] ?? []));
            $main = (int) $r['image_id'] > 0 && !empty($images[$pid][(int) $r['image_id']]) ? $images[$pid][(int) $r['image_id']] : ($pics[0] ?? '');
            if ($main === '') {
                continue;                                                   // Meta needs a photo
            }
            $more = array_slice(array_values(array_filter($pics, static fn($u) => $u !== $main)), 0, 9);
            $vid = (int) $r['vid'];
            $id = (int) $r['vsid'] > 0 ? (string) (int) $r['vsid'] : 'tm' . $vid;
            $group = (int) $r['psid'] > 0 ? (string) (int) $r['psid'] : 'tmp' . $pid;
            $title = trim((string) $r['title']);
            $desc = self::plain((string) $r['description_html'], 4900);
            if ($desc === '') {
                $desc = $title . ' - long-lasting perfume by ' . self::BRAND . '. COD available, free shipping above ₹999.';
            }
            $price = (float) $r['price'];
            $compare = (float) ($r['compare_at_price'] ?? 0);
            $stock = (int) $r['track_inventory'] === 1 && (int) $r['inventory_qty'] <= 0 && (string) $r['inventory_policy'] !== 'continue' ? 'out of stock' : 'in stock';
            $size = trim((string) ($r['option1'] ?: $r['vtitle']));
            if (strcasecmp($size, 'Default Title') === 0) {
                $size = '';
            }
            $type = trim((string) $r['product_type']);
            $out[] = [
                'id' => $id,
                'title' => mb_substr($title, 0, 200),
                'description' => $desc,
                'availability' => $stock,
                'condition' => 'new',
                'price' => number_format($compare > $price ? $compare : $price, 2, '.', '') . ' INR',
                'sale_price' => $compare > $price ? number_format($price, 2, '.', '') . ' INR' : '',
                'link' => self::SITE . '/products/' . $r['handle'] . '?variant=' . $vid . '&utm_source=facebook&utm_medium=catalog',
                'image_link' => $main,
                'additional_image_link' => implode(',', $more),
                'brand' => self::BRAND,
                'item_group_id' => $group,
                'google_product_category' => preg_match('/perfume|attar|parfum|fragrance/i', $type . ' ' . $title) ? self::PERFUME_CATEGORY : '',
                'product_type' => $type,
                'size' => mb_substr($size, 0, 100),
            ];
        }
        return $out;
    }

    private static function csv(): string
    {
        $rows = self::rows();
        $f = fopen('php://temp', 'r+');
        fputcsv($f, ['id', 'title', 'description', 'availability', 'condition', 'price', 'sale_price', 'link', 'image_link', 'additional_image_link',
            'brand', 'item_group_id', 'google_product_category', 'product_type', 'size'], ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($f, array_values($r), ',', '"', '');
        }
        rewind($f);
        return (string) stream_get_contents($f);
    }
}
