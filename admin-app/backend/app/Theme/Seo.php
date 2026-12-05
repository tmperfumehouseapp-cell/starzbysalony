<?php
/**
 * Seo: what Google (and WhatsApp / Facebook link previews) read from the shop.
 *
 *   handle()  /robots.txt   rules for search engines + where the sitemap is
 *             /sitemap.xml  every page Google should know: home, about, help, offer pages, collections, products (with photo)
 *   head()    the <head> of the HTML store pages, made on the server (Google reads it before any script runs):
 *             the real <title> and description, the one main address (canonical), share preview (Open Graph), and
 *             structured data (JSON-LD): Product with price, stock and star rating; the shop itself on the home page.
 *
 * The main address is always https://tmperfumehouse.com (www and the old test address point there).
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Cache;
use App\Core\Database;

final class Seo
{
    public const SITE = 'https://tmperfumehouse.com';
    private const BRAND = 'TM Perfume House';
    private const DEFAULT_DESC = '482+ long-lasting recreated perfumes with 22-25% oil concentration. 95% true to the original, 30-day returns, COD and free shipping above ₹999.';

    /** Google Search Console ownership files (keep them: Google checks again from time to time). */
    public const GOOGLE_FILES = ['googlebe7cd5bf2fda4498.html'];

    /** Answers /robots.txt, /sitemap.xml and the Google ownership files. Returns false for other addresses. */
    public static function handle(string $method, string $path): bool
    {
        if (in_array($method, ['GET', 'HEAD'], true) && in_array(ltrim($path, '/'), self::GOOGLE_FILES, true)) {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: public, max-age=3600');
            if ($method === 'GET') {
                echo 'google-site-verification: ' . ltrim($path, '/');
            }
            exit;
        }
        if (!in_array($method, ['GET', 'HEAD'], true) || !in_array($path, ['/robots.txt', '/sitemap.xml'], true)) {
            return false;
        }
        $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '');
        $main = in_array($host, ['tmperfumehouse.com', 'www.tmperfumehouse.com'], true);
        header('Cache-Control: public, max-age=3600');
        header('X-Cache-Tags: ' . \App\Services\Varnish::TAG);
        if ($path === '/robots.txt') {
            header('Content-Type: text/plain; charset=utf-8');
            if ($method === 'GET') {
                echo $main ? self::robots() : "# This is a copy of " . self::SITE . " - please use that address.\nUser-agent: *\nDisallow: /\n";
            }
            exit;
        }
        header('Content-Type: application/xml; charset=utf-8');
        if ($method === 'GET') {
            echo (string) Cache::remember('seo.sitemap', 3600, static fn(): string => self::sitemap());
        }
        exit;
    }

    private static function robots(): string
    {
        return "User-agent: *\n"
            . "Disallow: /admin/\n"
            . "Disallow: /backend/\n"
            . "Disallow: /checkout\n"
            . "Disallow: /cart\n"
            . "Disallow: /account\n"
            . "Disallow: /pay/\n"
            . "Disallow: /tm-checkout/\n"
            . "Disallow: /tm-account/\n"
            . "Disallow: /tm-pay/\n"
            . "Disallow: /search\n"
            . "Disallow: /*?*sort_by=\n"
            . "Disallow: /*?*filter.\n"
            . "\nSitemap: " . self::SITE . "/sitemap.xml\n";
    }

    private static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A picture address as a full https address ('' when there is none). */
    private static function abs(string $src): string
    {
        if ($src === '') {
            return '';
        }
        if (str_starts_with($src, '//')) {
            return 'https:' . $src;
        }
        if ($src[0] === '/') {
            return self::SITE . $src;
        }
        return preg_match('#^https?://#', $src) ? $src : '';
    }

    private static function sitemap(): string
    {
        $urls = [['/', date('Y-m-d'), '1.0', ''], ['/collections/all', date('Y-m-d'), '0.8', ''], ['/pages/about_us', '', '0.4', ''], ['/pages/help_desk', '', '0.4', ''], ['/pages/store', '', '0.5', '']];
        try {
            foreach (Database::all("SELECT handle FROM offer_pages WHERE is_active = 1") as $r) {
                $urls[] = ['/pages/' . $r['handle'], '', '0.6', ''];
            }
        } catch (\Throwable) {
            // no offer pages table yet
        }
        foreach (Database::all("SELECT handle, updated_at FROM collections WHERE is_published = 1 AND handle <> 'all' ORDER BY id") as $r) {
            $urls[] = ['/collections/' . $r['handle'], substr((string) $r['updated_at'], 0, 10), '0.7', ''];
        }
        foreach (Database::all("SELECT p.handle, p.updated_at, (SELECT COALESCE(NULLIF(pi.src_local, ''), pi.src_original) FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.position, pi.id LIMIT 1) img
                FROM products p WHERE p.status = 'active' ORDER BY p.units_sold DESC, p.id") as $r) {
            $urls[] = ['/products/' . $r['handle'], substr((string) $r['updated_at'], 0, 10), '0.9', self::abs((string) ($r['img'] ?? ''))];
        }
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
        foreach ($urls as [$loc, $mod, $prio, $img]) {
            $out .= '<url><loc>' . self::x(self::SITE . $loc) . '</loc>' . ($mod !== '' ? '<lastmod>' . $mod . '</lastmod>' : '') . '<priority>' . $prio . '</priority>'
                . ($img !== '' ? '<image:image><image:loc>' . self::x($img) . '</image:loc></image:image>' : '') . "</url>\n";
        }
        return $out . "</urlset>\n";
    }

    // ------------------------------------------------------------------ <head> of the HTML store pages

    /** Plain text from HTML, one line, at most $max characters (cut at a word). */
    private static function plain(string $html, int $max = 160): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], [' <br', ' </p>', ' </li>'], $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        if (mb_strlen($t) <= $max) {
            return $t;
        }
        $cut = mb_substr($t, 0, $max - 1);
        $sp = mb_strrpos($cut, ' ');
        return rtrim($sp !== false && $sp > $max * 0.6 ? mb_substr($cut, 0, $sp) : $cut, " ,.;:-") . '…';
    }

    /** "Name | TM Perfume House", unless the name already has the shop's name in it. */
    private static function title(string $name): string
    {
        $name = trim($name);
        return preg_match('/tm ?perfume ?house|tmph/i', $name) ? $name : $name . ' | ' . self::BRAND;
    }

    /** Facts about a product for its page head (cached 10 minutes). */
    private static function product(string $handle): ?array
    {
        $p = Cache::remember('seo.p.' . $handle, 600, static function () use ($handle): array {
            $r = Database::one("SELECT p.id, p.title, p.seo_title, p.seo_description, p.description_html, p.product_type, p.vendor, p.price_min, p.price_max, p.rating, p.rating_count,
                    (SELECT COALESCE(NULLIF(pi.src_local, ''), pi.src_original) FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.position, pi.id LIMIT 1) img,
                    (SELECT COUNT(*) FROM product_variants v WHERE v.product_id = p.id AND v.channel <> 'admin' AND (v.track_inventory = 0 OR v.inventory_qty > 0 OR v.inventory_policy = 'continue')) avail,
                    (SELECT v.sku FROM product_variants v WHERE v.product_id = p.id AND v.channel <> 'admin' ORDER BY v.position, v.id LIMIT 1) sku
                FROM products p WHERE p.handle = ? AND p.status = 'active' LIMIT 1", [$handle]);
            return $r ?: [];
        });
        return $p ?: null;
    }

    private static function collection(string $handle): ?array
    {
        $c = Cache::remember('seo.c.' . $handle, 600, static function () use ($handle): array {
            $r = Database::one('SELECT title, seo_title, seo_description, description_html, COALESCE(NULLIF(image_local, \'\'), image_original) img FROM collections WHERE handle = ? AND is_published = 1 LIMIT 1', [$handle]);
            return $r ?: [];
        });
        return $c ?: null;
    }

    /**
     * Puts the right <title>, description, main address, share preview and structured data in a store page.
     * @param string $file   index.html | collection.html | product.html | about.html | help.html | offer.html | account.html
     * @param string $handle the product / collection handle ('' for other pages)
     * @param bool   $found  false = a missing product / collection (then: noindex)
     */
    public static function head(string $html, string $file, string $handle, bool $found, string $path): string
    {
        try {
            $title = '';
            $desc = '';
            $img = '';
            $type = 'website';
            $ld = [];
            $canon = $path === '' ? '/' : $path;
            $extra = '';
            if (!$found || $file === 'account.html') {      // a missing product / collection, or the customer's own page
                $extra .= preg_match('#<meta name="robots"#i', $html) ? '' : '<meta name="robots" content="noindex">';
                $canon = '';
            } elseif ($file === 'index.html') {
                $title = '';                                  // the page file's own title and description
                $canon = '/';
                $ld[] = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => self::BRAND, 'url' => self::SITE . '/', 'logo' => self::SITE . '/admin/assets/app/apple-180.png'];
                $ld[] = ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => self::BRAND, 'url' => self::SITE . '/'];
            } elseif ($file === 'product.html' && $handle !== '' && ($p = self::product($handle)) !== null) {
                $name = trim((string) $p['title']);
                $title = self::title((string) ($p['seo_title'] ?: $name));
                $desc = self::plain((string) ($p['seo_description'] ?: $p['description_html']));
                if ($desc === '') {
                    $desc = self::plain($name . ' - long-lasting inspired perfume by ' . self::BRAND . '. 22-25% oil concentration, COD and free shipping above ₹999.');
                }
                $img = self::abs((string) ($p['img'] ?? ''));
                $type = 'product';
                $canon = '/products/' . $handle;
                $low = (float) $p['price_min'];
                $high = max($low, (float) $p['price_max']);
                $prod = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $name, 'url' => self::SITE . $canon, 'description' => $desc,
                    'brand' => ['@type' => 'Brand', 'name' => self::BRAND]];
                if ($img !== '') {
                    $prod['image'] = [$img];
                }
                if ((string) ($p['sku'] ?? '') !== '') {
                    $prod['sku'] = (string) $p['sku'];
                }
                if ((string) $p['product_type'] !== '') {
                    $prod['category'] = (string) $p['product_type'];
                }
                if ($low > 0) {
                    $stock = (int) $p['avail'] > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';
                    $prod['offers'] = $low === $high
                        ? ['@type' => 'Offer', 'url' => self::SITE . $canon, 'priceCurrency' => 'INR', 'price' => number_format($low, 2, '.', ''), 'availability' => $stock, 'itemCondition' => 'https://schema.org/NewCondition']
                        : ['@type' => 'AggregateOffer', 'url' => self::SITE . $canon, 'priceCurrency' => 'INR', 'lowPrice' => number_format($low, 2, '.', ''), 'highPrice' => number_format($high, 2, '.', ''), 'availability' => $stock];
                    $extra .= '<meta property="product:price:amount" content="' . number_format($low, 2, '.', '') . '"><meta property="product:price:currency" content="INR">';
                }
                if ((int) $p['rating_count'] > 0 && (float) $p['rating'] > 0) {
                    $prod['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => round((float) $p['rating'], 1), 'reviewCount' => (int) $p['rating_count'], 'bestRating' => 5, 'worstRating' => 1];
                }
                $ld[] = $prod;
                $ld[] = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => self::SITE . '/'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => $name, 'item' => self::SITE . $canon]]];
            } elseif ($file === 'collection.html') {
                $c = $handle !== '' && $handle !== 'all' ? self::collection($handle) : ['title' => 'All perfumes', 'seo_title' => '', 'seo_description' => '', 'description_html' => '', 'img' => ''];
                if ($c !== null) {
                    $name = trim((string) $c['title']);
                    $title = self::title((string) ($c['seo_title'] ?: $name));
                    $desc = self::plain((string) ($c['seo_description'] ?: $c['description_html']));
                    if ($desc === '') {
                        $desc = self::plain($name . ' at ' . self::BRAND . ': long-lasting inspired perfumes with 22-25% oil concentration. COD, 30-day returns, free shipping above ₹999.');
                    }
                    $img = self::abs((string) ($c['img'] ?? ''));
                    $canon = '/collections/' . ($handle !== '' ? $handle : 'all');
                    $pg = (int) ($_GET['page'] ?? 1);
                    if ($pg > 1) {
                        $canon .= '?page=' . $pg;
                    }
                    $ld[] = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
                        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => self::SITE . '/'],
                        ['@type' => 'ListItem', 'position' => 2, 'name' => $name, 'item' => self::SITE . '/collections/' . ($handle !== '' ? $handle : 'all')]]];
                }
            }
            // <title> and description: replace the sample ones of the page file
            if ($title !== '') {
                $html = preg_replace('#<title>[^<]*</title>#', '<title>' . htmlspecialchars($title, ENT_QUOTES) . '</title>', $html, 1) ?? $html;
            }
            if ($desc !== '') {
                $d = htmlspecialchars($desc, ENT_QUOTES);
                $html = preg_match('#<meta name="description"[^>]*>#', $html)
                    ? (preg_replace('#<meta name="description"[^>]*>#', '<meta name="description" content="' . $d . '">', $html, 1) ?? $html)
                    : $html;
            }
            preg_match('#<title>([^<]*)</title>#', $html, $tm);
            preg_match('#<meta name="description" content="([^"]*)"#', $html, $dm);
            $ogTitle = $tm[1] ?? self::BRAND;
            $ogDesc = $dm[1] ?? htmlspecialchars(self::DEFAULT_DESC, ENT_QUOTES);
            $h = $extra;
            if ($canon !== '') {
                $u = htmlspecialchars(self::SITE . $canon, ENT_QUOTES);
                $h .= '<link rel="canonical" href="' . $u . '"><meta property="og:url" content="' . $u . '">';
            }
            $h .= '<meta property="og:site_name" content="' . self::BRAND . '"><meta property="og:type" content="' . $type . '">'
                . '<meta property="og:title" content="' . $ogTitle . '"><meta property="og:description" content="' . $ogDesc . '">'
                . ($img !== '' ? '<meta property="og:image" content="' . htmlspecialchars($img, ENT_QUOTES) . '"><meta name="twitter:card" content="summary_large_image">' : '<meta name="twitter:card" content="summary">');
            foreach ($ld as $j) {
                $h .= '<script type="application/ld+json">' . json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
            }
            $pos = stripos($html, '</head>');
            return $pos === false ? $html : substr($html, 0, $pos) . $h . "\n" . substr($html, $pos);
        } catch (\Throwable $e) {
            app_log('seo head: ' . $e->getMessage());
            return $html;
        }
    }
}
