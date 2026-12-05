<?php
/**
 * Site: one storefront request. Finds the page (template) for a URL, fills the values the theme reads
 * (shop, settings, request, routes, cart, menus ...), renders the template's sections and puts them inside layout/theme.liquid.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Database;

final class Site
{
    public Runtime $R;
    private ThemeFiles $files;
    private string $path = '/';
    private array $query = [];
    private string $origin = '';
    private int $status = 200;
    private array $shop = [];
    private string $assetVersion = '1';

    public function __construct(private string $themeRoot, private string $cacheDir, private array $opt = [])
    {
        $this->files = new ThemeFiles($themeRoot, $cacheDir);
    }

    /** The request path re-encoded (%22, %3C ...) so it can never break out of an HTML attribute or tag. */
    private string $urlPath = '/';

    public static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    // ------------------------------------------------------------------ entry

    /** @return array{status:int,headers:array<string,string>,body:string} */
    /**
     * One theme snippet on its own (e.g. 'home-popcode' for the new HTML home page), rendered as on the home page,
     * so the popups edited in the theme editor show on the new pages too.
     */
    public function snippet(string $name, string $origin, string $template = 'index', string $path = '/'): string
    {
        $this->path = $path;
        $this->query = [];
        $this->origin = rtrim($origin, '/');
        Data::$currentPath = $path;
        $this->urlPath = self::encodePath($path);
        $this->R = $R = new Runtime($this->files);
        $this->boot($R);
        $tpl = new Template($template);          // 'collection' for the collection popups (their Liquid may check template.name)
        $R->templateName = $template;
        $R->G['template'] = $tpl;
        return LocalLinks::apply($R->run('snippets/' . $name . '.liquid', []));
    }

    public function respond(string $method, string $uri, string $origin): array
    {
        $parts = parse_url($uri) ?: [];
        $this->path = rawurldecode((string) ($parts['path'] ?? '/'));
        if ($this->path !== '/' && str_ends_with($this->path, '/')) {
            $this->path = rtrim($this->path, '/');
        }
        parse_str((string) ($parts['query'] ?? ''), $this->query);
        $this->origin = rtrim($origin, '/');
        Data::$currentPath = $this->path;
        $this->urlPath = self::encodePath($this->path);   // the same path, safe to print into pages and links

        $this->R = $R = new Runtime($this->files);
        $this->boot($R);

        [$tpl, $page, $status] = $this->route($R);
        $this->status = $status;
        $R->templateName = $tpl->name;
        $R->G['template'] = $tpl;
        foreach ($page as $k => $v) {
            $R->G[$k] = $v;
        }

        $content = $this->renderTemplate($R, $tpl);
        $R->G['content_for_layout'] = $content;
        $R->G['content_for_header'] = $this->headerHtml($R);

        $layout = $R->layout ?? 'theme';
        if ($layout === 'none') {
            $html = $content;
        } else {
            $html = $R->run('layout/' . $layout . '.liquid', []);
            // the page's own stylesheet and script, known only now that everything has been rendered
            $a = (new ThemeAssets($this->files, $this->cacheDir))->pageAssets(array_keys($R->ran));
            $html = str_replace(
                ['__TM_PAGE_CSS__', '__TM_PAGE_JS__'],
                [$a['css'] !== '' ? '/cdn/compiled_assets/' . $a['css'] : '/cdn/compiled_assets/styles.css?v=' . $this->assetVersion, $a['js'] !== '' ? '/cdn/compiled_assets/' . $a['js'] : '/cdn/compiled_assets/scripts.js?v=' . $this->assetVersion],
                $html
            );
        }
        // Section Rendering API: ?section_id=ID returns only that section; ?sections=a,b returns JSON
        $sid = (string) ($this->query['section_id'] ?? '');
        $many = (string) ($this->query['sections'] ?? '');
        if ($sid !== '' && isset($R->sectionsOut[$sid])) {
            $html = $R->sectionsOut[$sid];
        } elseif ($many !== '') {
            $out = [];
            foreach (array_filter(array_map('trim', explode(',', $many))) as $id) {
                if (isset($R->sectionsOut[$id])) {
                    $out[$id] = LocalLinks::apply($R->sectionsOut[$id]);
                }
            }
            return [
                'status' => $this->status,
                'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
                'body' => json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ];
        }
        return [
            'status' => $this->status,
            'headers' => ['Content-Type' => 'text/html; charset=utf-8'],
            'body' => LocalLinks::apply($html),
        ];
    }

    /** @return array{0:string,1:string}|null file and mime type when the URL is a theme asset */
    public function asset(string $uri): ?array
    {
        return (new ThemeAssets($this->files, $this->cacheDir))->find(parse_url($uri, PHP_URL_PATH) ?: '');
    }

    // ------------------------------------------------------------------ routing

    /** @return array{0:Template,1:array,2:int} template, page-level values, status */
    private function route(Runtime $R): array
    {
        $p = $this->path;
        $base = ['page_type' => 'index', 'handle' => null];
        $vals = ['page_title' => '', 'page_description' => '', 'canonical_url' => $this->origin . $this->urlPath];

        if ($p === '/') {
            $R->G['request']['page_type'] = 'index';
            $vals['page_title'] = $this->shop['name'];
            return [new Template('index'), $vals, 200];
        }
        if (preg_match('#^/products/([^/]+)$#', $p, $m)) {
            $prod = Data::productByHandle($m[1]);
            if ($prod) {
                $this->pageType($R, 'product');
                $vals += ['product' => $prod, 'current_variant' => $prod['selected_variant'], 'handle' => $m[1]];
                $vals['page_title'] = ($prod['seo']['title'] ?? '') ?: $prod['title'];
                $vals['page_description'] = ($prod['seo']['description'] ?? '') ?: trim(strip_tags((string) $prod['description']));
                $vals['canonical_url'] = $this->origin . '/products/' . rawurlencode($m[1]);
                return [new Template('product', $this->suffix($prod['template_suffix'], 'product')), $vals, 200];
            }
        }
        if (preg_match('#^/collections/([^/]+)$#', $p, $m)) {
            $col = Data::collectionByHandle($m[1]);
            if ($col) {
                $this->pageType($R, 'collection');
                $vals['collection'] = $col;
                $vals['handle'] = $m[1];
                $vals['current_tags'] = null;
                $vals['page_title'] = ($col['seo']['title'] ?? '') ?: $col['title'];
                $vals['page_description'] = ($col['seo']['description'] ?? '') ?: trim(strip_tags((string) $col['description']));
                $vals['canonical_url'] = $this->origin . '/collections/' . rawurlencode($m[1]);
                return [new Template('collection', $this->suffix($col['template_suffix'], 'collection')), $vals, 200];
            }
        }
        if ($p === '/collections') {
            $this->pageType($R, 'list-collections');
            $vals['page_title'] = 'Collections';
            return [new Template('list-collections'), $vals, 200];
        }
        if (preg_match('#^/pages/([^/]+)$#', $p, $m)) {
            $pg = Data::pageByHandle($m[1]);
            if (!$pg && \App\Services\ContentImporter::ensurePages()) {
                $pg = Data::pageByHandle($m[1]);
            }
            if ($pg) {
                $this->pageType($R, 'page');
                $vals['page'] = $pg;
                $vals['handle'] = $m[1];
                $vals['page_title'] = $pg['title'];
                $vals['page_description'] = trim(strip_tags((string) $pg['content']));
                return [new Template('page', $this->suffix($pg['template_suffix'], 'page')), $vals, 200];
            }
        }
        if ($p === '/cart') {
            $this->pageType($R, 'cart');
            $vals['page_title'] = 'Your Shopping Cart';
            return [new Template('cart'), $vals, 200];
        }
        if ($p === '/search') {
            $this->pageType($R, 'search');
            $q = is_string($this->query['q'] ?? null) ? trim($this->query['q']) : '';
            $vals['search'] = Data::search($q);              // the results for ?q= (the theme's search page lists search.results)
            $vals['page_title'] = $q !== '' ? 'Search: ' . $q : 'Search';
            return [new Template('search'), $vals, 200];
        }
        $this->pageType($R, '404');
        $vals['page_title'] = '404 Not Found';
        return [new Template('404'), $vals, 404];
    }

    private function pageType(Runtime $R, string $t): void
    {
        $r = $R->G['request'];
        $r['page_type'] = $t;
        $R->G['request'] = $r;
    }

    /** only use a template suffix when that template file exists */
    private function suffix(?string $suffix, string $name): ?string
    {
        if ($suffix === null || $suffix === '') {
            return null;
        }
        foreach (['json', 'liquid'] as $ext) {
            if ($this->files->exists('templates/' . $name . '.' . $suffix . '.' . $ext)) {
                return $suffix;
            }
        }
        return null;
    }

    private function renderTemplate(Runtime $R, Template $tpl): string
    {
        $name = (string) $tpl;
        if ($this->files->exists('templates/' . $name . '.json')) {
            $R->templateName = $name;
            return $R->templateSections($name);
        }
        if ($this->files->exists('templates/' . $name . '.liquid')) {
            return $R->run('templates/' . $name . '.liquid', []);
        }
        return '';
    }

    // ------------------------------------------------------------------ globals

    private function shopInfo(): array
    {
        $s = [
            'name' => 'TMPerfumehouse',
            'email' => 'support@tmperfumehouse.com',
            'domain' => 'tmperfumehouse.com',
            'description' => 'TM Perfume House - premium perfumes, attars and body care',
            'currency' => 'INR',
        ];
        try {
            foreach (Database::all("SELECT skey, svalue FROM site_settings WHERE skey LIKE 'shop.%'") as $r) {
                $s[substr((string) $r['skey'], 5)] = (string) $r['svalue'];
            }
        } catch (\Throwable) {
        }
        return $s;
    }

    private function boot(Runtime $R): void
    {
        $this->shop = $s = $this->shopInfo();
        $origin = $this->origin;
        $themeRoot = $this->themeRoot;

        // the numbers Shopify put in section ids on the live site (only cosmetic, but identical this way)
        $R->ids = ['template' => ['index' => 26649895534898], 'group' => ['header-group' => 26649895928114, 'footer-group' => 26649895960882]];

        $ver = $this->opt['asset_version'] ?? (new ThemeAssets($this->files, $this->cacheDir))->version();
        $this->assetVersion = $ver;
        // Shopify writes file addresses without the http(s): part, with the shop's own host
        $host = (string) (parse_url($origin, PHP_URL_HOST) ?: '');
        if ($host !== '' && ($port = parse_url($origin, PHP_URL_PORT))) {
            $host .= ':' . $port;
        }
        $abs = fn(string $p): string => ($host !== '' ? '//' . $host : '') . $p;
        $R->env = [
            'asset_url' => fn(string $n) => $abs('/cdn/assets/' . $n . '?v=' . $ver),
            'file_url' => fn(string $n) => $abs('/cdn/shop/files/' . $n),
            'font_base' => '/cdn/fonts/',
            'money_format' => 'Rs. {{amount}}',
            'money_with_currency_format' => 'Rs. {{amount}} INR',
            'path' => $this->urlPath,
            'image_url' => function (string $src, array $o = []) use ($abs): string {
                if (str_starts_with($src, 'https://') || str_starts_with($src, 'http://')) {
                    $src = substr($src, strpos($src, '//'));
                } elseif (str_starts_with($src, '/') && !str_starts_with($src, '//')) {
                    $local = true;
                }
                // pictures we keep ourselves are resized by /cdn/img
                if (str_starts_with($src, '/uploads/') && !str_starts_with($src, '/uploads/theme/')) {
                    $src = '/cdn/img/' . substr($src, 9);
                }
                $q = [];
                foreach (['width', 'height', 'crop', 'format'] as $k) {
                    if (isset($o[$k]) && $o[$k] !== '' && $o[$k] !== null) {
                        $q[$k] = $o[$k];
                    }
                }
                if (!empty($local) || str_starts_with($src, '/cdn/')) {
                    $src = $abs($src);
                }
                if (!$q) {
                    return $src;
                }
                return $src . (str_contains($src, '?') ? '&' : '?') . http_build_query($q);
            },
            'filters' => [],
        ];

        $R->data = [
            'image' => fn(string $ref) => Data::shopFile($ref),
            'file' => fn(string $ref) => Data::shopFile($ref),
            'product' => fn(string $h) => Data::productByHandle($h),
            'collection' => fn(string $h) => Data::collectionByHandle($h),
            'page' => fn(string $h) => Data::pageByHandle($h),
            'linklist' => fn(string $h) => Data::linklist($h),
            'blog' => fn(string $h) => null,
            'article' => fn(string $h) => null,
        ];

        // settings: schema defaults + the saved values
        $schema = $this->files->json('config/settings_schema.json') ?? [];
        $flat = [];
        foreach ($schema as $grp) {
            foreach ($grp['settings'] ?? [] as $st) {
                if (isset($st['id'])) {
                    $flat[] = $st;
                }
            }
        }
        $data = $this->files->json('config/settings_data.json') ?? [];
        $current = $data['current'] ?? [];
        if (is_string($current)) {
            $current = [];
        }

        foreach ($flat as $st) {
            if (($st['type'] ?? '') === 'color_scheme_group') {
                $R->schemes = $R->convert('color_scheme_group', $current[$st['id']] ?? [], $st);
            }
        }

        $country = [
            'iso_code' => 'IN', 'name' => 'India', 'unit_system' => 'metric', 'market' => ['handle' => 'in', 'id' => 1],
            'currency' => ['iso_code' => 'INR', 'name' => 'Indian Rupee', 'symbol' => '₹'],
            'popular?' => false,
        ];
        $language = ['iso_code' => 'en', 'name' => 'English', 'endonym_name' => 'English', 'root_url' => '/', 'primary' => true];

        $R->G = [
            '__theme_data' => $current,
            'settings' => fn() => $R->settings($flat, $current),
            'shop' => [
                'name' => $s['name'], 'email' => $s['email'], 'domain' => $s['domain'], 'description' => $s['description'],
                'url' => $origin, 'secure_url' => $origin, 'permanent_domain' => $s['domain'], 'currency' => $s['currency'],
                'money_format' => 'Rs. {{amount}}', 'money_with_currency_format' => 'Rs. {{amount}} INR',
                'customer_accounts_enabled' => true, 'customer_accounts_optional' => false, 'taxes_included' => true,
                'products_count' => fn() => (int) Database::value("SELECT COUNT(*) FROM products WHERE status = 'active'"),
                'enabled_payment_types' => [], 'policies' => [], 'id' => 1, 'password_message' => '',
                'shipping_policy' => ['url' => '/policies/shipping-policy', 'body' => ''],
                'refund_policy' => ['url' => '/policies/refund-policy', 'body' => ''],
                'privacy_policy' => ['url' => '/policies/privacy-policy', 'body' => ''],
                'terms_of_service' => ['url' => '/policies/terms-of-service', 'body' => ''],
                'features' => ['follow_on_shop?' => false],
                'metafields' => new Keyed(fn(string $ns) => new Keyed(fn(string $k) => Data::shopMetafield($ns, $k))),
            ],
            'request' => [
                'design_mode' => false, 'visual_preview_mode' => false, 'page_type' => 'index', 'origin' => $origin,
                'host' => parse_url($origin, PHP_URL_HOST) ?: '', 'path' => $this->urlPath,
                'locale' => ['iso_code' => 'en', 'name' => 'English', 'endonym_name' => 'English', 'root_url' => '/', 'primary' => true],
            ],
            'routes' => [
                'root_url' => '/', 'account_url' => '/account', 'account_login_url' => '/account/login', 'account_logout_url' => '/account/logout',
                'account_register_url' => '/account/register', 'account_addresses_url' => '/account/addresses', 'collections_url' => '/collections',
                'all_products_collection_url' => '/collections/all', 'search_url' => '/search', 'predictive_search_url' => '/search/suggest',
                'cart_url' => '/cart', 'cart_add_url' => '/cart/add', 'cart_change_url' => '/cart/change', 'cart_clear_url' => '/cart/clear',
                'cart_update_url' => '/cart/update', 'product_recommendations_url' => '/recommendations/products',
            ],
            'localization' => [
                'country' => $country, 'language' => $language, 'available_countries' => [$country], 'available_languages' => [$language],
                'available_currencies' => [$country['currency']], 'popular_countries' => [], 'market' => $country['market'],
            ],
            'country' => $country,
            'cart' => Cart::liquid(),
            'customer' => null,
            'linklists' => new Keyed(fn(string $h) => Data::linklist($h)),
            'collections' => new Keyed(fn(string $h) => Data::collectionByHandle($h), ['size' => fn() => (int) Database::value('SELECT COUNT(*) FROM collections WHERE is_published = 1')]),
            'all_products' => new Keyed(fn(string $h) => Data::productByHandle($h)),
            'pages' => new Keyed(fn(string $h) => Data::pageByHandle($h)),
            'blogs' => new Keyed(fn(string $h) => null),
            'all_products' => new Keyed(fn(string $h) => Data::productByHandle($h)),
            'images' => new Keyed(fn(string $h) => Data::shopFile('shopify://shop_images/' . $h)),
            'theme' => ['id' => 1, 'name' => 'TM Perfume House', 'role' => 'main'],
            'current_page' => max(1, (int) ($this->query['page'] ?? 1)),
            'current_tags' => null,
            'handle' => null,
            'page_title' => '',
            'page_description' => '',
            'canonical_url' => $origin . $this->urlPath,
            'page_image' => null,
            'powered_by_link' => '',
            'template' => new Template('index'),
            'content_for_layout' => '',
            'content_for_header' => '',
        ];
    }

    /** What Shopify adds to <head> (content_for_header): the Shopify.* object the theme scripts read. */
    private function headerHtml(Runtime $R): string
    {
        $s = $this->shop;
        $js = [
            'shop' => $s['domain'],
            'locale' => 'en',
            'currency' => ['active' => 'INR', 'rate' => '1.0'],
            'country' => 'IN',
            'theme' => ['name' => 'TM Perfume House', 'id' => 1, 'schema_name' => 'Horizon', 'role' => 'main'],
            'cdnHost' => parse_url($this->origin, PHP_URL_HOST) . '/cdn',
            'routes' => ['root' => '/'],
        ];
        $out = '<script>window.Shopify = ' . json_encode($js, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
        $out .= '<link href="__TM_PAGE_CSS__" rel="stylesheet" type="text/css" media="all">';
        $out .= '<script src="__TM_PAGE_JS__" defer="defer"></script>';
        $out .= '<link rel="canonical" href="' . htmlspecialchars((string) $R->G['canonical_url'], ENT_QUOTES) . '">';
        return $out;
    }
}