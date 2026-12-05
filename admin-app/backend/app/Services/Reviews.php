<?php
/**
 * Reviews written on this website (product page "Write a review" and the personal review link /r/CODE).
 *
 * Who wrote it: every review has a mobile number checked by OTP (or a personal link that belongs to one order),
 * and the name comes from our own orders / customers (not typed by the customer). The mobile number and the full
 * name are only shown in Admin > Reviews, never on the website (there: "Priya S.").
 *
 * What shows on the website (decided when the review comes in, the team can change it in Admin > Reviews):
 *   4-5 stars from someone who bought this perfume  -> live at once (setting "auto publish", on by default)
 *   1 star                                          -> hidden + "call this customer"
 *   2 stars                                         -> waits for approval + "call this customer"
 *   everything else (3 stars, no matching order)    -> waits for approval
 *
 * The product's stars (products.rating / rating_count) are always counted from the reviews that are live, so the
 * stars on the page and in Google match the reviews people can read.
 *
 * Tables / columns create themselves the first time.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class Reviews
{
    private const SCHEMA = '1';
    private const LINK_DAYS = 60;
    private const CODE_CHARS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';     // no 0/O, 1/I/L: easy to read in a message
    private const MAX_PHOTOS = 3;
    private const MAX_BODY = 2000;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        self::$ready = true;
        Orders::ensure();
        if (Orders::get('reviews.schema', '') === self::SCHEMA) {
            return;
        }
        $cols = array_column(Database::all('SHOW COLUMNS FROM reviews'), 'Field');
        $add = [
            'phone' => 'ADD COLUMN phone CHAR(10) NULL',
            'customer_id' => 'ADD COLUMN customer_id BIGINT UNSIGNED NULL',
            'order_id' => 'ADD COLUMN order_id BIGINT UNSIGNED NULL',
            'source' => 'ADD COLUMN source VARCHAR(20) NULL',
            'reply' => 'ADD COLUMN reply TEXT NULL',
            'reply_at' => 'ADD COLUMN reply_at DATETIME NULL',
            'needs_call' => 'ADD COLUMN needs_call TINYINT(1) NOT NULL DEFAULT 0',
            'called_at' => 'ADD COLUMN called_at DATETIME NULL',
            'called_by' => 'ADD COLUMN called_by VARCHAR(255) NULL',
            'call_note' => 'ADD COLUMN call_note VARCHAR(500) NULL',
            'ip' => 'ADD COLUMN ip VARCHAR(45) NULL',
            'updated_at' => 'ADD COLUMN updated_at DATETIME NULL',
        ];
        $parts = [];
        foreach ($add as $c => $sql) {
            if (!in_array($c, $cols, true)) {
                $parts[] = $sql;
            }
        }
        if ($parts) {
            Database::execute('ALTER TABLE reviews ' . implode(', ', $parts));
        }
        $keys = array_column(Database::all('SHOW INDEX FROM reviews'), 'Key_name');
        if (!in_array('idx_reviews_phone', $keys, true)) {
            Database::execute('ALTER TABLE reviews ADD KEY idx_reviews_phone (phone, product_id)');
        }
        if (!in_array('idx_reviews_status', $keys, true)) {
            Database::execute('ALTER TABLE reviews ADD KEY idx_reviews_status (status, created_at)');
        }
        Database::execute("CREATE TABLE IF NOT EXISTS review_links (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code CHAR(8) NOT NULL,
            order_id BIGINT UNSIGNED NOT NULL,
            phone CHAR(10) NULL,
            expires_at DATETIME NOT NULL,
            opened_at DATETIME NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_rl_code (code),
            UNIQUE KEY uq_rl_order (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Orders::set('reviews.schema', self::SCHEMA);
    }

    // ------------------------------------------------------------------ settings

    /** "Write a review" button on product pages. */
    public static function formOn(): bool
    {
        return Orders::get('reviews.form', '1') === '1';
    }

    /** 4-5 star reviews from buyers go live without waiting. */
    public static function autoPublish(): bool
    {
        return Orders::get('reviews.auto', '1') === '1';
    }

    public static function settings(): array
    {
        return ['form' => self::formOn(), 'auto' => self::autoPublish(), 'sms_ready' => Sms::ready()];
    }

    public static function saveSettings(array $in): array
    {
        if (array_key_exists('form', $in)) {
            Orders::set('reviews.form', filter_var($in['form'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        }
        if (array_key_exists('auto', $in)) {
            Orders::set('reviews.auto', filter_var($in['auto'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        }
        return self::settings();
    }

    // ------------------------------------------------------------------ helpers

    /** SQL piece: the last 10 digits of a phone column (orders / customers keep "+91 98..." and "98..."). */
    private static function p10(string $col): string
    {
        return "RIGHT(REPLACE(REPLACE(REPLACE($col, ' ', ''), '+', ''), '-', ''), 10)";
    }

    /** The real name for this mobile number: the customer record, else the newest order. */
    public static function nameFor(string $phone): string
    {
        $c = Database::one('SELECT first_name, last_name FROM customers WHERE ' . self::p10('phone') . ' = ? ORDER BY id LIMIT 1', [$phone]);
        $n = trim((string) ($c['first_name'] ?? '') . ' ' . (string) ($c['last_name'] ?? ''));
        if ($n === '') {
            $n = trim((string) Database::value('SELECT ship_name FROM orders WHERE is_draft = 0 AND ' . self::p10('phone') . ' = ? ORDER BY placed_at DESC, id DESC LIMIT 1', [$phone]));
        }
        return mb_substr((string) preg_replace('/\s+/', ' ', $n), 0, 255);
    }

    /** "Priya Shah" -> "Priya S." (what the website shows). */
    public static function shortName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        if (!$parts || $parts[0] === '') {
            return 'Customer';
        }
        $first = mb_convert_case(mb_strtolower($parts[0]), MB_CASE_TITLE);
        $last = count($parts) > 1 ? mb_strtoupper(mb_substr((string) end($parts), 0, 1)) . '.' : '';
        return trim($first . ' ' . $last);
    }

    /** The newest real order of this number that has this product (not cancelled / returned), or null. */
    public static function orderWith(string $phone, int $productId): ?array
    {
        return Database::one("SELECT o.id, o.order_number, o.fulfillment_status FROM orders o JOIN order_items i ON i.order_id = o.id
            WHERE o.is_draft = 0 AND o.fulfillment_status NOT IN ('cancelled','rto') AND i.product_id = ? AND " . self::p10('o.phone') . ' = ?
            ORDER BY o.placed_at DESC, o.id DESC LIMIT 1', [$productId, $phone]);
    }

    private static function clean(string $t, int $max): string
    {
        $t = strip_tags($t);
        $t = (string) preg_replace("/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}]/u", '', $t);
        $t = (string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $t));
        return trim(mb_substr(trim($t), 0, $max));
    }

    /** First decision for a new review (see the top of this file). Returns [status, needs_call]. */
    public static function decide(int $rating, bool $verified): array
    {
        if ($rating <= 1) {
            return ['hidden', 1];
        }
        if ($rating === 2) {
            return ['pending', 1];
        }
        if ($rating >= 4 && $verified && self::autoPublish()) {
            return ['published', 0];
        }
        return ['pending', 0];
    }

    /** Re-count one product's stars from its live reviews. */
    public static function recount(int $productId): void
    {
        $s = Database::one("SELECT COUNT(*) n, AVG(rating) a FROM reviews WHERE product_id = ? AND status = 'published'", [$productId]);
        $n = (int) ($s['n'] ?? 0);
        Database::execute('UPDATE products SET rating = ?, rating_count = ? WHERE id = ?', [$n > 0 ? round((float) $s['a'], 2) : null, $n, $productId]);
        $h = (string) Database::value('SELECT handle FROM products WHERE id = ?', [$productId]);
        if ($h !== '') {
            \App\Core\Cache::forget('store.prod2.' . $h);
        }
    }

    // ------------------------------------------------------------------ photos

    /**
     * Saves up to 3 customer photos (data:image/...;base64 from the page, already made small by the browser).
     * Each is checked and saved again as WebP (this also removes the hidden phone / place data of the camera).
     * @return string[] /uploads/reviews/... paths
     */
    public static function savePhotos(array $list): array
    {
        $out = [];
        foreach (array_slice(array_values($list), 0, self::MAX_PHOTOS) as $d) {
            if (!is_string($d) || !preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=\r\n]+)$#', $d, $m)) {
                throw new ApiException('A photo could not be read. Please use a JPG or PNG photo.', 422);
            }
            $raw = base64_decode($m[2], true);
            if ($raw === false || strlen($raw) > 4 * 1024 * 1024) {
                throw new ApiException('A photo is too big. Please choose a smaller one.', 422);
            }
            $store = new ImageStore();
            $path = $store->saveWebp($raw, 'reviews/' . date('Y-m'), hash('sha256', $raw) . '|' . microtime(true) . '|' . random_int(1, PHP_INT_MAX));
            if ($path === null) {
                throw new ApiException('A photo could not be used. Please choose another photo.', 422);
            }
            $out[] = $path;
        }
        return $out;
    }

    /** Public addresses of a review's photos (old Judge.me ones are full https:// links, ours are /uploads/...). */
    public static function photoUrls(?string $json, int $width = 800): array
    {
        $out = [];
        foreach ((array) (json_decode((string) $json, true) ?: []) as $u) {
            if (!is_string($u)) {
                continue;
            }
            if (str_starts_with($u, 'https://')) {
                $out[] = $u;
            } elseif (preg_match('#^/uploads/reviews/[A-Za-z0-9/_.-]+$#', $u)) {
                $out[] = '/cdn/img/' . substr($u, 9) . '?width=' . $width;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ write a review

    /**
     * Saves one review. $phone is already checked (OTP login or personal link). Same number + same perfume again =
     * the old review is replaced (one review per person per perfume).
     */
    public static function save(string $phone, int $productId, int $rating, string $title, string $body, array $photos, string $source, ?int $linkOrderId = null): array
    {
        self::ensure();
        if (!Database::value("SELECT 1 FROM products WHERE id = ? AND status = 'active'", [$productId])) {
            throw new ApiException('This perfume could not be found.', 404);
        }
        if ($rating < 1 || $rating > 5) {
            throw new ApiException('Please tap the stars to give a rating.', 422);
        }
        $body = self::clean($body, self::MAX_BODY);
        $title = self::clean($title, 120);
        if (mb_strlen($body) < 3) {
            throw new ApiException('Please write a few words about the perfume.', 422);
        }
        $ip = substr(client_ip_bucket(), 0, 45);
        if ((int) Database::value('SELECT COUNT(*) FROM reviews WHERE phone = ? AND created_at > NOW() - INTERVAL 1 DAY', [$phone]) >= 10
            || ($ip !== '' && (int) Database::value('SELECT COUNT(*) FROM reviews WHERE ip = ? AND created_at > NOW() - INTERVAL 1 DAY', [$ip]) >= 25)) {
            throw new ApiException('Too many reviews today. Please try again tomorrow.', 429);
        }

        $order = self::orderWith($phone, $productId);
        if ($order === null && $linkOrderId !== null
            && Database::value('SELECT 1 FROM order_items WHERE order_id = ? AND product_id = ?', [$linkOrderId, $productId])) {
            $order = ['id' => $linkOrderId];
        }
        $verified = $order !== null;
        [$status, $call] = self::decide($rating, $verified);
        $name = self::nameFor($phone);
        $cid = (int) Database::value('SELECT id FROM customers WHERE ' . self::p10('phone') . ' = ? ORDER BY id LIMIT 1', [$phone]);
        $paths = self::savePhotos($photos);

        $row = [
            'product_id' => $productId, 'author' => $name !== '' ? $name : 'Customer', 'rating' => $rating,
            'title' => $title !== '' ? $title : null, 'body' => $body,
            'photos_json' => $paths ? json_encode($paths, JSON_UNESCAPED_SLASHES) : null,
            'is_verified' => $verified ? 1 : 0, 'status' => $status, 'phone' => $phone,
            'customer_id' => $cid > 0 ? $cid : null, 'order_id' => $order !== null ? (int) $order['id'] : null,
            'source' => $source, 'needs_call' => $call, 'ip' => $ip !== '' ? $ip : null, 'updated_at' => date('Y-m-d H:i:s'),
        ];
        $old = Database::one('SELECT id, photos_json FROM reviews WHERE phone = ? AND product_id = ? ORDER BY id DESC LIMIT 1', [$phone, $productId]);
        if ($old) {
            if (!$paths) {
                unset($row['photos_json']);          // no new photos: keep the ones sent before
            }
            $sets = implode(', ', array_map(static fn(string $k): string => "$k = ?", array_keys($row)));
            Database::execute("UPDATE reviews SET $sets, called_at = NULL, called_by = NULL, created_at = NOW() WHERE id = ?", [...array_values($row), (int) $old['id']]);
            $id = (int) $old['id'];
        } else {
            $id = Database::insert('reviews', $row);
        }
        self::recount($productId);
        if ($status === 'published') {          // show it on the product page now (saved pages would show it after ~10 minutes)
            \App\Core\Cache::flush('pages');
            Varnish::purge();
        }
        app_log('review #' . $id . ' (' . $rating . ' stars, ' . $status . ', ' . $source . ') for product #' . $productId);
        return ['id' => $id, 'status' => $status, 'verified' => $verified, 'name' => self::shortName($name), 'updated' => (bool) $old];
    }

    // ------------------------------------------------------------------ "Write a review" on the product page

    /** What the form needs to know: logged in? name? bought it? already reviewed? */
    public static function formState(int $productId): array
    {
        self::ensure();
        $me = CustomerAuth::me();
        $out = ['on' => self::formOn(), 'otp' => Sms::ready(), 'logged_in' => false];
        if ($me === null) {
            return $out;
        }
        $phone = $me['phone'];
        $order = $productId > 0 ? self::orderWith($phone, $productId) : null;
        $mine = $productId > 0 ? Database::one('SELECT rating, title, body FROM reviews WHERE phone = ? AND product_id = ? ORDER BY id DESC LIMIT 1', [$phone, $productId]) : null;
        $name = self::nameFor($phone);
        return array_merge($out, [
            'logged_in' => true,
            'name' => $name !== '' ? $name : 'Customer',
            'phone' => substr($phone, 0, 2) . '****' . substr($phone, -4),
            'bought' => $order !== null,
            'order' => $order['order_number'] ?? '',
            'mine' => $mine ? ['rating' => (int) $mine['rating'], 'title' => (string) $mine['title'], 'body' => (string) $mine['body']] : null,
        ]);
    }

    /** Product page form: needs the OTP login (CustomerAuth, 30 days). */
    public static function submitForm(array $in): array
    {
        if (!self::formOn()) {
            throw new ApiException('Reviews are closed right now.', 403);
        }
        $me = CustomerAuth::me();
        if ($me === null) {
            throw new ApiException('Please verify your mobile number with the OTP first.', 401);
        }
        $pid = (int) Database::value("SELECT id FROM products WHERE handle = ? AND status = 'active'", [strtolower((string) ($in['handle'] ?? ''))]);
        return self::save($me['phone'], $pid, (int) ($in['rating'] ?? 0), (string) ($in['title'] ?? ''), (string) ($in['body'] ?? ''), (array) ($in['photos'] ?? []), 'website');
    }

    // ------------------------------------------------------------------ the personal link /r/CODE

    /** The link of one order (made once, then the same link every time). */
    public static function linkFor(int $orderId): array
    {
        self::ensure();
        $o = Database::one('SELECT id, phone, order_number FROM orders WHERE id = ? AND is_draft = 0', [$orderId]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        $l = Database::one('SELECT code, expires_at FROM review_links WHERE order_id = ?', [$orderId]);
        if ($l && strtotime((string) $l['expires_at']) < time()) {
            Database::execute('UPDATE review_links SET expires_at = ? WHERE order_id = ?', [date('Y-m-d H:i:s', time() + self::LINK_DAYS * 86400), $orderId]);
        }
        if (!$l) {
            $phone = Orders::phone10((string) $o['phone']);
            for ($try = 0; $try < 5 && !$l; $try++) {
                $code = '';
                for ($i = 0; $i < 8; $i++) {
                    $code .= self::CODE_CHARS[random_int(0, strlen(self::CODE_CHARS) - 1)];
                }
                try {
                    Database::insert('review_links', ['code' => $code, 'order_id' => $orderId, 'phone' => preg_match('/^\d{10}$/', $phone) ? $phone : null,
                        'expires_at' => date('Y-m-d H:i:s', time() + self::LINK_DAYS * 86400)]);
                    $l = ['code' => $code];
                } catch (\PDOException $e) {
                    $l = Database::one('SELECT code FROM review_links WHERE order_id = ?', [$orderId]);     // made at the same moment, or the code was taken
                }
            }
        }
        $base = rtrim((string) config('app.url', ''), '/');
        return ['code' => (string) $l['code'], 'url' => $base . '/r/' . $l['code'], 'order' => (string) $o['order_number']];
    }

    private static function link(string $code): array
    {
        self::ensure();
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        $l = strlen($code) === 8 ? Database::one('SELECT * FROM review_links WHERE code = ?', [$code]) : null;
        if (!$l) {
            throw new ApiException('This review link is not valid. Please check the link in your message.', 404);
        }
        if (strtotime((string) $l['expires_at']) < time()) {
            throw new ApiException('This review link has expired. Please WhatsApp us and we will send a new one.', 410);
        }
        $o = Database::one('SELECT id, order_number, phone, placed_at, fulfillment_status FROM orders WHERE id = ? AND is_draft = 0', [(int) $l['order_id']]);
        if (!$o) {
            throw new ApiException('This order could not be found.', 404);
        }
        $phone = (string) ($l['phone'] ?? '') !== '' ? (string) $l['phone'] : Orders::phone10((string) $o['phone']);
        if (!preg_match('/^\d{10}$/', $phone)) {
            throw new ApiException('This order has no mobile number. Please write your review on the perfume page.', 422);
        }
        return [$l, $o, $phone];
    }

    /** What the link page shows: the customer's name and each perfume of the order. */
    public static function linkPage(string $code): array
    {
        [$l, $o, $phone] = self::link($code);
        if ($l['opened_at'] === null) {
            Database::execute('UPDATE review_links SET opened_at = NOW() WHERE id = ?', [(int) $l['id']]);
        }
        $items = [];
        foreach (Database::all("SELECT DISTINCT p.id, p.title, p.handle, p.featured_image FROM order_items i JOIN products p ON p.id = i.product_id
            WHERE i.order_id = ? AND p.status = 'active' ORDER BY p.id", [(int) $o['id']]) as $p) {
            $mine = Database::one('SELECT rating, title, body FROM reviews WHERE phone = ? AND product_id = ? ORDER BY id DESC LIMIT 1', [$phone, (int) $p['id']]);
            $img = (string) $p['featured_image'];
            $items[] = [
                'id' => (int) $p['id'], 'title' => trim((string) preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', (string) $p['title'])),
                'url' => '/products/' . $p['handle'],
                'img' => str_starts_with($img, '/uploads/') ? '/cdn/img/' . substr($img, 9) . '?width=160' : (str_starts_with($img, 'https://') ? $img : ''),
                'mine' => $mine ? ['rating' => (int) $mine['rating'], 'title' => (string) $mine['title'], 'body' => (string) $mine['body']] : null,
            ];
        }
        $name = self::nameFor($phone);
        return [
            'name' => $name !== '' ? (preg_split('/\s+/', $name)[0] ?? $name) : '',
            'order' => (string) $o['order_number'],
            'date' => substr((string) $o['placed_at'], 0, 10),
            'items' => $items,
        ];
    }

    /** The link page sends: {code, reviews: [{product_id, rating, title, body, photos[]}]} (only the rated ones). */
    public static function submitLink(array $in): array
    {
        [$l, $o, $phone] = self::link((string) ($in['code'] ?? ''));
        $list = array_values(array_filter((array) ($in['reviews'] ?? []), static fn($r) => is_array($r) && (int) ($r['rating'] ?? 0) > 0));
        if (!$list) {
            throw new ApiException('Please tap the stars for at least one perfume.', 422);
        }
        $allowed = array_map('intval', array_column(Database::all('SELECT DISTINCT product_id FROM order_items WHERE order_id = ? AND product_id IS NOT NULL', [(int) $o['id']]), 'product_id'));
        $photos = 0;
        foreach ($list as $r) {
            if (!in_array((int) ($r['product_id'] ?? 0), $allowed, true)) {
                throw new ApiException('This perfume is not part of this order.', 422);
            }
            $photos += count((array) ($r['photos'] ?? []));
        }
        if ($photos > 6) {
            throw new ApiException('Up to 6 photos at once, please.', 422);
        }
        $done = [];
        foreach (array_slice($list, 0, 10) as $r) {
            $done[] = self::save($phone, (int) $r['product_id'], (int) $r['rating'], (string) ($r['title'] ?? ''), (string) ($r['body'] ?? ''), (array) ($r['photos'] ?? []), 'link', (int) $o['id']);
        }
        Database::execute('UPDATE review_links SET used_at = NOW() WHERE id = ?', [(int) $l['id']]);
        return ['saved' => count($done), 'reviews' => $done];
    }

    /** Did this order write a review through its link (or from the product page with the same number)? */
    public static function reviewedOrder(int $orderId): bool
    {
        self::ensure();
        return (bool) Database::value('SELECT 1 FROM reviews WHERE order_id = ? LIMIT 1', [$orderId]);
    }

    // ------------------------------------------------------------------ Admin > Reviews

    /** filter: waiting | call | live | hidden | all; stars: 1-5 or 0; q: name / mobile / order / text; photos: 1 */
    public static function adminList(array $in): array
    {
        self::ensure();
        $where = ['1=1'];
        $args = [];
        $f = (string) ($in['filter'] ?? 'waiting');
        if ($f === 'waiting') {
            $where[] = "r.status = 'pending'";
        } elseif ($f === 'call') {
            $where[] = 'r.needs_call = 1 AND r.called_at IS NULL';
        } elseif ($f === 'live') {
            $where[] = "r.status = 'published'";
        } elseif ($f === 'hidden') {
            $where[] = "r.status = 'hidden'";
        }
        $stars = (int) ($in['stars'] ?? 0);
        if ($stars >= 1 && $stars <= 5) {
            $where[] = 'r.rating = ?';
            $args[] = $stars;
        }
        if (!empty($in['photos'])) {
            $where[] = "r.photos_json IS NOT NULL AND r.photos_json <> '[]'";
        }
        $src = (string) ($in['source'] ?? '');
        if ($src === 'judgeme') {
            $where[] = 'r.phone IS NULL';
        } elseif (in_array($src, ['website', 'link'], true)) {
            $where[] = 'r.source = ?';
            $args[] = $src;
        }
        $q = trim((string) ($in['q'] ?? ''));
        if ($q !== '') {
            $digits = preg_replace('/\D/', '', $q) ?? '';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $or = ['r.author LIKE ?', 'r.body LIKE ?', 'p.title LIKE ?', 'o.order_number LIKE ?'];
            array_push($args, $like, $like, $like, $like);
            if (strlen($digits) >= 4) {
                $or[] = 'r.phone LIKE ?';
                $args[] = '%' . $digits . '%';
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        $page = max(1, (int) ($in['page'] ?? 1));
        $per = 30;
        $sqlWhere = implode(' AND ', $where);
        $from = 'FROM reviews r JOIN products p ON p.id = r.product_id LEFT JOIN orders o ON o.id = r.order_id';
        $total = (int) Database::value("SELECT COUNT(*) $from WHERE $sqlWhere", $args);
        $rows = Database::all("SELECT r.*, p.title AS product_title, p.handle, o.order_number $from WHERE $sqlWhere
            ORDER BY (r.needs_call = 1 AND r.called_at IS NULL) DESC, r.created_at DESC, r.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $args);
        return [
            'rows' => array_map([self::class, 'adminRow'], $rows),
            'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $per)),
            'counts' => self::counts(),
        ];
    }

    private static function adminRow(array $r): array
    {
        $phone = (string) ($r['phone'] ?? '');
        return [
            'id' => (int) $r['id'], 'rating' => (int) $r['rating'], 'title' => (string) $r['title'], 'body' => (string) $r['body'],
            'photos' => self::photoUrls($r['photos_json'] ?? null, 400),
            'product' => trim((string) preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', (string) $r['product_title'])), 'handle' => (string) $r['handle'],
            'name' => (string) $r['author'], 'phone' => $phone, 'order' => (string) ($r['order_number'] ?? ''), 'order_id' => (int) ($r['order_id'] ?? 0),
            'verified' => (bool) $r['is_verified'], 'status' => (string) $r['status'],
            'source' => $phone === '' ? 'judgeme' : (string) ($r['source'] ?? 'website'),
            'reply' => (string) ($r['reply'] ?? ''), 'needs_call' => (bool) ($r['needs_call'] ?? 0),
            'called_at' => (string) ($r['called_at'] ?? ''), 'called_by' => (string) ($r['called_by'] ?? ''), 'call_note' => (string) ($r['call_note'] ?? ''),
            'date' => substr((string) $r['created_at'], 0, 16),
        ];
    }

    public static function counts(): array
    {
        self::ensure();
        $c = Database::one("SELECT SUM(status = 'pending') w, SUM(needs_call = 1 AND called_at IS NULL) c, SUM(status = 'published') l, SUM(status = 'hidden') h,
            SUM(created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')) m, AVG(CASE WHEN status = 'published' THEN rating END) a FROM reviews") ?? [];
        $links = Database::one('SELECT COUNT(*) n, SUM(used_at IS NOT NULL) u FROM review_links WHERE created_at > NOW() - INTERVAL 30 DAY') ?? [];
        return [
            'waiting' => (int) ($c['w'] ?? 0), 'call' => (int) ($c['c'] ?? 0), 'live' => (int) ($c['l'] ?? 0), 'hidden' => (int) ($c['h'] ?? 0),
            'month' => (int) ($c['m'] ?? 0), 'avg' => $c['a'] !== null ? round((float) $c['a'], 2) : null,
            'links' => (int) ($links['n'] ?? 0), 'links_used' => (int) ($links['u'] ?? 0),
        ];
    }

    private static function one(int $id): array
    {
        $r = Database::one('SELECT r.*, p.title AS product_title, p.handle, o.order_number FROM reviews r JOIN products p ON p.id = r.product_id LEFT JOIN orders o ON o.id = r.order_id WHERE r.id = ?', [$id]);
        if (!$r) {
            throw new ApiException('Review not found.', 404);
        }
        return $r;
    }

    public static function setStatus(int $id, string $status): array
    {
        self::ensure();
        if (!in_array($status, ['published', 'pending', 'hidden'], true)) {
            throw new ApiException('Unknown status.', 422);
        }
        $r = self::one($id);
        Database::execute('UPDATE reviews SET status = ?, updated_at = NOW() WHERE id = ?', [$status, $id]);
        self::recount((int) $r['product_id']);
        return self::adminRow(self::one($id));
    }

    public static function reply(int $id, string $text): array
    {
        self::ensure();
        self::one($id);
        $text = self::clean($text, 1000);
        Database::execute('UPDATE reviews SET reply = ?, reply_at = ?, updated_at = NOW() WHERE id = ?', [$text !== '' ? $text : null, $text !== '' ? date('Y-m-d H:i:s') : null, $id]);
        $r = self::one($id);
        \App\Core\Cache::forget('store.prod2.' . $r['handle']);
        return self::adminRow($r);
    }

    public static function called(int $id, string $by, string $note, bool $undo = false): array
    {
        self::ensure();
        self::one($id);
        if ($undo) {
            Database::execute('UPDATE reviews SET called_at = NULL, called_by = NULL, call_note = NULL WHERE id = ?', [$id]);
        } else {
            Database::execute('UPDATE reviews SET needs_call = 1, called_at = NOW(), called_by = ?, call_note = ? WHERE id = ?', [mb_substr($by, 0, 255), self::clean($note, 500) ?: null, $id]);
        }
        return self::adminRow(self::one($id));
    }

    public static function delete(int $id): array
    {
        self::ensure();
        $r = self::one($id);
        Database::execute('DELETE FROM reviews WHERE id = ?', [$id]);
        self::recount((int) $r['product_id']);
        return ['deleted' => $id];
    }
}
