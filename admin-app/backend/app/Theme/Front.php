<?php
/**
 * Front: the public website entry. Answers /cdn/..., old-link redirects, cached pages and then the real page (Site).
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Cache;
use App\Core\Database;

final class Front
{
    /** ?v= of store/js/track.js (shop analytics), also used by the checkout page */
    /** ?v= of store/js/offers.js when it is added to theme pages (keep in step with the store pages) */
    public const OFFERS_V = '20261293';
    public const TRACK_V ='20261284';

    public static function run(): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = rawurldecode((string) (parse_url($uri, PHP_URL_PATH) ?: '/'));
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        if (strlen($uri) > 2000 || preg_match('/[\x00-\x1f]/', $path)) {
            self::plain(404, 'Not found');
        }
        // one cart only: the old theme cart page (/cart) opens our checkout page, which shows the cart (+/-, remove), coupon and Pay
        if ($path === '/cart' && in_array($method, ['GET', 'HEAD'], true)) {
            $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
            header('Cache-Control: private, no-store');
            header('Location: /checkout' . ($qs !== '' ? '?' . $qs : ''), true, 302);
            exit;
        }
        // old Shopify-only links (checkouts, order status, cart links) go on to the Shopify store's own address
        if (ShopifyLinks::handle($method, $path, $uri)) {
            return;
        }
        // cart: /cart.js, /cart/add(.js) ... (also POST) and /discount/CODE
        if ((str_starts_with($path, '/cart') || str_starts_with($path, '/discount/') || str_starts_with($path, '/variants/') || (str_starts_with($path, '/products/') && preg_match('/\.js(on)?$/', $path))) && in_array($method, ['GET', 'POST'], true) && Cart::handle($method, $path)) {
            return;
        }
        // your own checkout page + its small JSON endpoints
        if (($path === '/checkout' || str_starts_with($path, '/checkout/') || str_starts_with($path, '/tm-checkout/')) && in_array($method, ['GET', 'POST'], true) && CheckoutFront::handle($method, $path)) {
            return;
        }
        // checkout links sent from the WhatsApp chat (HRMS): /o/TOKEN fills the cart and opens the checkout (no order until the customer places it)
        if ($method === 'GET' && preg_match('#^/o/([a-z0-9]{6,20})/?$#', $path, $om)) {
            \App\Services\CheckoutLinks::open($om[1]);
        }
        // payment links sent by staff: /pay/TOKEN (the page) and /tm-pay/start
        if ((str_starts_with($path, '/pay/') || str_starts_with($path, '/tm-pay/')) && in_array($method, ['GET', 'POST'], true) && PayFront::handle($method, $path)) {
            return;
        }
        // Meta pixel: /tm-pixel/p.js (events script) and /tm-pixel/ids (product ids for the catalog)
        if (str_starts_with($path, '/tm-pixel/') && PixelFront::handle($method, $path)) {
            return;
        }
        // for Google: /robots.txt, /sitemap.xml and the Search Console ownership file
        if (($path === '/robots.txt' || $path === '/sitemap.xml' || preg_match('#^/google[0-9a-f]{16}\.html$#', $path)) && Seo::handle($method, $path)) {
            return;
        }
        // the product list for the Facebook / Instagram catalog: /tm-feed/facebook.csv
        if ($path === '/tm-feed/facebook.csv' && MetaFeed::handle($method, $path)) {
            return;
        }
        // sales team link: popups off on this phone (Services/StaffView.php)
        if ($path === '/tm-staff' && \App\Services\StaffView::handle($method, $path)) {
            return;
        }
        // Google Analytics: /tm-ga/js (the shop events script)
        if ($path === '/tm-ga/js' && GaFront::handle($method, $path)) {
            return;
        }
        // speed pack: /tm-speed/s (script), saved Google fonts, control addresses
        if (str_starts_with($path, '/tm-speed/') && Speed::handle($method, $path)) {
            return;
        }
        // your own cart drawer: /tm-cart/drawer (script), /tm-cart/extra (upsell + coupon), /tm-cart/coupon
        if (str_starts_with($path, '/tm-cart/') && in_array($method, ['GET', 'POST'], true) && CartDrawerFront::handle($method, $path)) {
            return;
        }
        // "Login to check": the offer lock on product pages (state, events, OTP)
        if (str_starts_with($path, '/tm-offer/') && in_array($method, ['GET', 'POST'], true)) {
            OfferLockFront::handle($method, $path);
        }
        // "My account": OTP login + order history (JSON for /account)
        if (str_starts_with($path, '/tm-account/') && in_array($method, ['GET', 'POST'], true)) {
            AccountFront::handle($method, $path);
        }
        // "Write a review" + the personal review link (JSON for the product page and /r/CODE)
        if (str_starts_with($path, '/tm-review/') && in_array($method, ['GET', 'POST'], true)) {
            ReviewFront::handle($method, $path);
        }
        // Shiprocket tracking updates (Shiprocket > Settings > API > Webhooks)
        if ($path === '/tm-ship/hook' && $method === 'POST') {
            \App\Services\Shiprocket::webhook();
        }
        // API for other companies (keys made in Settings > API keys): /api/v1/...
        if ($path === '/api/v1' || str_starts_with($path, '/api/v1/')) {
            \App\Api\OpenApi::run($method, $path);
        }
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            header('Allow: GET, HEAD');
            self::plain(405, 'Method not allowed');
        }

        // the new HTML store answers the main addresses (/, /collections/x, /products/x, About us, Help)
        if (self::htmlStore($path, $method)) {
            return;
        }

        $dir = ThemeBuilder::ensure();
        // product pictures and Shopify files do not need a theme: the new HTML store uses them without one
        if ($dir === null && preg_match('#^/cdn/(img|shop/files)/#', $path)) {
            $empty = ThemeBuilder::cacheDir() . '/no-theme';
            if (!is_dir($empty)) {
                @mkdir($empty, 0775, true);
            }
            (new Cdn(new ThemeFiles($empty, ThemeBuilder::cacheDir()), ThemeBuilder::cacheDir()))->serve($uri, $method);
            return;
        }
        if ($dir === null) {
            self::plain(503, 'The shop has no theme yet. In the admin open Online Store > Themes, import your Shopify theme and click Publish.');
        }

        if (str_starts_with($path, '/cdn/')) {
            (new Cdn(new ThemeFiles($dir, ThemeBuilder::cacheDir()), ThemeBuilder::cacheDir()))->serve($uri, $method);
            return;
        }

        // old links keep working: 301 from the redirects table
        $red = Database::one('SELECT to_path, code FROM redirects WHERE from_path = ? LIMIT 1', [$path]);
        if ($red && $red['to_path'] !== '' && $red['to_path'][0] === '/' && !str_starts_with($red['to_path'], '//')) {
            redirect($red['to_path'] . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? (str_contains($red['to_path'], '?') ? '&' : '?') . $_SERVER['QUERY_STRING'] : ''), in_array((int) $red['code'], [301, 302], true) ? (int) $red['code'] : 301);
        }

        $query = Cache::queryKey((string) ($_SERVER['QUERY_STRING'] ?? ''));
        $ttl = (int) config('cache.pages.ttl', 600);
        // A saved page is the page of a visitor WITHOUT a cart. A visitor with a cart may also be given it (the header cart
        // count is filled in by /tm-speed/s) when the slide cart is on and the page does not show the cart itself.
        $cartVisitor = Cart::hasCart();
        $cartPage = $path === '/cart' || str_starts_with($path, '/cart/') || $path === '/account' || str_starts_with($path, '/account/') || str_starts_with($path, '/r/');
        $full = ($_GET['tm_full_filters'] ?? '') === '1';          // the long filter lists: never saved
        $mayRead = $ttl > 0 && !self::isAdmin() && !$cartPage && !$full;
        $mayWrite = $mayRead && !$cartVisitor && Cache::pageCacheable($query);
        if ($mayRead && ($hit = Cache::getPage($path, $query)) !== null && (!$cartVisitor || (Speed::on('cart_cache') && str_contains($hit, '/tm-cart/drawer') && str_contains($hit, '/tm-speed/s?v=')))) {
            header('X-Cache: HIT');
            self::cacheHeaders(true);
            header('Content-Type: text/html; charset=utf-8');
            if ($method !== 'HEAD') {
                echo $hit;
            }
            return;
        }

        $origin = rtrim((string) config('app.url', ''), '/');
        if ($origin === '') {
            $origin = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        $site = new Site($dir, ThemeBuilder::cacheDir());
        $r = $site->respond($method, $uri, $origin);
        if ($r['status'] === 200 && stripos((string) ($r['headers']['Content-Type'] ?? 'text/html'), 'html') !== false) {
            $r['body'] = CartDrawerFront::inject((string) $r['body']);      // adds the cart drawer script tag when the drawer is on
            $r['body'] = CartPage::inject((string) $r['body'], $path);      // the clearer /cart page (only that page)
            $r['body'] = PixelFront::inject((string) $r['body'], self::isAdmin());   // Meta pixel (not for logged-in staff)
            $r['body'] = GaFront::inject((string) $r['body'], self::isAdmin());      // Google Analytics (not for logged-in staff)
            $r['body'] = self::offersInject((string) $r['body']);           // combo offers + WhatsApp messages from Bundle deals
            $r['body'] = self::tickerInject((string) $r['body']);           // names sliding up in the empty search box
            $r['body'] = self::searchPageInject((string) $r['body'], $path); // /search: smaller top gap, rounded search box
            $r['body'] = Speed::filter($r['body']);                         // local fonts + pictures, speed.js
            $r['body'] = self::staffHead((string) $r['body']);              // sales team phones: no popups
        } elseif ($r['status'] === 404 && stripos((string) ($r['headers']['Content-Type'] ?? 'text/html'), 'html') !== false) {
            $r['body'] = GaFront::inject((string) $r['body'], self::isAdmin(), true);   // Google Analytics: counts broken links
            if (!self::isAdmin()) {
                \App\Services\Analytics::notFound($path);            // Admin > Analytics > Broken links
            }
        }

        $shared = $r['status'] === 200 && $mayWrite && !Cache::pageSkipped();
        if ($shared) {
            Cache::putPage($path, $query, $r['body'], $ttl);
        }
        http_response_code($r['status']);
        foreach ($r['headers'] as $k => $v) {
            header($k . ': ' . $v);
        }
        header('X-Cache: MISS');
        self::cacheHeaders($shared);
        if ($method !== 'HEAD') {
            echo $r['body'];
        }
        Speed::after();                     // saves fonts / pictures the page asked for, after the visitor already has the page
    }

    /**
     * Theme pages (about, contact, policies ...) also show the help popup and offer buttons: give them the offer list and
     * store/js/offers.js, like the shop's own pages, so every price and WhatsApp message there follows Bundle deals too.
     */
    /** The search page (/search): less empty space above the box, and a rounded search box like the search popup. */
    private const SEARCH_CSS = '.search-page__header{padding-top:20px!important}.search-page__header .text-block--heading h3{font-size:22px;margin:0}search-page-input-component{margin:12px 0 10px!important}.search-page-input{border:1.5px solid #ecdcc4!important;border-radius:999px!important;background:#fff!important;padding-top:14px!important;padding-bottom:14px!important;font-size:15px!important;box-shadow:0 3px 14px rgba(122,74,16,.07)!important;transition:border-color .15s,box-shadow .15s}.search-page-input:focus,.search-page-input:focus-visible{outline:0!important;border-color:#e8a020!important;box-shadow:0 0 0 4px rgba(232,160,32,.16)!important}@media (max-width:749px){.search-page__header{padding-top:14px!important}.search-page__header .text-block--heading h3{font-size:19px}search-page-input-component{margin:10px 0 8px!important}}';

    private static function searchPageInject(string $html, string $path): string
    {
        if ($path !== '/search' || str_contains($html, 'id="tm-search-page"') || ($hp = stripos($html, '</head>')) === false) {
            return $html;
        }
        return substr($html, 0, $hp) . '<style id="tm-search-page">' . self::SEARCH_CSS . '</style>' . substr($html, $hp);
    }

    /** The theme's search window: perfume names slide up in the empty box (store/js/search-ticker.js), instead of the typing effect. */
    private static function tickerInject(string $html): string
    {
        if (!str_contains($html, 'id="cmdk-input"') || str_contains($html, 'search-ticker.js') || ($bp = strripos($html, '</body>')) === false) {
            return $html;
        }
        return substr($html, 0, $bp) . '<script src="/store/js/search-ticker.js?v=20261223" defer></script>' . "\n" . substr($html, $bp);
    }

    private static function offersInject(string $html): string
    {
        if (str_contains($html, 'TM_OFFERS=') || ($hp = stripos($html, '</head>')) === false) {
            return $html;
        }
        $tag = \App\Services\Offers::tag();
        if ($tag === '') {
            return $html;
        }
        $html = substr($html, 0, $hp) . $tag . substr($html, $hp);
        if (!str_contains($html, '/store/js/offers.js') && ($bp = strripos($html, '</body>')) !== false) {
            $html = substr($html, 0, $bp) . '<script src="/store/js/offers.js?v=' . self::OFFERS_V . '" defer></script>' . "\n" . substr($html, $bp);
        }
        return $html;
    }

    /**
     * Tells Varnish what it may keep. Normal pages: kept, but at most Speed::sMaxAge() seconds if a purge ever fails, and tagged so one
     * purge can remove them all. Pages for a visitor with a cart, the admin, errors: never kept.
     */
    private static function cacheHeaders(bool $shared): void
    {
        if ($shared) {
            header('Cache-Control: public, max-age=0, s-maxage=' . Speed::sMaxAge());
            header('X-Cache-Tags: ' . \App\Services\Varnish::TAG);
        } else {
            header('Cache-Control: private, no-cache, must-revalidate');
        }
    }

    /**
     * The new store pages (plain HTML in /store) for the main addresses. Off switch: site setting
     * store.html_pages = off (then the theme answers again). Shopify-style section requests stay with the theme.
     */
    /** A theme snippet drawn on its own for the new HTML pages (cached 2 minutes; '' when the theme or snippet is missing). */
    /**
     * The combo page popup lives inside the theme's layout/theme.liquid (not in a snippet): its block is copied into a
     * snippet file of the built theme (_tm-combo-popup) and rendered like the other popups. '' when the theme has no such block.
     */
    private static function comboPopup(): string
    {
        try {
            $dir = ThemeBuilder::ensure();
            if ($dir === null) {
                return '';
            }
            $src = (string) @file_get_contents($dir . '/layout/theme.liquid');
            $a = strpos($src, 'NAVRATRI COMBO PAGE POPUP');
            $k = $a === false ? false : strpos($src, '(navratri|diwali)', $a);
            $e = $k === false ? false : strpos($src, '</script>', $k);
            if ($a === false || $e === false) {
                return '';
            }
            $a = (int) strrpos(substr($src, 0, $a), '{%-');          // from the comment tag that starts the block
            $block = substr($src, $a, $e + 9 - $a);
            $snip = $dir . '/snippets/_tm-combo-popup.liquid';
            if (!is_file($snip) || (string) file_get_contents($snip) !== $block) {
                @file_put_contents($snip, $block);
                Cache::forget('front.snippet._tm-combo-popup.index');
            }
            return self::themeSnippet('_tm-combo-popup');
        } catch (\Throwable $e) {
            app_log('combo popup: ' . $e->getMessage());
            return '';
        }
    }

    private static function themeSnippet(string $name, string $template = 'index'): string
    {
        try {
            return (string) Cache::remember('front.snippet.' . $name . '.' . $template, 120, static function () use ($name, $template): string {
                $dir = ThemeBuilder::ensure();
                if ($dir === null || !(new ThemeFiles($dir, ThemeBuilder::cacheDir()))->exists('snippets/' . $name . '.liquid')) {
                    return '';
                }
                $origin = rtrim((string) config('app.url', ''), '/');
                if ($origin === '') {
                    $origin = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
                }
                return (new Site($dir, ThemeBuilder::cacheDir()))->snippet($name, $origin, $template, $template === 'collection' ? '/collections/all' : '/');
            });
        } catch (\Throwable $e) {
            app_log('theme snippet ' . $name . ': ' . $e->getMessage());
            return '';
        }
    }

    /** Product / collection designs that stay with the Shopify theme (the shower gel shop uses "originals"); everything else uses /store/*.html. */
    private const THEME_PRODUCT_TEMPLATES = ['originals'];

    private static function htmlStore(string $path, string $method): bool
    {
        if (array_intersect(array_keys($_GET), ['section_id', 'sections', 'view', 'tm_theme'])) {
            return false;
        }
        // Shopify addresses this shop does not have: send visitors to the right place instead of a 404
        if (str_starts_with($path, '/policies/')) {
            redirect('/pages/help_desk#thc-policies', 301);
        }
        if (str_starts_with($path, '/account/')) {
            redirect('/account', 302);          // Shopify's /account/login, /account/orders/... -> the one account page
        }
        if ($path === '/apps/return_prime' || str_starts_with($path, '/apps/return_prime/')) {
            redirect('https://wa.me/919712359275?text=' . rawurlencode('Hi TMPH, I want to exchange / return my order. Order number:'), 302);
        }
        $file = null;
        $check = null;
        if ($path === '/') {
            $file = 'index.html';
        } elseif (preg_match('#^/collections/([a-z0-9][a-z0-9_-]*)$#i', $path, $m)) {
            $file = 'collection.html';
            $check = strtolower($m[1]) === 'all' ? null : ['collections', strtolower($m[1])];
        } elseif (preg_match('#^/(?:collections/[a-z0-9_-]+/)?products/([a-z0-9][a-z0-9_-]*)$#i', $path, $m)) {
            $file = 'product.html';
            $check = ['products', strtolower($m[1])];
        } elseif ($path === '/pages/about_us') {
            $file = 'about.html';
        } elseif ($path === '/pages/help_desk') {
            $file = 'help.html';
        } elseif ($path === '/pages/store') {
            $file = 'store.html';                   // Visit our store (Admin > Online Store > Store page)
        } elseif ($path === '/account') {
            $file = 'account.html';
        } elseif (preg_match('#^/r/[A-Za-z0-9]{8}$#', $path)) {
            $file = 'review.html';                  // personal review link from WhatsApp (the page reads the code)
        } elseif (preg_match('#^/pages/([a-z0-9][a-z0-9_-]*)$#i', $path, $m)) {
            // an offer page made in Admin > Discounts > Offer pages (switched-off ones: preview for logged-in staff only)
            try {
                $offer = \App\Services\OfferPages::find(strtolower($m[1]), self::isAdmin());
            } catch (\Throwable $e) {
                app_log('offer page: ' . $e->getMessage());
                $offer = null;
            }
            if ($offer !== null) {
                $file = 'offer.html';
            }
        }
        if ($file === null || !is_file(PUBLIC_PATH . '/store/' . $file)) {
            return false;
        }
        try {
            if (Database::value("SELECT svalue FROM site_settings WHERE skey = 'store.html_pages'") === 'off') {
                return false;
            }
            // old links saved in the redirects table go first (the normal code below sends the 301)
            if (Database::value('SELECT 1 FROM redirects WHERE from_path = ? LIMIT 1', [$path])) {
                return false;
            }
            $found = true;
            if ($check !== null) {
                $found = $check[0] === 'products'
                    ? (bool) Database::value("SELECT 1 FROM products WHERE handle = ? AND status = 'active' LIMIT 1", [$check[1]])
                    : (bool) Database::value('SELECT 1 FROM collections WHERE handle = ? AND is_published = 1 LIMIT 1', [$check[1]]);
            }
            // a product or collection with its own Shopify design (the shower gels: template "originals") keeps that design:
            // the theme draws it, not the perfume pages
            if ($found && $check !== null) {
                $kind = $check[0] === 'products' ? 'product' : 'collection';
                $sfx = (string) ($kind === 'product'
                    ? Database::value("SELECT template_suffix FROM products WHERE handle = ? AND status = 'active' LIMIT 1", [$check[1]])
                    : Database::value('SELECT template_suffix FROM collections WHERE handle = ? AND is_published = 1 LIMIT 1', [$check[1]]));
                if (in_array($sfx, self::THEME_PRODUCT_TEMPLATES, true) && ($tdir = ThemeBuilder::ensure()) !== null) {
                    $tf = new ThemeFiles($tdir, ThemeBuilder::cacheDir());
                    if ($tf->exists('templates/' . $kind . '.' . $sfx . '.json') || $tf->exists('templates/' . $kind . '.' . $sfx . '.liquid')) {
                        return false;
                    }
                }
            }
            // a collection copied from Shopify with "collections-" in front of its address (e.g. "collections-tm-shower-gel_new"):
            // give it its real address once; the wrong one keeps working (301)
            if (!$found && $check !== null && $check[0] === 'collections' && strlen($check[1]) >= 3) {
                $bad = 'collections-' . $check[1];
                $cid = (int) Database::value('SELECT id FROM collections WHERE handle = ? AND is_published = 1 LIMIT 1', [$bad]);
                if ($cid > 0 && !Database::value('SELECT 1 FROM collections WHERE handle = ? LIMIT 1', [$check[1]])) {
                    Database::transaction(static function () use ($cid, $bad, $check): void {
                        Database::execute('UPDATE collections SET handle = ? WHERE id = ?', [$check[1], $cid]);
                        Database::execute('DELETE FROM redirects WHERE from_path = ?', ['/collections/' . $check[1]]);
                        Database::execute('INSERT INTO redirects (from_path, to_path, code) VALUES (?, ?, 301) ON DUPLICATE KEY UPDATE to_path = VALUES(to_path), code = 301',
                            ['/collections/' . $bad, '/collections/' . $check[1]]);
                    });
                    app_log('collection #' . $cid . ' address fixed: ' . $bad . ' -> ' . $check[1]);
                    $found = true;
                }
            }
        } catch (\Throwable $e) {
            app_log('html store: ' . $e->getMessage());
            return false;
        }
        // a product address from Shopify that is a bit different here (e.g. "the-most-desired-..." is "azz-the-most-desired-..."):
        // send the visitor to that product
        if (!$found && $check !== null && $check[0] === 'products' && strlen($check[1]) >= 8) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $check[1]);
            $to = Database::value("SELECT handle FROM products WHERE status = 'active' AND handle LIKE ? ORDER BY LENGTH(handle), units_sold DESC LIMIT 1", [$like]);
            if ($to) {
                $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
                redirect('/products/' . $to . ($qs !== '' ? '?' . $qs : ''), 301);
            }
        }
        $admin = self::isAdmin();
        $html = PixelFront::inject((string) file_get_contents(PUBLIC_PATH . '/store/' . $file), $admin);   // Meta pixel (not for logged-in staff)
        $html = GaFront::inject($html, $admin, !$found);                    // Google Analytics (a missing product / collection = broken link)
        $html = CartDrawerFront::inject($html);      // the cart designed in Online Store > Cart drawer (when it is switched on)
        if ($file === 'offer.html' && preg_match('#^/pages/(navratri|diwali)[_-](special[_-])?combo$#i', $path)) {
            // the combo (gift box) page: its own popup from the Shopify theme ("Your gift box starts at ...", opens after
            // 15 s, comes back 15 s after closing), with home-popcode for the shared card styles; the home popups stay hidden here
            $nc = self::comboPopup();
            if ($nc !== '' && ($bp = strripos($html, '</body>')) !== false) {
                $hide = '<style>#popup-overlay,#custom-popup1,#tmphSecondaryOverlay,#tmphPill{display:none!important}</style>';
                $html = substr($html, 0, $bp) . self::themeSnippet('home-popcode') . $hide . $nc . "\n" . substr($html, $bp);
            }
        }
        if ($file === 'index.html' || $file === 'collection.html') {
            // the home popups (theme snippet "home-popcode", same as the Shopify home page). Collection pages (owner, 26 Nov):
            // the theme's own collection popups ("collection-popcode"); they need home-popcode's shared helpers, whose
            // home popup switches itself off on collection pages, exactly as in the Shopify theme.liquid.
            $pop = self::themeSnippet('home-popcode') . ($file === 'collection.html' ? self::themeSnippet('collection-popcode', 'collection') : '');
            if ($pop !== '' && ($bp = strripos($html, '</body>')) !== false) {
                $html = substr($html, 0, $bp) . $pop . "\n" . substr($html, $bp);
            }
            $html = Speed::localFiles($html);            // Shopify file addresses (the popups) -> our own copies
        }
        if ($file === 'index.html') {
            $html = BfHero::apply($html);              // Black Friday banner in place of the rocket, 27-30 Nov 2026
            $html = IceHero::apply($html);             // "break the ice" offer banner (staff phones first, see IceHero::MODE)
        }
        if ($file === 'index.html' || $file === 'product.html') {
            $html = BfHero::box($html);                // the gift box card in its Black Friday look, same dates
        }
        if (in_array($file, ['index.html', 'collection.html', 'product.html', 'offer.html'], true)) {
            $html = BfHero::pop($html);                // Black Friday words in the popups and WhatsApp messages (until BfHero::WORDS_TO)
        }
        if ($file === 'offer.html') {
            $html = BfHero::wall($html);               // bundle pages: Black Friday perfume wall, same dates
        }
        // popup timing chosen in Admin > Online Store > Popup timing (empty = the theme's own numbers)
        $popPage = ['index.html' => 'home', 'product.html' => 'product', 'collection.html' => 'collection'][$file] ?? (isset($nc) ? 'combo' : null);
        if ($popPage !== null) {
            $html = \App\Services\PopTimes::apply($html, $popPage);
        }
        $ot = \App\Services\Offers::tag() . \App\Services\StoreFacts::tag();   // offer cards + facts & WhatsApp numbers for the page
        $ot .= \App\Services\StaffView::HEAD;           // sales team phones (staff link): no popups
        $ot .= Winter::tag();                          // light winter look (staff phones first, see Winter::MODE)
        $ot .= Christmas::tag();                       // Christmas look on top of winter (staff phones first, see Christmas::MODE)
        if ($file === 'store.html') {
            $ot .= \App\Services\StorePage::tag();    // video, map, photos, address and hours of the store page
        }
        if (stripos($html, 'rel="icon"') === false) {
            $ot .= \App\Services\Favicon::tags();                     // the shop icon in the browser tab and on the phone home screen
        }
        $op = stripos($html, '<link rel="stylesheet"');
        if ($ot !== '' && $op !== false) {
            $html = substr($html, 0, $op) . $ot . "\n" . substr($html, $op);
        }
        if (!$admin) {                              // shop analytics (Admin > Analytics); staff visits are not counted
            $pt = ['index.html' => 'home', 'collection.html' => 'collection', 'product.html' => 'product', 'offer.html' => 'offer',
                'about.html' => 'about', 'help.html' => 'help', 'account.html' => 'account', 'review.html' => 'review'][$file] ?? 'other';
            $html = preg_replace('#</body>#i', '<script src="/store/js/track.js?v=' . self::TRACK_V . '" data-p="' . $pt . '" defer></script>' . "\n</body>", $html, 1) ?? $html;
        }
        if ($file === 'offer.html' && isset($offer)) {
            $html = self::offerInline($html, $offer);
        }
        if ($file === 'product.html' && $found && $check !== null) {
            $html = self::productInline($html, $check[1]);
        } elseif ($file === 'collection.html' && $found && Cache::queryKey((string) ($_SERVER['QUERY_STRING'] ?? ''))['_q'] === '') {   // plain address, or only ad / Instagram tracking bits (?utm_source=...)
            $html = self::collectionInline($html, $check !== null ? $check[1] : 'all');
        }
        // for Google and link previews: real title + description, main address, share picture, product price / stock / stars
        $html = Seo::head($html, $file, $check !== null ? $check[1] : ($file === 'collection.html' ? 'all' : ''), $found && !(isset($offer) && !$offer['on']), $path);
        if (!$found && !$admin) {
            \App\Services\Analytics::notFound($path);                // Admin > Analytics > Broken links
        }
        http_response_code($found ? 200 : 404);     // a missing product / collection: the page shows a message, search engines get 404
        header('Content-Type: text/html; charset=utf-8');
        header('X-Store: html');
        self::cacheHeaders($found && !$admin && !(isset($offer) && !$offer['on']));
        if ($method !== 'HEAD') {
            echo $html;
        }
        return true;
    }

    /**
     * Speed: the product page gets its product data and its first photo inside the page, so the phone does not have to
     * load the page script, ask the server again and only then start the photo. Same data as /store/api.php?a=product.
     */
    private static function productInline(string $html, string $handle): string
    {
        try {
            require_once PUBLIC_PATH . '/store/lib.php';
            $p = Cache::remember('store.prod2.' . $handle, 120, static fn(): array => store_product($handle));
        } catch (\Throwable $e) {
            app_log('product inline: ' . $e->getMessage());
            return $html;
        }
        if (!is_array($p) || isset($p['error']) || empty($p['variants'])) {
            return $html;
        }
        $json = json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if ($json === false) {
            return $html;
        }
        $head = '<script>window.__TM_PRODUCT=' . $json . ';</script>';
        $src = (string) ($p['images'][0]['src'] ?? '');
        if ($src !== '' && $src[0] === '/' && !str_starts_with($src, '//')) {
            $e = htmlspecialchars($src, ENT_QUOTES);
            $head = '<link rel="preload" as="image" href="' . $e . '" fetchpriority="high">' . $head;
            // the first big photo: the real one instead of the sample photo of the page file
            // data-real: the page may show this photo before the page scripts are ready (product.css, speed: 2 Dec 2026)
            $html = (string) preg_replace_callback('#<img\b[^>]*\bclass="product-media__image"[^>]*\bdata-b="img"[^>]*>#', static function (array $m) use ($e): string {
                return (string) preg_replace(['#\bsrc="[^"]*"#', '#\bdata_max_resolution="[^"]*"#', '#^<img\b#'], ['src="' . $e . '"', '', '<img data-real="1"'], $m[0]);
            }, $html, 1);
            // the thumbnail pattern held a 90 KB sample photo that every product page downloaded: the real small photo instead
            $th = (string) ($p['images'][0]['thumb'] ?? '');
            $th = $th !== '' && $th[0] === '/' ? htmlspecialchars($th, ENT_QUOTES) : $e;
            $html = (string) preg_replace_callback('#(<button\b[^>]*\bdata-tpl="thumb"[^>]*>\s*<img\b[^>]*?\bsrc=")[^"]*(")#', static fn(array $m): string => $m[1] . $th . $m[2], $html, 1);
        }
        $pos = stripos($html, '<link rel="stylesheet"');
        return $pos === false ? $html : substr($html, 0, $pos) . $head . "\n" . substr($html, $pos);
    }

    /**
     * Speed: a collection page (plain address, no filters) gets its first 24 perfumes and the menu circles inside
     * the page, and the first photos start loading at once. Same data and the same saved copy as /store/api.php.
     */
    private static function collectionInline(string $html, string $handle): string
    {
        try {
            require_once PUBLIC_PATH . '/store/lib.php';
            $raw = 'a=collection&handle=' . $handle . '&page=1';     // exactly what the page script asks for
            $c = Cache::remember('store.col.' . md5($raw), 120, static fn(): array => store_collection($handle, $raw));
            unset($_GET['tm_full_filters']);
            $circles = \App\Services\MenuCircles::forShop();
        } catch (\Throwable $e) {
            app_log('collection inline: ' . $e->getMessage());
            return $html;
        }
        if (!is_array($c) || isset($c['error']) || !isset($c['products'])) {
            return $html;
        }
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $json = json_encode(['handle' => $handle, 'data' => $c], $flags);
        $cj = json_encode(array_values((array) $circles), $flags);
        if ($json === false || $cj === false) {
            return $html;
        }
        $head = '<script>window.__TM_COLL=' . $json . ';window.__TM_CIRCLES=' . $cj . ';</script>';
        // the first row of photos starts loading with the page: 2 on a phone, up to 5 on a computer
        $pre = '';
        foreach (array_slice($c['products'], 0, 5) as $i => $p) {
            $src = (string) ($p['imgs'][0] ?? '');
            if ($src !== '' && $src[0] === '/' && !str_starts_with($src, '//')) {
                $pre .= '<link rel="preload" as="image" href="' . htmlspecialchars($src, ENT_QUOTES) . '" fetchpriority="high"' . ($i >= 2 ? ' media="(min-width: 750px)"' : '') . '>';
            }
        }
        $pos = stripos($html, '<link rel="stylesheet"');
        return $pos === false ? $html : substr($html, 0, $pos) . $pre . $head . "\n" . substr($html, $pos);
    }

    /** An offer page: the owner's top part (HTML + CSS), the box sizes and the perfumes (window.NVC_*), the title. */
    private static function offerInline(string $html, array $offer): string
    {
        $data = \App\Core\Cache::remember('offerpage.v2.' . $offer['handle'] . '.' . md5(json_encode([$offer['tiers'], $offer['collection_id'], $offer['stories'], $offer['stories_source'] ?? 'menu', ($offer['stories_source'] ?? 'menu') === 'own' ? null : \App\Services\MenuCircles::all()])), 120,
            static fn(): array => \App\Services\OfferPages::pageData($offer));
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $head = '<script>window.NVC_TIERS=' . json_encode($data['tiers'], $flags) . ';window.NVC_STORIES=' . json_encode($data['stories'], $flags) . ';window.NVC_TOP={auto:true,gap:0};</script>';
        if (trim($offer['custom_css']) !== '') {         // the owner's style comes last, so it wins over the page's own style
            $html = (string) preg_replace('#</head>#i', '<style>' . str_ireplace('</style', '', $offer['custom_css']) . '</style></head>', $html, 1);
        }
        if (!$offer['on']) {
            $html = preg_replace('#<body([^>]*)>#i', '<body$1><div style="background:#b42318;color:#fff;text-align:center;font:600 13px system-ui;padding:6px">Preview: this offer page is switched off. Customers cannot see it.</div>', $html, 1) ?? $html;
        }
        $html = str_replace('<!--TM-OFFER-HERO-->', $offer['hero_html'], $html);
        $html = preg_replace('#<title>[^<]*</title>#', '<title>' . htmlspecialchars($offer['title'], ENT_QUOTES) . ' | TMPerfumehouse</title>', $html, 1) ?? $html;
        $pos = stripos($html, '<link rel="stylesheet"');
        return $pos === false ? $html : substr($html, 0, $pos) . $head . "\n" . substr($html, $pos);
    }

    private static function plain(int $code, string $msg): never
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        echo $msg;
        exit;
    }

    /** Logged-in admins always see fresh pages (never the saved copy). */
    /** The sales team "no popups" snippet at the top of a theme page's <head>. */
    private static function staffHead(string $html): string
    {
        $p = stripos($html, '<head');
        $e = $p === false ? false : strpos($html, '>', $p);
        return $e === false || str_contains($html, 'tm_staff=[a-z0-9]+') ? $html : substr($html, 0, $e + 1) . \App\Services\StaffView::HEAD . substr($html, $e + 1);
    }

    public static function isAdmin(): bool
    {
        if (empty($_COOKIE['tm_sess'])) {
            return false;
        }
        \App\Core\Auth::start();
        return \App\Core\Auth::check();
    }
}