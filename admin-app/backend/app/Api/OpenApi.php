<?php
/**
 * OpenApi: the store API for other companies, at  https://<store>/api/v1/...
 *
 *   Every call sends the key made in the admin (Settings > API keys):
 *       Authorization: Bearer tmph_xxxxxxxx      (or  X-API-Key: tmph_xxxxxxxx)
 *   Each address needs one scope (what the owner ticked for that key). Answers are JSON:
 *       {"ok":true,"data":...}   or   {"ok":false,"error":"..."}
 *
 *   GET   /api/v1                                  this list + the key's scopes          (any key)
 *   GET   /api/v1/products?page&limit&status&q&updated_since      read_products
 *   GET   /api/v1/products/{id or handle}                         read_products
 *   PATCH /api/v1/products/{id}            {status}               write_products
 *   GET   /api/v1/variants/{id}                                   read_products
 *   PATCH /api/v1/variants/{id}            {price, compare_at_price, inventory_qty, sku}   write_products
 *   GET   /api/v1/collections                                     read_collections
 *   GET   /api/v1/collections/{id or handle}?page&limit           read_collections
 *   GET   /api/v1/orders?page&limit&since&payment_status&fulfillment_status   read_orders   (since / updated_since: date or date + time, on updated_at)
 *   GET   /api/v1/orders/{id or number}                           read_orders
 *   GET   /api/v1/gift-report?from=Y-m-d H:i:s&to=...               read_orders   (gift perfume: kept, removed, money, order numbers)
 *   POST  /api/v1/orders/{id or number}/fulfillment  {status, courier, awb, tracking_url}   write_orders
 *   POST  /api/v1/orders                   {reference, items, customer, shipping_address, payment, ...}   create_orders
 *   POST  /api/v1/orders/preview           same body: totals and problems, nothing is created          create_orders
 *   POST  /api/v1/checkout-links           {reference, items, customer, discount, salesperson}: a ready cart link /o/TOKEN (no order until the customer places it)   create_orders
 *   POST  /api/v1/checkout-links/preview   same body: the money, nothing is made          create_orders
 *   GET   /api/v1/checkout-links/{token}   the link, its state (active / used / expired) and its order        create_orders
 *   GET   /api/v1/orders/{id or number}/payment-link              create_orders
 *   GET   /api/v1/salespeople                                     create_orders
 *   GET   /api/v1/customers?page&limit&q                          read_customers
 *   GET   /api/v1/customers/{id}                                  read_customers
 *   GET   /api/v1/offer-logins?since=YYYY-MM-DD                   read_customers  ("Login to check" leads, with consent)
 *
 * POST works wherever PATCH is listed (some tools cannot send PATCH).
 * No cookies and no browser access (no CORS): keys are meant for servers, never for a web page.
 */

declare(strict_types=1);

namespace App\Api;

use App\Core\Cache;
use App\Core\Database;
use App\Services\ApiKeys;
use App\Services\Orders;
use App\Services\PayLinks;

final class OpenApi
{
    private const STATUSES = ['unfulfilled', 'packed', 'shipped', 'delivered', 'rto', 'cancelled'];

    private array $key = [];
    private array $in = [];
    private int $status = 200;

