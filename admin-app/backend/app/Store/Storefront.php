<?php
/**
 * Storefront: answers every public page of the website.
 *
 *   /                      -> templates/index.liquid
 *   /collections/{handle}  -> templates/collection.liquid
 *   /products/{handle}     -> templates/product.liquid
 *   /pages/{handle}        -> templates/page.liquid
 *   /cart  /search         -> templates/cart.liquid, templates/search.liquid
 *   /theme-assets/{file}   -> assets/{file} from the live theme (css, js, svg)
 *
 * The template files live in the database (Online Store > Themes). Pages are cached on disk and rebuilt when you save
 * numbers in Store Controls or change a product.
 */

declare(strict_types=1);

namespace App\Store;

use App\Core\Cache;
use App\Core\Database;
use App\Liquid\Liquid;
use App\Liquid\SafeString;
use App\Services\ThemeSeeder;

final class Storefront
{
    private int $themeId = 0;
    /** @var array<string,?string> */
    private array $files = [];

    public static function run(): void
    {
        (new self())->handle();
    }

    private function handle(): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $path = rawurldecode($path);
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        if (strlen($path) > 300 || preg_match('/[\x00-\x1f]/', $path)) {
            $this->fail(404);
        }
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            header('Allow: GET, HEAD');
            $this->fail(405);
        }

        $this->themeId = ThemeSeeder::liveThemeId();

        if (str_starts_with($path, '/theme-assets/')) {
            $this->asset(substr($path, 14));
            return;
        }

        // old links keep working: 301 from the redirects table
        $red = Database::one('SELECT to_path, code FROM redirects WHERE from_path = ? LIMIT 1', [$path]);
        // a product / collection that exists (again) wins over an old redirect made while it was missing
        if ($red && preg_match('#^/(products|collections)/([^/]+)$#', $path, $own)) {
            $live = $own[1] === 'products'
                ? Database::value("SELECT 1 FROM products WHERE handle = ? AND status = 'active' LIMIT 1", [rawurldecode($own[2])])
                : Database::value('SELECT 1 FROM collections WHERE handle = ? AND is_published = 1 LIMIT 1', [rawurldecode($own[2])]);
            if ($live) {
                $red = null;
            }
        }
        if ($red && $red['to_path'] !== '' && $red['to_path'][0] === '/' && !str_starts_with($red['to_path'], '//')) {
            redirect($red['to_path'] . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? (str_contains($red['to_path'], '?') ? '&' : '?') . $_SERVER['QUERY_STRING'] : ''), in_array((int) $red['code'], [301, 302], true) ? (int) $red['code'] : 301);
        }

        $query = $_GET;
        $ttl = (int) config('cache.pages.ttl', 600);
        $cacheable = $ttl > 0 && !self::isAdmin();
        if ($cacheable && ($hit = Cache::getPage($path, $query)) !== null) {
            header('X-Cache: HIT');
            header('Content-Type: text/html; charset=utf-8');
            echo $hit;
            return;
        }

        [$status, $html] = $this->page($path, $query);
        if ($status === 200 && $cacheable && !Cache::pageSkipped()) {
            Cache::putPage($path, $query, $html, $ttl);
        }
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('X-Cache: MISS');
        echo $html;
    }

    // ------------------------------------------------------------------ pages

    /** @return array{0:int,1:string} */
    private function page(string $path, array $query): array
    {
        $vars = StoreData::globals();
        $template = 'index';
        $title = (string) config('app.name', 'TM Perfume House');
        $desc = '';
        $status = 200;

        if ($path === '/') {
            $title = (string) ($vars['facts']['site_title'] ?? $title);
        } elseif (preg_match('#^/collections/([A-Za-z0-9._\-]+)$#', $path, $m)) {
            $c = StoreData::collectionByHandle($m[1]);
            if ($c === null) {
                return $this->notFound($vars);
            }
            $template = 'collection';
            $per = 24;
            $total = (int) Database::value("SELECT COUNT(*) FROM collection_products cp JOIN products p ON p.id = cp.product_id WHERE cp.collection_id = ? AND p.status = 'active'", [$c['id']]);
            $pages = max(1, (int) ceil($total / $per));
            $pg = min($pages, max(1, (int) ($query['page'] ?? 1)));
            $c['products'] = array_map([StoreData::class, 'product'], Database::all(
                "SELECT p.* FROM collection_products cp JOIN products p ON p.id = cp.product_id WHERE cp.collection_id = ? AND p.status = 'active' ORDER BY cp.position, p.id LIMIT {$per} OFFSET " . (($pg - 1) * $per),
                [$c['id']]
            ));
            $vars['collection'] = $c;
            $vars['paginate'] = ['current_page' => $pg, 'pages' => $pages, 'items' => $total,
                'previous' => $pg > 1 ? $path . ($pg > 2 ? '?page=' . ($pg - 1) : '') : null,
                'next' => $pg < $pages ? $path . '?page=' . ($pg + 1) : null];
            $title = $c['title'] . ($pg > 1 ? ' - page ' . $pg : '');
            $desc = trim(strip_tags((string) $c['description']));
        } elseif ($path === '/collections') {
            $template = 'list-collections';
            $vars['all_collections'] = static fn() => array_map([StoreData::class, 'collection'], Database::all('SELECT * FROM collections WHERE is_published = 1 ORDER BY title LIMIT 500'));
            $title = 'Collections';
        } elseif (preg_match('#^/products/([A-Za-z0-9._\-]+)$#', $path, $m)) {
            $p = StoreData::productByHandle($m[1]);
            if ($p === null) {
                return $this->notFound($vars);
            }
            $template = 'product';
            $vars['product'] = $p;
            $title = $p['title'];
        } elseif (preg_match('#^/pages/([A-Za-z0-9._\-]+)$#', $path, $m)) {
            $r = Database::one('SELECT * FROM pages WHERE handle = ? AND is_published = 1', [$m[1]]);
            if (!$r) {
                return $this->notFound($vars);
            }
            $template = 'page';
            $vars['page'] = ['title' => $r['title'], 'handle' => $r['handle'], 'content' => new SafeString(\App\Core\Html::clean((string) $r['body_html']))];
            $title = (string) ($r['seo_title'] ?: $r['title']);
            $desc = (string) $r['seo_description'];
        } elseif ($path === '/cart') {
            $template = 'cart';
            $title = 'Your cart';
            Cache::skipPage();
        } elseif ($path === '/search') {
            $template = 'search';
            $q = trim((string) ($query['q'] ?? ''));
            $vars['search'] = ['terms' => $q, 'performed' => $q !== '', 'results' => $q === '' ? [] : static fn() => self::search($q)];
            $title = $q === '' ? 'Search' : 'Search: ' . $q;
        } else {
            return $this->notFound($vars);
        }

        $vars += [
            'template'         => $template,
            'page_title'       => $title,
            'page_description' => $desc,
            'canonical_url'    => rtrim((string) config('app.url', ''), '/') . ($path === '/' ? '/' : $path),
            'request'          => ['path' => $path, 'host' => (string) ($_SERVER['HTTP_HOST'] ?? ''), 'page_type' => $template, 'design_mode' => false],
        ];
        return [$status, $this->compose($template, $vars)];
    }

    private function notFound(array $vars): array
    {
        $vars += ['template' => '404', 'page_title' => 'Page not found', 'page_description' => '', 'canonical_url' => '', 'request' => ['path' => '', 'page_type' => '404']];
        Cache::skipPage();
        return [404, $this->compose('404', $vars)];
    }

    private static function search(string $q): array
    {
        $q = mb_substr($q, 0, 80);
        $rows = Database::all(
            "SELECT * FROM products WHERE status = 'active' AND MATCH(title, search_text) AGAINST (? IN NATURAL LANGUAGE MODE) LIMIT 48",
            [$q]
        );
        if (!$rows) {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $rows = Database::all("SELECT * FROM products WHERE status = 'active' AND title LIKE ? LIMIT 48", [$like]);
        }
        return array_map([StoreData::class, 'product'], $rows);
    }

    /** Build the template, then put it into the layout. */
    private function compose(string $template, array $vars): string
    {
        $l = new Liquid(fn(string $p) => $this->file($p));
        $l->env['asset_url'] = fn(string $f) => $this->assetUrl($f);
        $l->globals = ['shop' => $vars['shop'], 'facts' => $vars['facts'], 'collections' => $vars['collections'], 'all_products' => $vars['all_products'],
            'linklists' => $vars['linklists'], 'settings' => $vars['settings'], 'request' => $vars['request'] ?? [], 'template' => $template];
        $src = $this->file('templates/' . $template . '.liquid');
        if ($src === null) {
            $src = $this->file('templates/page.liquid') ?? '';
        }
        $body = $l->render($src, $vars);
        $layout = $this->file('layout/theme.liquid');
        if ($layout === null) {
            return $body;
        }
        $vars['content_for_layout'] = new SafeString($body);
        $html = $l->render($layout, $vars);
        if (config('app.debug', false) && $l->errors) {
            $html .= "\n<!-- Template problems: " . str_replace('--', '- -', implode(' | ', array_slice($l->errors, 0, 20))) . ' -->';
        }
        return $html;
    }

    // ------------------------------------------------------------------ theme files

    private function file(string $path): ?string
    {
        if (array_key_exists($path, $this->files)) {
            return $this->files[$path];
        }
        $v = Database::value("SELECT content FROM theme_files WHERE theme_id = ? AND path = ? AND kind = 'text'", [$this->themeId, $path]);
        return $this->files[$path] = is_string($v) ? $v : null;
    }

    private function assetUrl(string $file): string
    {
        $file = ltrim($file, '/');
        $row = Database::one('SELECT checksum, kind, asset_path FROM theme_files WHERE theme_id = ? AND path = ?', [$this->themeId, 'assets/' . $file]);
        if ($row && $row['kind'] === 'asset' && $row['asset_path']) {
            return (string) $row['asset_path'];
        }
        return '/theme-assets/' . implode('/', array_map('rawurlencode', explode('/', $file))) . ($row ? '?v=' . substr((string) $row['checksum'], 0, 8) : '');
    }

    private function asset(string $name): void
    {
        $name = ltrim($name, '/');
        if ($name === '' || str_contains($name, '..') || !preg_match('#^[A-Za-z0-9_\-./]+$#', $name)) {
            $this->fail(404);
        }
        $row = Database::one("SELECT content, checksum FROM theme_files WHERE theme_id = ? AND path = ? AND kind = 'text'", [$this->themeId, 'assets/' . $name]);
        if (!$row) {
            $this->fail(404);
        }
        $types = ['css' => 'text/css; charset=utf-8', 'js' => 'application/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8', 'svg' => 'image/svg+xml', 'txt' => 'text/plain; charset=utf-8'];
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset($types[$ext])) {
            $this->fail(404);
        }
        $etag = '"' . substr((string) $row['checksum'], 0, 16) . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: public, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            return;
        }
        header('Content-Type: ' . $types[$ext]);
        echo (string) $row['content'];
    }

    /** Logged-in admins always see fresh pages (never the saved copy). Visitors without the admin cookie never start a session. */
    private static function isAdmin(): bool
    {
        if (empty($_COOKIE['tm_sess'])) {
            return false;
        }
        \App\Core\Auth::start();
        return \App\Core\Auth::check();
    }

    private function fail(int $code): never
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        echo $code === 404 ? 'Not found' : 'Not allowed';
        exit;
    }
}