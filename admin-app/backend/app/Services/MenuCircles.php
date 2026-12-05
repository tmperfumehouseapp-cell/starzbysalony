<?php
/**
 * Menu circles: the round pictures in the store menu ("Full Fragrance Collection") and on top of the
 * collection page. Each circle = a name, a cover picture and the page it opens (usually a collection).
 * Edited in the admin (Online Store > Menu circles); kept in site_settings as JSON.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Cache;
use App\Core\Database;

final class MenuCircles
{
    private const KEY = 'store.menu_circles';
    public const MAX = 40;

    /** The circles as saved (or the starting list copied from tmperfumehouse.com). */
    public static function all(): array
    {
        $v = Database::value('SELECT svalue FROM site_settings WHERE skey = ?', [self::KEY]);
        $list = is_string($v) ? json_decode($v, true) : null;
        return is_array($list) ? $list : self::defaults();
    }

    /** Checks and saves the list; returns the saved list. */
    public static function save(array $items): array
    {
        if (count($items) > self::MAX) {
            throw new \InvalidArgumentException('Up to ' . self::MAX . ' circles.');
        }
        $out = [];
        foreach (array_values($items) as $i => $it) {
            $label = trim((string) ($it['label'] ?? ''));
            $img = trim((string) ($it['img'] ?? ''));
            $url = trim((string) ($it['url'] ?? ''));
            $ring = trim((string) ($it['ring'] ?? ''));
            $n = $i + 1;
            if ($label === '' || mb_strlen($label) > 60) {
                throw new \InvalidArgumentException("Circle $n: write a name (up to 60 letters).");
            }
            // pictures: only our own uploads or the copied Shopify pictures
            if ($img !== '' && !preg_match('#^/(uploads|cdn/shop/files)/[A-Za-z0-9/_.\-]+$#', $img)) {
                throw new \InvalidArgumentException("Circle $n ($label): the picture address is not allowed. Upload the picture again.");
            }
            // links: a page of this shop only (starts with /), no scripts
            if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//') || preg_match('#[\s<>"\'\\\\]#', $url) || mb_strlen($url) > 600) {
                throw new \InvalidArgumentException("Circle $n ($label): choose a collection, or write a link that starts with /.");
            }
            if ($ring !== '' && !preg_match('/^#[0-9a-f]{6}$/i', $ring)) {
                $ring = '';
            }
            $out[] = ['label' => $label, 'img' => $img, 'url' => $url, 'ring' => $ring];
        }
        Database::execute('INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', [self::KEY, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        Cache::forget('store.circles');
        Cache::flush('pages');
        return $out;
    }

    /** For the shop: picture addresses ready to show (resized). */
    public static function forShop(): array
    {
        return Cache::remember('store.circles', 600, static fn(): array => array_map(static function (array $c): array {
            $img = (string) $c['img'];
            if (str_starts_with($img, '/uploads/')) {
                $img = '/cdn/img/' . substr($img, 9) . '?width=160';
            } elseif ($img !== '') {
                $img .= (str_contains($img, '?') ? '&' : '?') . 'width=160';
            }
            return ['label' => $c['label'], 'img' => $img, 'url' => $c['url'], 'ring' => $c['ring'] ?? ''];
        }, self::all()));
    }

    /** The circles of tmperfumehouse.com (November 2026), used until the list is saved in the admin. */
    public static function defaults(): array
    {
        return [
            ['label' => "All Perfume", 'img' => "/cdn/shop/files/1c14c74e6a758dfdf8ef84f63081bde2.jpg", 'url' => "/collections/tmperfumehouse-full-collection", 'ring' => ""],
            ['label' => "Women Love on Men", 'img' => "/cdn/shop/files/Insta_higligt_4de6bda6-0548-459c-85d8-bd7b952f0850.png", 'url' => "/collections/fragrantica", 'ring' => ""],
            ['label' => "Celebrity Fragrance", 'img' => "/cdn/shop/files/WhatsApp_Image_2026-09-08_at_7.32.19_PM.jpg", 'url' => "/collections/celebrity-fragrances-inspired-perfumes-tmperfumehouse", 'ring' => ""],
            ['label' => "Best Seller Women", 'img' => "/cdn/shop/files/WhatsApp_Image_2026-09-08_at_7.36.58_PM.jpg", 'url' => "/collections/tmperfumehouse-full-collection?filter.p.m.custom.gender=gid%3A%2F%2Fshopify%2FFilterSettingGroup%2F185106738&filter.p.m.custom.shoy_by_category=gid%3A%2F%2Fshopify%2FFilterSettingGroup%2F185237810", 'ring' => ""],
            ['label' => "Best Seller Men", 'img' => "/cdn/shop/files/WhatsApp_Image_2026-09-17_at_2.45.54_PM_1.webp", 'url' => "/collections/best-sellers-men-top-50", 'ring' => ""],
            ['label' => "Everyday", 'img' => "/cdn/shop/files/WhatsApp_Image_2026-09-08_at_7.42.15_PM.jpg", 'url' => "/collections/tmperfumehouse-full-collection?filter.p.m.custom.shoy_by_category=Everyday", 'ring' => ""],
            ['label' => "Superbly Fresh", 'img' => "/cdn/shop/files/WhatsApp_Image_2026-09-08_at_7.36.26_PM.jpg", 'url' => "/collections/tmperfumehouse-full-collection?filter.p.m.custom.shoy_by_category=Fresh+%26+Summer", 'ring' => ""],
            ['label' => "Compliment Getter", 'img' => "/cdn/shop/files/WhatsApp_Image_2026-09-08_at_7.31.37_PM.jpg", 'url' => "/collections/tmperfumehouse-full-collection?filter.p.m.custom.shoy_by_category=gid%3A%2F%2Fshopify%2FFilterSettingGroup%2F185303346", 'ring' => ""],
            ['label' => "Party & Nightout", 'img' => "/cdn/shop/files/WhatsApp_Image_2026-09-08_at_7.39.55_PM.jpg", 'url' => "/collections/tmperfumehouse-full-collection?filter.p.m.custom.shoy_by_category=Party+%26+Nightout", 'ring' => ""],
            ['label' => "Our OG", 'img' => "/cdn/shop/files/Insta_higligt_1_cf115c84-207a-4bdd-a6ea-25dc9be24d9a.png", 'url' => "/pages/og", 'ring' => "#D7262B"],
            ['label' => "10+ Hours", 'img' => "/cdn/shop/files/10_hours.webp", 'url' => "/collections/super-long-lasting-fragrances", 'ring' => ""],
            ['label' => "Oud Fragrances", 'img' => "/cdn/shop/files/parth_personal_logo_changes_3.png", 'url' => "/collections/tmperfumehouse-full-collection?filter.p.m.custom.notes=Agarwood&filter.p.m.custom.notes=gid%3A%2F%2Fshopify%2FFilterSettingGroup%2F189301042&page=2", 'ring' => ""],
            ['label' => "College Fragrances", 'img' => "/cdn/shop/files/WhatsApp_Image_2026-09-08_at_7.27.37_PM.jpg", 'url' => "/collections/tmperfumehouse-full-collection?filter.p.m.custom.shoy_by_category=College+Fragrances", 'ring' => ""],
            ['label' => "Middle eastern", 'img' => "/cdn/shop/files/WhatsApp_Image_2026-09-08_at_7.39.14_PM.jpg", 'url' => "/collections/tmperfumehouse-full-collection?filter.p.m.custom.shoy_by_category=Middle+Eastern+Fragrances", 'ring' => ""],
            ['label' => "Royal's Fragrances", 'img' => "/cdn/shop/files/new_website_perfume_vibe_-2_2682_x_4023_px.png", 'url' => "/collections/high-society", 'ring' => ""],
            ['label' => "Shin-chan’s Ra*sasi Vault", 'img' => "/cdn/shop/files/62_c7b95733-bd29-462c-9ef7-af1137ff2c94.png", 'url' => "/collections/rasasi-series", 'ring' => ""],
            ['label' => "Shin-chan’s Most Wanted", 'img' => "/cdn/shop/files/new_website_perfume_vibe__-4_2682_x_4023_px.png", 'url' => "/collections/shinchan-azzaro-collection", 'ring' => ""],
        ];
    }
}