    public static function run(string $method, string $path): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex');
        Cache::skipPage();
        (new self())->handle($method === 'PUT' ? 'PATCH' : $method, $path);
    }

    private function handle(string $method, string $path): never
    {
        $ip = client_ip();
        $logPath = $path . (($q = (string) ($_SERVER['QUERY_STRING'] ?? '')) !== '' ? '?' . mb_substr($q, 0, 200) : '');
        try {
            if ($method === 'OPTIONS') {
                throw new ApiException('This API is for servers only (no browser calls).', 405);
            }
            $this->key = ApiKeys::check($this->sentKey());
            $this->in = $this->input($method);
            $data = $this->route($method, substr($path, strlen('/api/v1')) ?: '/');
            $this->finish($method, $logPath, $ip, 200, ['ok' => true, 'data' => $data]);
        } catch (ApiException $e) {
            $this->finish($method, $logPath, $ip, $e->status(), ['ok' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            app_log('Open API ' . $method . ' ' . $path . ': ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            $this->finish($method, $logPath, $ip, 500, ['ok' => false, 'error' => 'Something went wrong. Please try again.']);
        }
    }

    private function finish(string $method, string $path, string $ip, int $status, array $body): never
    {
        if ($this->key) {
            ApiKeys::record((int) $this->key['id'], $method, $path, $status, $ip);
        }
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        exit;
    }

    private function sentKey(): string
    {
        $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($auth === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $k => $v) {
                if (strcasecmp((string) $k, 'Authorization') === 0) {
                    $auth = (string) $v;
                }
            }
        }
        if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $auth, $m)) {
            return $m[1];
        }
        $x = trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
        if ($x !== '') {
            return $x;
        }
        throw new ApiException('Send your API key in the header:  Authorization: Bearer tmph_...', 401);
    }

    private function input(string $method): array
    {
        if ($method === 'GET' || $method === 'HEAD') {
            return $_GET;
        }
        $raw = (string) file_get_contents('php://input', false, null, 0, 6_000_001);
        if (strlen($raw) > 6_000_000) {
            throw new ApiException('Request too large.', 413);
        }
        if ($raw === '') {
            return $_POST;
        }
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            throw new ApiException('Send the body as JSON (Content-Type: application/json).', 400);
        }
        return $j;
    }

    private function need(string $scope): void
    {
        if (!in_array($scope, $this->key['scope_list'], true)) {
            throw new ApiException('This key is not allowed to do this. It needs the "' . $scope . '" scope (ask the store owner).', 403);
        }
    }

    private function route(string $method, string $p): array
    {
        $p = rtrim($p, '/') ?: '/';
        $get = $method === 'GET' || $method === 'HEAD';
        $write = $method === 'PATCH' || $method === 'POST';
        $seg = '([A-Za-z0-9._-]{1,255})';

        if ($p === '/' && $get) {
            return $this->index();
        }
        if ($p === '/products' && $get) {
            $this->need('read_products');
            return $this->products();
        }
        if (preg_match('~^/products/' . $seg . '$~', $p, $m)) {
            if ($get) {
                $this->need('read_products');
                return $this->product($this->productId($m[1]));
            }
            if ($write) {
                $this->need('write_products');
                return $this->productUpdate($this->productId($m[1]));
            }
        }
        if (preg_match('~^/variants/(\d{1,19})$~', $p, $m)) {
            if ($get) {
                $this->need('read_products');
                return $this->variant((int) $m[1]);
            }
            if ($write) {
                $this->need('write_products');
                return $this->variantUpdate((int) $m[1]);
            }
        }
        if ($p === '/collections' && $get) {
            $this->need('read_collections');
            return $this->collections();
        }
        if (preg_match('~^/collections/' . $seg . '$~', $p, $m) && $get) {
            $this->need('read_collections');
            return $this->collection($m[1]);
        }
        if ($p === '/orders' && $get) {
            $this->need('read_orders');
            return $this->orders();
        }
        if ($p === '/orders' && $method === 'POST') {
            $this->need('create_orders');
            return $this->createOrder(false);
        }
        if ($p === '/orders/preview' && $method === 'POST') {
            $this->need('create_orders');
            return $this->createOrder(true);
        }
        if (preg_match('~^/orders/' . $seg . '/payment-link$~', $p, $m) && $get) {
            $this->need('create_orders');
            $id = $this->orderId($m[1]);
            $this->ownOrder($id);
            return $this->paymentLink($id);
        }
        if (($p === '/checkout-links' || $p === '/checkout-links/preview') && $method === 'POST') {    // a ready cart for the customer (no order until they place it)
            $this->need('create_orders');
            return $this->checkoutLink($p === '/checkout-links/preview');
        }
        if (preg_match('~^/checkout-links/([a-z0-9]{6,20})$~', $p, $m) && $get) {
            $this->need('create_orders');
            \App\Services\CheckoutLinks::ensure();
            $l = Database::one('SELECT * FROM checkout_links WHERE token = ?', [$m[1]]);
            if (!$l) {
                throw new ApiException('Checkout link not found.', 404);
            }
            return \App\Services\CheckoutLinks::out($l);
        }
        if ($p === '/salespeople' && $get) {
            $this->need('create_orders');
            return ['items' => array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
                Database::all('SELECT id, name FROM salespeople WHERE is_active = 1 ORDER BY name'))];
        }
        if (preg_match('~^/orders/' . $seg . '$~', $p, $m) && $get) {
            $this->need('read_orders');
            return $this->order($this->orderId($m[1]));
        }
        if (preg_match('~^/orders/' . $seg . '/fulfillment$~', $p, $m) && $write) {
            $this->need('write_orders');
            return $this->fulfillment($this->orderId($m[1]));
        }
        if ($p === '/offer-logins' && $get) {
            $this->need('read_customers');
            $since = (string) ($_GET['since'] ?? '');
            $since = preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) ? $since : date('Y-m-d', strtotime('-30 days'));
            return ['items' => \App\Services\OfferLock::leads($since, 2000)];
        }
        if ($p === '/gift-report' && $get) {             // the complimentary perfume of payment links: kept / removed / money in a time window (HRMS Sales > Live)
            $this->need('read_orders');
            $rx = '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/';
            $from = (string) ($_GET['from'] ?? '');
            $to = (string) ($_GET['to'] ?? '');
            $from = preg_match($rx, $from) ? $from : date('Y-m-d');
            $to = preg_match($rx, $to) ? $to : date('Y-m-d H:i:s', time() + 60);
            return \App\Services\GiftAddon::stats($from, $to) + ['from' => $from, 'to' => $to];
        }
        if ($p === '/customers' && $get) {
            $this->need('read_customers');
            return $this->customers();
        }
        // ---- for a shop app (owner, 2 Dec 2026) ----
        if ($p === '/offers' && $get) {
            $this->need('read_products');
            return $this->offers();
        }
        if ($p === '/best-sellers' && $get) {
            $this->need('read_products');
            return $this->bestSellers();
        }
        if ($p === '/reviews' && $get) {
            $this->need('read_products');
            return $this->reviews();
        }
        if ($p === '/order-statuses' && $get) {
            return self::STATUS_WORDS;
        }
        if ($p === '/coupons/check' && $method === 'POST') {
            $this->need('create_orders');
            return $this->couponCheck();
        }
        if (($p === '/otp/send' || $p === '/otp/verify') && $method === 'POST') {
            $this->need('customer_login');
            return $this->otp($p === '/otp/verify');
        }
        if ($p === '/me' && $get) {
            $this->need('customer_login');
            return $this->me();
        }
        if ($p === '/me/orders' && $get) {
            $this->need('customer_login');
            return $this->myOrders();
        }
        if ($p === '/reviews' && $method === 'POST') {
            $this->need('customer_login');
            return $this->writeReview();
        }
        if (preg_match('~^/customers/(\d{1,19})$~', $p, $m) && $get) {
            $this->need('read_customers');
            return $this->customer((int) $m[1]);
        }
        throw new ApiException('Unknown address. Open GET /api/v1 to see the list.', 404);
    }

    // ------------------------------------------------------------------ helpers

    /** [page, limit, offset] from ?page=&limit= (limit 1..250, default 50) */
    private function paging(): array
    {
        $page = max(1, (int) ($this->in['page'] ?? 1));
        $limit = min(250, max(1, (int) ($this->in['limit'] ?? 50)));
        return [$page, $limit, ($page - 1) * $limit];
    }

    private function list(array $items, int $total, int $page, int $limit): array
    {
        return ['items' => $items, 'page' => $page, 'limit' => $limit, 'total' => $total, 'has_more' => $page * $limit < $total];
    }

    private function since(string $field): ?string
    {
        $s = trim((string) ($this->in[$field] ?? ''));
        if ($s === '') {
            return null;
        }
        $t = strtotime($s);
        if ($t === false) {
            throw new ApiException('"' . $field . '" must be a date like 2026-11-01 or 2026-11-01 10:30:00.', 422);
        }
        return date('Y-m-d H:i:s', $t);
    }

    private static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        if (preg_match('~^https?://~i', $path)) {
            return $path;
        }
        $base = rtrim((string) config('app.url', ''), '/');
        if ($base === '') {
            $base = 'https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
        }
        return $base . '/' . ltrim($path, '/');
    }

    private static function money(mixed $v): ?float
    {
        return $v === null ? null : round((float) $v, 2);
    }

    private function changed(?string $handle = null): void
    {
        Cache::flush('pages');
        if ($handle !== null) {
            Cache::forget('store.prod2.' . $handle);
        }
        \App\Services\Varnish::purge();
    }

    private function who(): array
    {
        return ['name' => 'API: ' . $this->key['name']];
    }

    // ------------------------------------------------------------------ index

    private function index(): array
    {
        $scopes = [];
        foreach ($this->key['scope_list'] as $s) {
            $scopes[$s] = ApiKeys::SCOPES[$s][1] ?? '';
        }
        return [
            'store' => (string) config('app.name', 'Store'),
            'key' => ['name' => (string) $this->key['name'], 'scopes' => $scopes, 'expires_at' => $this->key['expires_at']],
            'rate_limit' => (int) ($this->key['rate_per_min'] ?? 0 ?: ApiKeys::RATE_PER_MIN) . ' requests per minute',
            'currency' => 'INR',
            'endpoints' => [
                'GET /api/v1/products?page=1&limit=50&status=active&q=&updated_since=' => 'read_products',
                'GET /api/v1/products/{id or handle}' => 'read_products',
                'PATCH /api/v1/products/{id}  {"status":"active|draft|archived"}' => 'write_products',
                'GET /api/v1/variants/{id}' => 'read_products',
                'PATCH /api/v1/variants/{id}  {"price","compare_at_price","inventory_qty","sku"}' => 'write_products',
                'GET /api/v1/collections' => 'read_collections',
                'GET /api/v1/collections/{id or handle}?page=1&limit=50' => 'read_collections',
                'GET /api/v1/orders?page=1&limit=50&updated_since=YYYY-MM-DD HH:MM:SS&payment_status=&fulfillment_status=' => 'read_orders',
                'GET /api/v1/orders/{id or number}' => 'read_orders',
                'GET /api/v1/offer-logins?since=YYYY-MM-DD' => 'read_customers',
                'POST /api/v1/orders/{id or number}/fulfillment  {"status","courier","awb","tracking_url"}' => 'write_orders',
                'POST /api/v1/orders  {"reference","items":[{"sku","quantity"}],"customer","shipping_address","payment","salesperson"}' => 'create_orders',
                'POST /api/v1/orders/preview  (same body, nothing is created)' => 'create_orders',
                'GET /api/v1/orders/{id or number}/payment-link' => 'create_orders',
                'GET /api/v1/salespeople' => 'create_orders',
                'GET /api/v1/orders?reference=YOUR-ID' => 'read_orders',
                'GET /api/v1/customers?page=1&limit=50&q=' => 'read_customers',
                'GET /api/v1/customers/{id}' => 'read_customers',
                'GET /api/v1/products/{id or handle}  (now with "profile": notes with names and pictures, top/middle/base, gender, longevity, best for, season, inspired by ...)' => 'read_products',
                'GET /api/v1/products?profile=1  (the same profile for every product of the page)' => 'read_products',
                'GET /api/v1/offers  (bundle deals, box price chart, shipping and COD rules)' => 'read_products',
                'GET /api/v1/best-sellers?period=week|month&limit=20' => 'read_products',
                'GET /api/v1/reviews?product={id or handle}&page=1&limit=20  (published reviews with photos)' => 'read_products',
                'GET /api/v1/order-statuses  (what each status means, in words)' => 'any key',
                'POST /api/v1/coupons/check  {"code","items":[{"variant_id"|"sku","quantity"}]}' => 'create_orders',
                'GET /api/v1/orders?phone=9876543210' => 'read_orders',
                'POST /api/v1/otp/send  {"phone"}' => 'customer_login',
                'POST /api/v1/otp/verify  {"phone","code"}  -> "customer_token" (send it as header X-Customer-Token)' => 'customer_login',
                'GET /api/v1/me  (header X-Customer-Token: name, email, phone, saved addresses)' => 'customer_login',
                'GET /api/v1/me/orders  (header X-Customer-Token)' => 'customer_login',
                'POST /api/v1/reviews  (header X-Customer-Token) {"product","rating":1-5,"title","body","photos":["data:image/jpeg;base64,..."]}' => 'customer_login',
            ],
        ];
    }

    // ------------------------------------------------------------------ for a shop app (owner, 2 Dec 2026)

    /** Order status words for the app screens. */
    private const STATUS_WORDS = [
        'payment_status' => ['pending' => 'Payment pending', 'paid' => 'Paid', 'failed' => 'Payment failed', 'refunded' => 'Refunded', 'partially_refunded' => 'Partly refunded'],
        'fulfillment_status' => ['unfulfilled' => 'Order placed', 'packed' => 'Packed', 'shipped' => 'Shipped', 'delivered' => 'Delivered', 'rto' => 'Returned to us (not delivered)', 'cancelled' => 'Cancelled'],
        'payment_method' => ['prepaid' => 'Paid online', 'cod' => 'Cash on delivery'],
    ];

    /** What the product page shows about the perfume, in plain fields (null for a product that is not on the website). */
    private function profile(string $handle, string $status): ?array
    {
        if ($status !== 'active') {
            return null;
        }
        require_once PUBLIC_PATH . '/store/lib.php';
        $s = Cache::remember('store.prod2.' . $handle, 120, static fn(): array => store_product($handle));
        if (!is_array($s) || isset($s['error'])) {
            return null;
        }
        $sp = (array) ($s['sp'] ?? []);
        $note = fn(array $n): array => ['name' => (string) ($n['name'] ?? ''), 'image' => ($n['img'] ?? '') !== '' ? self::url((string) $n['img']) : null];
        $tiers = (array) ($sp['tiers'] ?? []);
        // a field may be a list (gender: ["Male","Unisex"]): written as "Male, Unisex"
        $txt = static function ($v) use (&$txt): string {
            if (is_array($v)) {
                return implode(', ', array_values(array_filter(array_map(static fn($x) => is_scalar($x) ? trim((string) $x) : '', $v), 'strlen')));
            }
            return trim((string) $v);
        };
        $scores = array_filter((array) ($sp['scores'] ?? []), static fn($x) => (int) $x > 0);
        arsort($scores);
        return [
            'brand' => $txt($s['brand'] ?? ''),
            'sold' => (int) ($s['sold'] ?? 0),
            'notes' => array_values(array_filter(array_map(static fn($n) => (string) ($n['name'] ?? ''), (array) ($sp['notes'] ?? [])))) ?: array_values(array_filter(array_map('trim', explode(',', (string) ($sp['notes_text'] ?? ''))))),
            'notes_detail' => array_map($note, (array) ($sp['notes'] ?? [])),
            'top_notes' => array_map($note, (array) ($tiers['top'] ?? [])),
            'middle_notes' => array_map($note, (array) ($tiers['mid'] ?? [])),
            'base_notes' => array_map($note, (array) ($tiers['base'] ?? [])),
            'gender' => $txt($sp['gender'] ?? ''),
            'longevity' => $txt($sp['longevity'] ?? ''),
            'occasion' => $txt($sp['occasion'] ?? ''),
            'best_for' => $txt($sp['best_for'] ?? ''),
            'best_for_scores' => $scores,                 // 0-10: date, party, wedding, travel, office, daily_use, gym
            'season' => $txt($sp['seasons'] ?? ''),
            'scent_family' => $txt($sp['scent_family'] ?? ''),
            'projection' => $txt($sp['projection'] ?? ''),
            'strength' => $txt($sp['strength'] ?? ''),
            'inspired_by' => $txt($sp['inspired_by'] ?? ''),
            'original_name' => $txt($sp['original_name'] ?? ''),
            'original_price' => $txt($sp['original_price'] ?? ''),
            'original_ml' => $txt($sp['original_ml'] ?? ''),
            'original_image' => ($sp['original_img'] ?? '') !== '' ? self::url((string) $sp['original_img']) : null,
            'similarity' => $txt($sp['similarity'] ?? ''),
            'voice_note' => ($s['voice'] ?? '') !== '' ? self::url((string) $s['voice']) : null,
            'rating' => (float) ($s['rating'] ?? 0), 'review_count' => (int) ($s['reviews'] ?? 0), 'review_stars' => $s['review_dist'] ?? null,
        ];
    }

    /** Bundle deals (switched on), the box price chart, shipping and COD rules. Coupon-only deals do not show their code. */
    private function offers(): array
    {
        $deals = array_map(function (array $d): array {
            $gift = null;
            if ($d['gift_variant_id']) {
                $g = Database::one('SELECT v.id, v.title, p.title AS ptitle, p.handle FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [$d['gift_variant_id']]);
                $gift = $g ? ['variant_id' => (int) $g['id'], 'title' => (string) $g['ptitle'], 'variant_title' => (string) $g['title'], 'handle' => (string) $g['handle']] : null;
            }
            return [
                'id' => $d['id'], 'name' => $d['name'], 'label' => $d['label'], 'title' => \App\Services\Bundles::title($d),
                'applies' => $d['mode'] === 'automatic' ? 'by itself in the cart' : 'with a coupon code',
                'price_type' => $d['price_type'], 'price_value' => $d['price_value'], 'compare_price' => $d['compare_price'],
                'bottles' => $d['size'], 'slots' => $d['slots'], 'repeat' => $d['repeat'], 'max_times' => $d['max_times'],
                'free_gift' => $gift, 'shown_on_website' => $d['show_card'], 'ends_at' => $d['ends_at'],
            ];
        }, \App\Services\Bundles::active());
        $st = \App\Services\Checkout::settings();
        $cards = \App\Services\Offers::get();
        return [
            'bundles' => $deals,
            'box_price_chart' => array_values(array_filter((array) ($cards['items'] ?? []), static fn($c) => !isset($c['on']) || $c['on'])),
            'shipping' => ['fee' => (int) $st['ship_fee'], 'free_from' => (int) $st['ship_from'], 'text' => (int) $st['ship_fee'] > 0 ? 'Free shipping above Rs ' . (int) $st['ship_from'] : 'Free shipping'],
            'cod' => ['on' => (bool) $st['cod_on'], 'advance_percent' => (float) $st['cod_pct'], 'fee' => (int) $st['cod_fee']],
        ];
    }

    /** Best sellers of the last 7 (week) or 30 (month) days, by bottles sold (paid or COD, not cancelled), website products only. */
    private function bestSellers(): array
    {
        $period = (string) ($this->in['period'] ?? 'week') === 'month' ? 'month' : 'week';
        $days = $period === 'month' ? 30 : 7;
        $limit = max(1, min(50, (int) ($this->in['limit'] ?? 20)));
        $rows = Cache::remember('api.best.' . $period . '.' . $limit, 900, static fn(): array => Database::all(
            "SELECT oi.product_id, SUM(oi.quantity) AS bottles FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN products p ON p.id = oi.product_id
              WHERE o.placed_at >= NOW() - INTERVAL $days DAY AND o.is_draft = 0 AND o.fulfillment_status <> 'cancelled' AND p.status = 'active'
                AND EXISTS (SELECT 1 FROM product_variants wv WHERE wv.product_id = p.id AND wv.channel <> 'admin')
              GROUP BY oi.product_id ORDER BY bottles DESC LIMIT $limit"
        ));
        $ids = array_map(static fn($r) => (int) $r['product_id'], $rows);
        $by = [];
        foreach ($this->productRows($ids, false) as $p) {
            $by[$p['id']] = $p;
        }
        $out = [];
        foreach ($rows as $i => $r) {
            $p = $by[(int) $r['product_id']] ?? null;
            if ($p) {
                $out[] = ['rank' => $i + 1, 'bottles_sold' => (int) $r['bottles']] + array_intersect_key($p, array_flip(['id', 'handle', 'title', 'url', 'image', 'price_min', 'price_max', 'rating', 'rating_count', 'units_sold', 'variants']));
            }
        }
        return ['period' => $period, 'days' => $days, 'items' => $out];
    }

    /** Published reviews of one product (newest first) with photos. */
    private function reviews(): array
    {
        $ref = trim((string) ($this->in['product'] ?? ''));
        if ($ref === '') {
            throw new ApiException('Send ?product={id or handle}.', 422);
        }
        $pid = $this->productId($ref);
        \App\Services\Reviews::ensure();
        [$page, $limit, $off] = $this->paging();
        $total = (int) Database::value("SELECT COUNT(*) FROM reviews WHERE product_id = ? AND status = 'published'", [$pid]);
        $rows = Database::all("SELECT id, author, phone, rating, title, body, created_at, is_verified, photos_json, reply FROM reviews WHERE product_id = ? AND status = 'published' ORDER BY created_at DESC, id DESC LIMIT $limit OFFSET $off", [$pid]);
        return $this->list(array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'author' => (string) ($r['phone'] ?? '') !== '' ? \App\Services\Reviews::shortName((string) $r['author']) : (string) $r['author'],
            'rating' => (int) $r['rating'], 'title' => (string) $r['title'], 'body' => (string) $r['body'], 'date' => substr((string) $r['created_at'], 0, 10),
            'verified_buyer' => (bool) $r['is_verified'],
            'photos' => array_map(static fn(string $u): ?string => self::url($u), \App\Services\Reviews::photoUrls($r['photos_json'] ?? null)),
            'shop_reply' => (string) ($r['reply'] ?? ''),
        ], $rows), $total, $page, $limit);
    }

    /** Is this coupon good for these items? Nothing is saved. */
    private function couponCheck(): array
    {
        $code = strtoupper(trim((string) ($this->in['code'] ?? '')));
        if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code)) {
            throw new ApiException('Send "code" (2 to 40 letters or numbers) and "items".', 422);
        }
        if (\App\Core\Throttle::blocked('api-coupon-' . (int) $this->key['id'], 60, 600)) {
            throw new ApiException('Too many codes tried. Wait 10 minutes.', 429);
        }
        $this->in['discount'] = ['code' => $code];
        $c = Orders::calculate($this->orderInput(), false, false);          // not strict: no customer or address needed just to check a code
        $ok = (float) $c['discount'] > 0 && !$c['errors'];
        if (!$ok) {
            \App\Core\Throttle::hit('api-coupon-' . (int) $this->key['id']);
        }
        return ['code' => $code, 'valid' => $ok, 'message' => $ok ? (string) $c['discount_label'] : ($c['errors'] ? implode(' ', $c['errors']) : 'This code does not give a discount on these items.'),
            'discount' => $c['discount'], 'subtotal' => $c['subtotal'], 'shipping' => $c['shipping'], 'total' => $c['total']];
    }

    /** POST /otp/send {phone} and /otp/verify {phone, code}. */
    private function otp(bool $verify): array
    {
        $phone = (string) ($this->in['phone'] ?? '');
        \App\Services\CustomerAuth::$apiCall = true;
        if (!$verify) {
            return \App\Services\CustomerAuth::sendCode($phone);
        }
        $r = \App\Services\CustomerAuth::verify($phone, (string) ($this->in['code'] ?? ''));
        return ['verified' => true, 'customer_token' => $r['token'], 'token_expires_at' => $r['expires_at'], 'customer' => $this->customerOf((int) $r['customer_id'], (string) $r['phone'])];
    }

    /** The app customer of the X-Customer-Token header. */
    private function appCustomer(): array
    {
        $c = \App\Services\CustomerAuth::byToken(strtolower(trim((string) ($_SERVER['HTTP_X_CUSTOMER_TOKEN'] ?? ''))));
        if ($c === null) {
            throw new ApiException('Send the customer\'s token as header X-Customer-Token (from POST /api/v1/otp/verify). It may have expired: log in again.', 401);
        }
        return $c;
    }

    private function customerOf(int $id, string $phone): array
    {
        $c = Database::one('SELECT id, first_name, last_name, email, phone FROM customers WHERE id = ?', [$id]) ?: [];
        return [
            'id' => $id, 'phone' => $phone, 'first_name' => (string) ($c['first_name'] ?? ''), 'last_name' => (string) ($c['last_name'] ?? ''),
            'name' => trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')), 'email' => (string) ($c['email'] ?? ''),
            'saved_addresses' => \App\Services\Checkout::addressesFor($phone),
        ];
    }

    private function me(): array
    {
        $c = $this->appCustomer();
        return $this->customerOf($c['id'], $c['phone']);
    }

    private function myOrders(): array
    {
        $c = $this->appCustomer();
        $this->in['phone'] = $c['phone'];
        return $this->orders();
    }

    private function writeReview(): array
    {
        $c = $this->appCustomer();
        $pid = $this->productId(trim((string) ($this->in['product'] ?? $this->in['product_id'] ?? '')));
        $photos = $this->in['photos'] ?? [];
        return \App\Services\Reviews::save($c['phone'], $pid, (int) ($this->in['rating'] ?? 0), (string) ($this->in['title'] ?? ''), (string) ($this->in['body'] ?? ''),
            is_array($photos) ? $photos : [], 'app');
    }

    // ------------------------------------------------------------------ products

    private function productId(string $idOrHandle): int
    {
        $r = ctype_digit($idOrHandle)
            ? Database::one('SELECT id FROM products WHERE id = ?', [(int) $idOrHandle])
            : Database::one('SELECT id FROM products WHERE handle = ?', [$idOrHandle]);
        if (!$r) {
            throw new ApiException('Product not found.', 404);
        }
        return (int) $r['id'];
    }

    private function products(): array
    {
        [$page, $limit, $off] = $this->paging();
        $where = ['1 = 1'];
        $args = [];
        $status = (string) ($this->in['status'] ?? 'any');
        if ($status !== 'any' && $status !== '') {
            if (!in_array($status, ['active', 'draft', 'archived'], true)) {
                throw new ApiException('"status" must be active, draft, archived or any.', 422);
            }
            $where[] = 'p.status = ?';
            $args[] = $status;
        }
        if (($since = $this->since('updated_since')) !== null) {
            $where[] = 'p.updated_at >= ?';
            $args[] = $since;
        }
        $sku = trim((string) ($this->in['sku'] ?? ''));
        if ($sku !== '') {                                      // exact SKU of one size (owner, 3 Dec 2026: HRMS RTO page)
            $where[] = 'EXISTS (SELECT 1 FROM product_variants sv WHERE sv.product_id = p.id AND sv.sku = ?)';
            $args[] = mb_substr($sku, 0, 100);
        }
        $q = trim((string) ($this->in['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(p.title LIKE ? OR p.handle LIKE ?)';
            $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
            array_push($args, $like, $like);
        }
        $w = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM products p WHERE $w", $args);
        $ids = array_map('intval', array_column(Database::all("SELECT p.id FROM products p WHERE $w ORDER BY p.id LIMIT $limit OFFSET $off", $args), 'id'));
        return $this->list($this->productRows($ids, false), $total, $page, $limit);
    }

    private function product(int $id): array
    {
        return $this->productRows([$id], true)[0];
    }

    /** Products with variants, pictures and tags (+ metafields and description when $full). */
    private function productRows(array $ids, bool $full): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::all("SELECT * FROM products WHERE id IN ($in)", $ids);
        $vars = $imgs = $tags = $meta = [];
        foreach (Database::all("SELECT * FROM product_variants WHERE product_id IN ($in) ORDER BY product_id, position, id", $ids) as $v) {
            $vars[(int) $v['product_id']][] = $this->variantShape($v);
        }
        foreach (Database::all("SELECT product_id, src_local, src_original, alt, width, height, media_type FROM product_images WHERE product_id IN ($in) ORDER BY product_id, position, id", $ids) as $i) {
            $imgs[(int) $i['product_id']][] = ['src' => self::url($i['src_local'] ?: $i['src_original']), 'alt' => (string) $i['alt'], 'width' => $i['width'] === null ? null : (int) $i['width'], 'height' => $i['height'] === null ? null : (int) $i['height'], 'type' => (string) $i['media_type']];
        }
        try {
            foreach (Database::all("SELECT * FROM product_tags WHERE product_id IN ($in)", $ids) as $t) {
                $tags[(int) $t['product_id']][] = (string) ($t['tag'] ?? '');
            }
        } catch (\Throwable) {
        }
        if ($full) {
            foreach (Database::all("SELECT product_id, namespace, mkey, type, value FROM product_metafields WHERE product_id IN ($in) ORDER BY namespace, mkey", $ids) as $mf) {
                $val = $mf['value'];
                if (is_string($val) && str_starts_with((string) $mf['type'], 'list.')) {
                    $j = json_decode($val, true);
                    $val = is_array($j) ? $j : $val;
                }
                $meta[(int) $mf['product_id']][] = ['namespace' => (string) $mf['namespace'], 'key' => (string) $mf['mkey'], 'type' => (string) $mf['type'], 'value' => $val];
            }
        }
        $byId = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $p = [
                'id' => $id, 'handle' => (string) $r['handle'], 'title' => (string) $r['title'], 'status' => (string) $r['status'],
                'url' => self::url('/products/' . $r['handle']),
                'vendor' => (string) $r['vendor'], 'product_type' => (string) $r['product_type'],
                'price_min' => self::money($r['price_min']), 'price_max' => self::money($r['price_max']), 'compare_at_max' => self::money($r['compare_at_max']),
                'image' => self::url($r['featured_image']),
                'tags' => array_values(array_filter($tags[$id] ?? [])),
                'rating' => $r['rating'] === null ? null : (float) $r['rating'], 'rating_count' => (int) $r['rating_count'],
                'units_sold' => (int) $r['units_sold'],
                'shopify_id' => $r['shopify_id'] === null ? null : (int) $r['shopify_id'],
                'published_at' => $r['published_at'], 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
                'variants' => $vars[$id] ?? [],
                // one entry per size with its usual price and the variant to use (10 / 20 / 50 / 100 ml), for pickers
                'sizes' => \App\Services\ProductVariantsEditor::sizeGroups(array_map(static fn(array $v): array => ['id' => $v['id'], 'option1' => $v['option1'], 'price' => $v['price'], 'title' => $v['title'], 'channel' => $v['channel']], $vars[$id] ?? [])),
                'images' => $imgs[$id] ?? [],
            ];
            if ($full) {
                $p['description_html'] = (string) $r['description_html'];
                $p['seo'] = ['title' => (string) $r['seo_title'], 'description' => (string) $r['seo_description']];
                $p['metafields'] = $meta[$id] ?? [];
            }
            if ($full || !empty($this->in['profile'])) {
                $p['profile'] = $this->profile((string) $r['handle'], (string) $r['status']);
            }
            $byId[$id] = $p;
        }
        return array_values(array_filter(array_map(static fn(int $id) => $byId[$id] ?? null, $ids)));
    }

    private function variantShape(array $v): array
    {
        return [
            'id' => (int) $v['id'], 'product_id' => (int) $v['product_id'], 'title' => (string) $v['title'],
            'option1' => $v['option1'], 'option2' => $v['option2'], 'option3' => $v['option3'],
            'sku' => (string) $v['sku'], 'barcode' => (string) $v['barcode'],
            'price' => self::money($v['price']), 'compare_at_price' => self::money($v['compare_at_price']),
            'inventory_qty' => (int) $v['inventory_qty'], 'track_inventory' => (bool) $v['track_inventory'], 'inventory_policy' => (string) $v['inventory_policy'],
            'weight_grams' => $v['weight_grams'] === null ? null : (int) $v['weight_grams'],
            'channel' => ($v['channel'] ?? 'all') === 'admin' ? 'admin' : 'all',          // admin = sold by the sales team only (10 ml), never on the website
            'on_website' => ($v['channel'] ?? 'all') !== 'admin',
        ];
    }

    private function variant(int $id): array
    {
        $v = Database::one('SELECT * FROM product_variants WHERE id = ?', [$id]);
        if (!$v) {
            throw new ApiException('Variant not found.', 404);
        }
        return $this->variantShape($v);
    }

    private function variantUpdate(int $id): array
    {
        $v = Database::one('SELECT v.*, p.handle FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?', [$id]);
        if (!$v) {
            throw new ApiException('Variant not found.', 404);
        }
        $set = [];
        $args = [];
        $num = function (string $f, bool $nullable) use (&$set, &$args): void {
            if (!array_key_exists($f, $this->in)) {
                return;
            }
            $x = $this->in[$f];
            if ($nullable && ($x === null || $x === '')) {
                $set[] = "$f = NULL";
                return;
            }
            if (!is_numeric($x) || (float) $x < 0 || (float) $x > 10_000_000) {
                throw new ApiException('"' . $f . '" must be a number from 0 to 10000000.', 422);
            }
            $set[] = "$f = ?";
            $args[] = round((float) $x, 2);
        };
        $num('price', false);
        $num('compare_at_price', true);
        if (array_key_exists('inventory_qty', $this->in)) {
            $q = $this->in['inventory_qty'];
            if (!is_numeric($q) || (float) $q != (int) $q || abs((int) $q) > 10_000_000) {
                throw new ApiException('"inventory_qty" must be a whole number.', 422);
            }
            $set[] = 'inventory_qty = ?';
            $args[] = (int) $q;
        }
        if (array_key_exists('sku', $this->in)) {
            $sku = trim((string) $this->in['sku']);
            if (mb_strlen($sku) > 100) {
                throw new ApiException('"sku" can be up to 100 characters.', 422);
            }
            $set[] = 'sku = ?';
            $args[] = $sku === '' ? null : $sku;
        }
        if (!$set) {
            throw new ApiException('Send at least one of: price, compare_at_price, inventory_qty, sku.', 422);
        }
        $args[] = $id;
        Database::execute('UPDATE product_variants SET ' . implode(', ', $set) . ' WHERE id = ?', $args);
        // keep the product's cached prices (used for listing / sorting) in step
        $pid = (int) $v['product_id'];
        Database::execute('UPDATE products p SET
            price_min = COALESCE((SELECT MIN(price) FROM product_variants WHERE product_id = p.id AND channel <> \'admin\'), (SELECT MIN(price) FROM product_variants WHERE product_id = p.id), 0),
            price_max = COALESCE((SELECT MAX(price) FROM product_variants WHERE product_id = p.id AND channel <> \'admin\'), (SELECT MAX(price) FROM product_variants WHERE product_id = p.id), 0),
            compare_at_max = (SELECT MAX(compare_at_price) FROM product_variants WHERE product_id = p.id)
            WHERE p.id = ?', [$pid]);
        $this->changed((string) $v['handle']);
        return $this->variant($id);
    }

    private function productUpdate(int $id): array
    {
        $status = (string) ($this->in['status'] ?? '');
        if (!in_array($status, ['active', 'draft', 'archived'], true)) {
            throw new ApiException('Send "status": active, draft or archived. (Prices and stock are changed on the variant: PATCH /api/v1/variants/{id}.)', 422);
        }
        Database::execute('UPDATE products SET status = ? WHERE id = ?', [$status, $id]);
        $this->changed((string) Database::value('SELECT handle FROM products WHERE id = ?', [$id]));
        return $this->product($id);
    }

    // ------------------------------------------------------------------ collections

    private function collections(): array
    {
        [$page, $limit, $off] = $this->paging();
        $total = (int) Database::value('SELECT COUNT(*) FROM collections');
        $rows = Database::all("SELECT c.id, c.handle, c.title, c.is_published, c.collection_type, c.image_local, c.image_original, c.updated_at,
            (SELECT COUNT(*) FROM collection_products cp WHERE cp.collection_id = c.id) AS n
            FROM collections c ORDER BY c.id LIMIT $limit OFFSET $off");
        return $this->list(array_map(static fn(array $c): array => [
            'id' => (int) $c['id'], 'handle' => (string) $c['handle'], 'title' => (string) $c['title'],
            'url' => self::url('/collections/' . $c['handle']), 'published' => (bool) $c['is_published'],
            'type' => (string) $c['collection_type'], 'image' => self::url($c['image_local'] ?: $c['image_original']),
            'products_count' => (int) $c['n'], 'updated_at' => $c['updated_at'],
        ], $rows), $total, $page, $limit);
    }

    private function collection(string $idOrHandle): array
    {
        $c = ctype_digit($idOrHandle)
            ? Database::one('SELECT * FROM collections WHERE id = ?', [(int) $idOrHandle])
            : Database::one('SELECT * FROM collections WHERE handle = ?', [$idOrHandle]);
        if (!$c) {
            throw new ApiException('Collection not found.', 404);
        }
        [$page, $limit, $off] = $this->paging();
        $cid = (int) $c['id'];
        $total = (int) Database::value('SELECT COUNT(*) FROM collection_products WHERE collection_id = ?', [$cid]);
        $rows = Database::all("SELECT p.id, p.handle, p.title, p.status, p.price_min, p.price_max, p.featured_image
            FROM collection_products cp JOIN products p ON p.id = cp.product_id WHERE cp.collection_id = ?
            ORDER BY cp.position, p.id LIMIT $limit OFFSET $off", [$cid]);
        return [
            'id' => $cid, 'handle' => (string) $c['handle'], 'title' => (string) $c['title'],
            'url' => self::url('/collections/' . $c['handle']), 'published' => (bool) $c['is_published'],
            'description_html' => (string) $c['description_html'],
            'products' => $this->list(array_map(static fn(array $p): array => [
                'id' => (int) $p['id'], 'handle' => (string) $p['handle'], 'title' => (string) $p['title'], 'status' => (string) $p['status'],
                'price_min' => self::money($p['price_min']), 'price_max' => self::money($p['price_max']), 'image' => self::url($p['featured_image']),
            ], $rows), $total, $page, $limit),
        ];
    }

    // ------------------------------------------------------------------ orders

    private function orderId(string $idOrNumber): int
    {
        Orders::ensure();
        $r = ctype_digit($idOrNumber)
            ? Database::one('SELECT id FROM orders WHERE id = ? AND is_draft = 0', [(int) $idOrNumber])
            : Database::one('SELECT id FROM orders WHERE order_number = ? AND is_draft = 0', [ltrim($idOrNumber, '#')]);
        if (!$r && preg_match('/^LINK-(\d+)$/i', $idOrNumber, $m)) {
            // a payment-link order keeps answering to its LINK- number after it is paid and gets its real number
            $r = Database::one('SELECT id FROM orders WHERE id = ? AND is_draft = 0', [(int) $m[1]]);
        }
        if (!$r) {
            throw new ApiException('Order not found.', 404);
        }
        return (int) $r['id'];
    }

    private function orders(): array
    {
        Orders::ensure();
        [$page, $limit, $off] = $this->paging();
        $where = ['o.is_draft = 0'];
        $args = [];
        if (($since = $this->since('updated_since') ?? $this->since('since')) !== null) {      // updated_since = same thing, clearer name
            $where[] = 'o.updated_at >= ?';
            $args[] = $since;
        }
        $ref = trim((string) ($this->in['reference'] ?? ''));
        if ($ref !== '') {
            self::ensureRefs();
            $where[] = 'o.id IN (SELECT order_id FROM api_order_refs WHERE ref = ?)';
            $args[] = mb_substr($ref, 0, 100);
        }
        // RTO re-ship (owner, 3 Dec 2026): rto_of=WM-00302 = the re-ships of that returned order; rto=1 = every re-ship
        $rtoOf = trim((string) ($this->in['rto_of'] ?? ''));
        if ($rtoOf !== '') {
            $where[] = 'REPLACE(UPPER(o.rto_of), \'/\', \'-\') = ?';
            $args[] = Orders::rtoKey($rtoOf);
        } elseif (!empty($this->in['rto'])) {
            $where[] = 'o.rto_of IS NOT NULL';
        }
        if (($placed = $this->since('placed_since')) !== null) {
            $where[] = 'o.placed_at >= ?';
            $args[] = $placed;
        }
        $ph = preg_replace('/\D/', '', (string) ($this->in['phone'] ?? '')) ?? '';
        if ($ph !== '') {
            if (strlen($ph) < 10) {
                throw new ApiException('"phone" needs the 10-digit mobile number.', 422);
            }
            $where[] = "RIGHT(REPLACE(REPLACE(o.phone, ' ', ''), '+', ''), 10) = ?";
            $args[] = substr($ph, -10);
        }
        foreach (['payment_status' => ['pending', 'paid', 'failed', 'refunded', 'partially_refunded'], 'fulfillment_status' => self::STATUSES] as $f => $ok) {
            $v = (string) ($this->in[$f] ?? '');
            if ($v === '') {
                continue;
            }
            if (!in_array($v, $ok, true)) {
                throw new ApiException('"' . $f . '" must be one of: ' . implode(', ', $ok) . '.', 422);
            }
            $where[] = "o.$f = ?";
            $args[] = $v;
        }
        $w = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM orders o WHERE $w", $args);
        $ids = array_map('intval', array_column(Database::all("SELECT o.id FROM orders o WHERE $w ORDER BY o.id DESC LIMIT $limit OFFSET $off", $args), 'id'));
        return $this->list(array_map(fn(int $id): array => $this->order($id), $ids), $total, $page, $limit);
    }

    private function order(int $id): array
    {
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [$id]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        $items = Database::all('SELECT * FROM order_items WHERE order_id = ? ORDER BY id', [$id]);
        return [
            'id' => (int) $o['id'], 'number' => (string) $o['order_number'],
            'placed_at' => $o['placed_at'], 'updated_at' => $o['updated_at'],
            'customer' => ['id' => $o['customer_id'] === null ? null : (int) $o['customer_id'], 'name' => (string) $o['ship_name'], 'phone' => (string) $o['phone'], 'email' => (string) $o['email']],
            'shipping_address' => [
                'name' => (string) $o['ship_name'], 'phone' => (string) $o['phone'],
                'address1' => (string) $o['ship_address1'], 'address2' => (string) $o['ship_address2'],
                'city' => (string) $o['ship_city'], 'state' => (string) $o['ship_state'],
                'pincode' => (string) $o['ship_pincode'], 'country' => (string) $o['ship_country'],
            ],
            'items' => array_map(static fn(array $i): array => [
                'product_id' => $i['product_id'] === null ? null : (int) $i['product_id'], 'variant_id' => $i['variant_id'] === null ? null : (int) $i['variant_id'],
                'title' => (string) $i['title'], 'variant_title' => (string) $i['variant_title'], 'sku' => (string) $i['sku'],
                'quantity' => (int) $i['quantity'], 'price' => self::money($i['price']), 'discount' => self::money($i['discount']),
                'hsn_code' => (string) $i['hsn_code'], 'gst_rate' => $i['gst_rate'] === null ? null : (float) $i['gst_rate'],
                'gift' => str_contains((string) ($i['properties_json'] ?? ''), '"gift":true'),      // the complimentary perfume from the payment link
            ], $items),
            'subtotal' => self::money($o['subtotal']), 'discount_total' => self::money($o['discount_total']), 'discount_code' => (string) $o['discount_code'],
            'shipping_total' => self::money($o['shipping_total']), 'cod_fee' => self::money($o['cod_fee']), 'tax_total' => self::money($o['tax_total']),
            'total' => self::money($o['total']), 'amount_paid' => self::money($o['amount_paid'] ?? 0), 'currency' => (string) $o['currency'],
            'payment_method' => (string) ($o['pay_mode'] ?: $o['payment_method']), 'payment_status' => (string) $o['payment_status'],
            'fulfillment_status' => (string) $o['fulfillment_status'],
            'courier' => (string) $o['courier'], 'awb' => (string) $o['awb'], 'tracking_url' => (string) $o['tracking_url'],
            'note' => (string) $o['note'], 'source' => (string) $o['source'],
            'reference' => self::refOf($id),
            'rto_reship_of' => (string) ($o['rto_of'] ?? ''),        // RTO re-ship: the returned order this one sends again (empty = normal order)
            'reshipped_as' => array_column(Database::all('SELECT order_number FROM orders WHERE (rto_of_id = ? OR ' . Orders::RTO_KEY_SQL . ' = ?) AND is_draft = 0 ORDER BY id', [$id, Orders::rtoKey((string) $o['order_number'])]), 'order_number'),
        ];
    }

    /** Same rules as Orders > status in the admin, and the same line on the order's timeline ("by API: <key name>"). */
    private function fulfillment(int $id): array
    {
        $status = (string) ($this->in['status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) {
            throw new ApiException('"status" must be one of: ' . implode(', ', self::STATUSES) . '.', 422);
        }
        $o = Database::one('SELECT id, fulfillment_status, courier, awb FROM orders WHERE id = ?', [$id]);
        $courier = mb_substr(trim((string) ($this->in['courier'] ?? '')), 0, 100);
        $awb = mb_substr(trim((string) ($this->in['awb'] ?? '')), 0, 100);
        $track = trim((string) ($this->in['tracking_url'] ?? ''));
        if ($track !== '' && (!preg_match('~^https?://~i', $track) || strlen($track) > 1000)) {
            throw new ApiException('"tracking_url" must start with http:// or https://', 422);
        }
        if ($status === 'shipped' && $awb === '' && (string) $o['awb'] === '') {
            throw new ApiException('Send "awb" (tracking number) to mark it shipped.', 422);
        }
        $set = ['fulfillment_status = ?'];
        $args = [$status];
        foreach (['courier' => $courier, 'awb' => $awb, 'tracking_url' => $track] as $col => $val) {
            if ($val !== '') {
                $set[] = "$col = ?";
                $args[] = $val;
            }
        }
        $args[] = $id;
        Database::execute('UPDATE orders SET ' . implode(', ', $set) . ' WHERE id = ?', $args);
        if ($status === 'delivered') {
            Orders::codDelivered($id, $this->who());
        }

        $n = Database::one('SELECT fulfillment_status, courier, awb FROM orders WHERE id = ?', [$id]);
        if ((string) $o['fulfillment_status'] !== $status || (string) $o['awb'] !== (string) $n['awb'] || (string) $o['courier'] !== (string) $n['courier']) {
            $label = ['unfulfilled' => 'Marked as not packed', 'packed' => 'Marked as packed', 'shipped' => 'Marked as shipped', 'delivered' => 'Marked as delivered',
                'rto' => 'Marked as returned to origin (RTO)', 'cancelled' => 'Order cancelled'][$status];
            Orders::event($id, 'status_' . $status, $label . ($status === 'shipped' ? ' - ' . trim($n['courier'] . ' ' . $n['awb']) : '') . '.', $this->who());
            if ($status === 'cancelled') {                       // the customer must not be able to pay a cancelled order
                PayLinks::ensure();
                $l = PayLinks::byOrder($id);
                if ($l && $l['status'] !== 'paid' && $l['status'] !== 'cancelled') {
                    PayLinks::cancel($id, $this->who());
                }
            }
        }
        return $this->order($id);
    }

    // ------------------------------------------------------------------ create orders

    /** "reference" = the other system's own order id. The same reference never makes a second order (safe to retry). */
    private static bool $refsReady = false;

    private static function ensureRefs(): void
    {
        if (self::$refsReady) {
            return;
        }
        if (Orders::get('apirefs.schema', '') !== '1') {
            Database::execute("CREATE TABLE IF NOT EXISTS api_order_refs (
                ref VARCHAR(100) NOT NULL,
                order_id INT UNSIGNED NOT NULL DEFAULT 0,
                key_id INT UNSIGNED NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (ref),
                KEY idx_apiref_order (order_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Orders::set('apirefs.schema', '1');
        }
        self::$refsReady = true;
    }

    private static function refOf(int $orderId): ?string
    {
        if (Orders::get('apirefs.schema', '') !== '1') {
            return null;
        }
        $r = Database::value('SELECT ref FROM api_order_refs WHERE order_id = ? LIMIT 1', [$orderId]);
        return $r === null || $r === false ? null : (string) $r;
    }

    /** The API body turned into what the admin "Create order" screen sends, so both follow exactly the same rules. */
    private function orderInput(): array
    {
        $in = $this->in;
        $items = $in['items'] ?? null;
        if (!is_array($items) || !$items || !array_is_list($items)) {
            throw new ApiException('Send "items": a list like [{"sku":"ABC-50","quantity":2}] or [{"variant_id":12,"quantity":1}].', 422);
        }
        if (count($items) > 100) {
            throw new ApiException('Up to 100 items per order.', 422);
        }
        $lines = [];
        foreach ($items as $n => $it) {
            $pos = 'items[' . $n . ']';
            if (!is_array($it)) {
                throw new ApiException($pos . ' must be an object like {"sku":"ABC-50","quantity":2}.', 422);
            }
            $qty = $it['quantity'] ?? $it['qty'] ?? 1;
            if (!is_numeric($qty) || (int) $qty != $qty || (int) $qty < 1 || (int) $qty > 999) {
                throw new ApiException($pos . '.quantity must be a whole number from 1 to 999.', 422);
            }
            $hasSku = !empty($it['variant_id']) || trim((string) ($it['sku'] ?? '')) !== '';
            if (isset($in['rto']) && !$hasSku && isset($it['title'])) {
                // RTO re-ship of an old order (owner, 4 Dec 2026): a line whose product is no longer in the catalogue goes by its
                // old name and old price as a custom line (no stock change); rto.cod_amount / pay_amount stays what is collected
                $title = trim((string) $it['title']);
                $vt = trim((string) ($it['variant_title'] ?? ''));
                $price = $it['price'] ?? 0;
                if ($title === '' || mb_strlen($title) > 300) {
                    throw new ApiException($pos . '.title must be the product name (1 to 300 letters).', 422);
                }
                if (!is_numeric($price) || (float) $price < 0 || (float) $price > 1000000) {
                    throw new ApiException($pos . '.price must be the old price of one piece (0 or more).', 422);
                }
                $lines[] = ['title' => mb_substr($title . ($vt !== '' && strcasecmp($vt, 'Default Title') !== 0 ? ' - ' . $vt : ''), 0, 300), 'price' => round((float) $price, 2), 'qty' => (int) $qty];
                continue;
            }
            if (isset($it['price']) || isset($it['title'])) {
                throw new ApiException($pos . ': prices and names come from the store catalogue. Send only "sku" or "variant_id" and "quantity"'
                    . (isset($in['rto']) ? ' (or, for an old product no longer in the catalogue, only "title", "quantity" and "price").' : '.'), 422);
            }
            if (!empty($it['variant_id'])) {
                $vid = (int) $it['variant_id'];
                if (!Database::value('SELECT COUNT(*) FROM product_variants WHERE id = ?', [$vid])) {
                    throw new ApiException($pos . ': variant_id ' . $vid . ' not found.', 422);
                }
            } elseif (trim((string) ($it['sku'] ?? '')) !== '') {
                $sku = trim((string) $it['sku']);
                $ids = array_column(Database::all('SELECT id FROM product_variants WHERE sku = ? LIMIT 2', [$sku]), 'id');
                if (!$ids) {
                    throw new ApiException($pos . ': SKU "' . $sku . '" not found.', 422);
                }
                if (count($ids) > 1) {
                    throw new ApiException($pos . ': SKU "' . $sku . '" is used by more than one product. Send "variant_id" instead.', 422);
                }
                $vid = (int) $ids[0];
            } else {
                throw new ApiException($pos . ' needs "sku" or "variant_id".', 422);
            }
            $lines[] = ['variant_id' => $vid, 'qty' => (int) $qty];
        }

        $c = is_array($in['customer'] ?? null) ? $in['customer'] : [];
        $a = is_array($in['shipping_address'] ?? null) ? $in['shipping_address'] : [];
        $name = trim((string) ($a['name'] ?? '')) ?: trim((string) ($c['name'] ?? ''));

        $p = is_array($in['payment'] ?? null) ? $in['payment'] : [];
        $method = (string) ($p['method'] ?? 'cod');
        $modes = ['cod' => 'cod', 'paid' => 'paid', 'pending' => 'later', 'link' => 'link'];
        if (!isset($modes[$method])) {
            throw new ApiException('"payment.method" must be one of: cod, paid, pending, link.', 422);
        }
        $pay = ['mode' => $modes[$method], 'ref' => (string) ($p['reference'] ?? '')];
        if (isset($p['amount_received']) && $p['amount_received'] !== '') {
            $pay['received'] = (float) $p['amount_received'];
        }
        if ($method === 'link') {
            $kind = (string) ($p['link_type'] ?? 'full');
            if (!in_array($kind, ['full', 'advance', 'custom'], true)) {
                throw new ApiException('"payment.link_type" must be full, advance or custom.', 422);
            }
            $hours = (int) ($p['link_hours'] ?? 48);
            if (!in_array($hours, [24, 48, 72, 168], true)) {
                throw new ApiException('"payment.link_hours" must be 24, 48, 72 or 168.', 422);
            }
            $pay += ['link_kind' => $kind, 'link_hours' => $hours, 'link_amount' => (float) ($p['link_amount'] ?? 0)];
        }

        $d = is_array($in['discount'] ?? null) ? $in['discount'] : [];
        $disc = ['type' => 'none', 'reason' => (string) ($d['reason'] ?? '')];
        if (trim((string) ($d['code'] ?? '')) !== '') {
            $disc += ['type' => 'coupon', 'code' => (string) $d['code']];
            $disc['type'] = 'coupon';
        } elseif (isset($d['amount']) && (float) $d['amount'] > 0) {
            $disc['type'] = 'amount';
            $disc['value'] = (float) $d['amount'];
        } elseif (isset($d['percent']) && (float) $d['percent'] > 0) {
            $disc['type'] = 'percent';
            $disc['value'] = (float) $d['percent'];
        }

        // RTO re-ship from HRMS (owner, 3 Dec 2026): {"rto": {"order": "WM/00302", "cod_amount": 1999, "paid_before": 0}}
        // COD: the courier collects exactly cod_amount. Prepaid (owner, 4 Dec 2026): "payment": {"method": "link", "link_type": "full"}
        // and "rto": {"order", "pay_amount"}: the customer pays pay_amount on the link, the parcel goes to Shiprocket after payment.
        // The website refuses a second re-ship of the same order.
        $rto = null;
        if (isset($in['rto'])) {
            $r = is_array($in['rto']) ? $in['rto'] : [];
            $num = trim((string) ($r['order'] ?? ''));
            if (!preg_match('~^[A-Za-z0-9#/._-]{1,40}$~', $num)) {
                throw new ApiException('"rto.order" must be the returned order number (e.g. "WM/00302" or "TM10174").', 422);
            }
            if ($method === 'cod') {
                $cod = $r['cod_amount'] ?? null;
                if (!is_numeric($cod) || (float) $cod <= 0) {
                    throw new ApiException('"rto.cod_amount" must be the amount the courier collects (more than 0).', 422);
                }
            } elseif ($method === 'link') {
                $cod = $r['pay_amount'] ?? null;
                if (!is_numeric($cod) || (float) $cod <= 0) {
                    throw new ApiException('"rto.pay_amount" must be the amount the customer pays on the link (more than 0).', 422);
                }
                if (($pay['link_kind'] ?? 'full') !== 'full') {
                    throw new ApiException('A prepaid RTO re-ship takes the full amount on the link: send "link_type": "full".', 422);
                }
            } else {
                throw new ApiException('An RTO re-ship is COD ("payment": {"method": "cod"} with rto.cod_amount) or prepaid ("payment": {"method": "link"} with rto.pay_amount).', 422);
            }
            $rto = ['number' => ltrim($num, '#'), 'paid_before' => max(0.0, (float) ($r['paid_before'] ?? 0))];
            $disc = ['type' => 'final', 'value' => round((float) $cod, 2), 'reason' => (string) ($d['reason'] ?? '')];
        }

        $sp = $in['salesperson'] ?? $in['salesperson_id'] ?? null;
        $spId = 0;
        if (is_int($sp) || (is_string($sp) && ctype_digit($sp))) {
            $spId = (int) $sp;
        } elseif (is_string($sp) && trim($sp) !== '') {
            $spId = (int) Database::value('SELECT id FROM salespeople WHERE is_active = 1 AND LOWER(name) = LOWER(?) ORDER BY id LIMIT 1', [trim($sp)]);
            if ($spId === 0) {
                throw new ApiException('Salesperson "' . trim($sp) . '" not found. See GET /api/v1/salespeople.', 422);
            }
        }

        return [
            'bundles' => true,                // the website's bundle deals apply to API orders too (same prices as the website)
            'salesperson_optional' => in_array('customer_login', (array) ($this->key['scope_list'] ?? []), true),   // shop app: the customer orders without a salesperson
            'lines' => $lines,
            'customer' => ['phone' => (string) ($c['phone'] ?? $a['phone'] ?? ''), 'email' => (string) ($c['email'] ?? ''), 'name' => $name],
            'address' => ['name' => $name, 'line1' => (string) ($a['address1'] ?? ''), 'line2' => (string) ($a['address2'] ?? ''),
                'city' => (string) ($a['city'] ?? ''), 'state' => (string) ($a['state'] ?? ''), 'pincode' => (string) ($a['pincode'] ?? '')],
            'pay' => $pay, 'discount' => $disc,
            'shipping' => (float) ($in['shipping'] ?? 0), 'cod_fee' => isset($in['cod_fee']) ? (float) $in['cod_fee'] : null,
            'salesperson_id' => $spId, 'note' => (string) ($in['note'] ?? ''),
            '_fees' => 'typed',             // HRMS's own shipping / COD fee for now (admin orders use the website's rules: Orders::calculate)
        ] + ($rto !== null ? ['rto' => $rto] : []);
    }

    /** POST /orders (create) and POST /orders/preview (only check). Same maths and rules as Orders > Create order (as a team member, not the owner). */
    private function createOrder(bool $previewOnly): array
    {
        Orders::ensure();
        $ref = mb_substr(trim((string) ($this->in['reference'] ?? '')), 0, 100);
        if ($ref !== '' && !preg_match('/^[A-Za-z0-9._:#\/-]{1,100}$/', $ref)) {
            throw new ApiException('"reference" may use letters, numbers and . _ - : # / only (up to 100).', 422);
        }
        $in = $this->orderInput();

        if ($previewOnly) {
            $c = Orders::calculate($in, true, false);
            return [
                'can_create' => !$c['errors'], 'problems' => $c['errors'],
                'items' => array_map(static fn(array $l): array => ['variant_id' => $l['variant_id'], 'title' => $l['title'], 'variant_title' => (string) $l['variant_title'],
                    'sku' => (string) $l['sku'], 'quantity' => $l['qty'], 'price' => $l['price'], 'line_total' => $l['line_total']], $c['lines']),
                'subtotal' => $c['subtotal'], 'discount' => $c['discount'], 'discount_label' => $c['discount_label'], 'shipping' => $c['shipping'],
                'cod_fee' => $c['cod_fee'], 'tax' => $c['tax'], 'tax_included' => $c['tax_included'], 'total' => $c['total'],
                'amount_received' => $c['received'], 'balance' => $c['balance'], 'link_amount' => $c['link_amount'],
            ];
        }

        if ($ref !== '') {
            self::ensureRefs();
            $hit = Database::one('SELECT order_id, created_at FROM api_order_refs WHERE ref = ?', [$ref]);
            if ($hit && (int) $hit['order_id'] > 0) {
                return ['created' => false, 'message' => 'An order with this reference already exists. Nothing new was created.'] + $this->withLink((int) $hit['order_id']);
            }
            if ($hit && strtotime((string) $hit['created_at']) > time() - 120) {
                throw new ApiException('An order with this reference is being created right now. Try again in a minute.', 409);
            }
            Database::execute('DELETE FROM api_order_refs WHERE ref = ? AND order_id = 0', [$ref]);
            try {
                Database::execute('INSERT INTO api_order_refs (ref, order_id, key_id) VALUES (?, 0, ?)', [$ref, (int) $this->key['id']]);
            } catch (\PDOException) {
                throw new ApiException('An order with this reference is being created right now. Try again in a minute.', 409);
            }
        }

        try {
            $user = ['id' => 0, 'name' => 'API: ' . $this->key['name'], 'role' => 'api', 'email' => ''];
            $r = Orders::save($in, false, $user);
        } catch (\Throwable $e) {
            if ($ref !== '') {
                Database::execute('DELETE FROM api_order_refs WHERE ref = ? AND order_id = 0', [$ref]);
            }
            throw $e;
        }
        $id = (int) $r['id'];
        Database::execute("UPDATE orders SET source = 'api' WHERE id = ?", [$id]);
        if ($ref !== '') {
            Database::execute('UPDATE api_order_refs SET order_id = ? WHERE ref = ?', [$id, $ref]);
        }
        app_log('orders.create ' . $r['number'] . ' by API key #' . $this->key['id'] . ' "' . $this->key['name'] . '"');
        return ['created' => true] + $this->withLink($id);
    }

    /** POST /checkout-links (and /preview): {reference, items:[{variant_id|sku, quantity}], customer:{phone,name}, discount:{amount|percent}, salesperson} */
    private function checkoutLink(bool $previewOnly): array
    {
        $in = $this->orderInput();          // the same checks as an order: items, customer, discount, salesperson
        $ref = mb_substr(trim((string) ($this->in['reference'] ?? '')), 0, 100);
        if ($ref !== '' && !preg_match('/^[A-Za-z0-9._:#\/-]{1,100}$/', $ref)) {
            throw new ApiException('"reference" may use letters, numbers and . _ - : # / only (up to 100).', 422);
        }
        $d = $in['discount'];
        $disc = ($d['type'] ?? '') === 'amount' ? ['amount' => (float) $d['value']] : (($d['type'] ?? '') === 'percent' ? ['percent' => (float) $d['value']] : []);
        $lines = array_map(static fn($l) => ['variant_id' => (int) $l['variant_id'], 'qty' => (int) $l['qty']], $in['lines']);
        if ($previewOnly) {
            $w = \App\Services\CheckoutLinks::work($lines, $disc);
            return ['can_create' => !$w['problems'], 'problems' => $w['problems'], 'items' => $w['lines'], 'subtotal' => $w['subtotal'] / 100, 'discount' => $w['discount'] / 100, 'total' => $w['total'] / 100];
        }
        $r = \App\Services\CheckoutLinks::create($lines, $disc, Orders::phone10((string) $in['customer']['phone']), (string) $in['customer']['name'], (int) $in['salesperson_id'], $ref, (int) $this->key['id']);
        app_log('checkout link ' . $r['token'] . ' made by API key #' . $this->key['id'] . ($r['created'] ? '' : ' (same reference, not made again)'));
        return $r;
    }

    private function withLink(int $id): array
    {
        $o = $this->order($id);
        PayLinks::ensure();
        $l = PayLinks::info($id);
        $o['payment_link'] = $l ? ['url' => $l['url'], 'amount' => $l['amount'], 'balance_on_delivery' => $l['later'], 'state' => $l['state'],
            'expires_at' => $l['expires_at'], 'whatsapp' => $l['whatsapp']] : null;
        return ['order' => $o];
    }

    /**
     * A key with only "create_orders" may read the payment link (phone, name) of orders made through the API only,
     * and not of an order another key made with its own reference. Keys with "read_orders" may read every order.
     */
    private function ownOrder(int $id): void
    {
        if (in_array('read_orders', $this->key['scope_list'], true)) {
            return;
        }
        self::ensureRefs();
        $src = (string) Database::value('SELECT source FROM orders WHERE id = ?', [$id]);
        $owner = Database::value('SELECT key_id FROM api_order_refs WHERE order_id = ? LIMIT 1', [$id]);
        if ($src !== 'api' || ($owner !== null && $owner !== false && (int) $owner !== (int) $this->key['id'])) {
            throw new ApiException('This key can only see the payment link of orders it made. Reading other orders needs the "read_orders" scope.', 403);
        }
    }

    private function paymentLink(int $id): array
    {
        $o = $this->withLink($id)['order'];
        if ($o['payment_link'] === null) {
            throw new ApiException('This order has no payment link.', 404);
        }
        return ['order_number' => $o['number'], 'payment_status' => $o['payment_status']] + $o['payment_link'];
    }

    // ------------------------------------------------------------------ customers

    private function customerShape(array $c): array
    {
        return [
            'id' => (int) $c['id'], 'first_name' => (string) $c['first_name'], 'last_name' => (string) $c['last_name'],
            'email' => (string) $c['email'], 'phone' => (string) $c['phone'], 'accepts_marketing' => (bool) $c['accepts_marketing'],
            'orders_count' => (int) $c['orders_count'], 'total_spent' => self::money($c['total_spent']), 'reward_points' => (int) $c['reward_points'],
            'created_at' => $c['created_at'], 'updated_at' => $c['updated_at'],
        ];
    }

    private function customers(): array
    {
        [$page, $limit, $off] = $this->paging();
        $where = '1 = 1';
        $args = [];
        $q = trim((string) ($this->in['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
            $where = '(email LIKE ? OR phone LIKE ? OR first_name LIKE ? OR last_name LIKE ?)';
            $args = [$like, $like, $like, $like];
        }
        $total = (int) Database::value("SELECT COUNT(*) FROM customers WHERE $where", $args);
        $rows = Database::all("SELECT id, first_name, last_name, email, phone, accepts_marketing, orders_count, total_spent, reward_points, created_at, updated_at
            FROM customers WHERE $where ORDER BY id DESC LIMIT $limit OFFSET $off", $args);
        return $this->list(array_map([$this, 'customerShape'], $rows), $total, $page, $limit);
    }

    private function customer(int $id): array
    {
        $c = Database::one('SELECT id, first_name, last_name, email, phone, accepts_marketing, orders_count, total_spent, reward_points, created_at, updated_at FROM customers WHERE id = ?', [$id]);
        if (!$c) {
            throw new ApiException('Customer not found.', 404);
        }
        $out = $this->customerShape($c);
        $out['addresses'] = array_map(static fn(array $a): array => [
            'name' => (string) $a['name'], 'phone' => (string) $a['phone'], 'address1' => (string) $a['address1'], 'address2' => (string) $a['address2'],
            'city' => (string) $a['city'], 'state' => (string) $a['state'], 'pincode' => (string) $a['pincode'], 'country' => (string) $a['country'], 'default' => (bool) $a['is_default'],
        ], Database::all('SELECT * FROM customer_addresses WHERE customer_id = ? ORDER BY is_default DESC, id', [$id]));
        return $out;
    }
}
