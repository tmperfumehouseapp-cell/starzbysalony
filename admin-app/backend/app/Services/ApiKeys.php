<?php
/**
 * ApiKeys: keys the owner gives to other companies (courier, ERP, marketing tool ...) so they can use the store's API.
 *
 *   Settings > API keys: create a key, tick what it may do (scopes), copy it ONCE, pause or delete it later.
 *   The key itself is never stored: only its SHA-256 fingerprint and its first characters (to recognise it in the list).
 *   Every call is written to api_requests (kept 30 days), so the owner can see who used what.
 *
 * The tables create themselves the first time (no SQL to run).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class ApiKeys
{
    private const SCHEMA = '2';
    public const PREFIX = 'tmph_';
    public const MAX_KEYS = 50;
    public const RATE_PER_MIN = 120;          // calls per minute per key

    /** scope => [label, what it allows]. The order here is the order on the admin page. */
    public const SCOPES = [
        'read_products'    => ['Products: read',     'List products with variants, prices, stock, pictures, tags and metafields.'],
        'write_products'   => ['Products: edit',     'Change a variant\'s price, compare-at price, stock or SKU, and a product\'s status.'],
        'read_collections' => ['Collections: read',  'List collections and the products in each.'],
        'read_orders'      => ['Orders: read',       'List orders with items, totals, payment and shipping address.'],
        'write_orders'     => ['Orders: edit',       'Update shipping: status (packed / shipped / delivered / RTO), courier, AWB, tracking link.'],
        'create_orders'    => ['Orders: create',     'Create new orders (COD, paid, pay later or payment link) at your catalogue prices, check the total first, list salespeople, get the payment link. Cannot change prices.'],
        'read_customers'   => ['Customers: read',    'List customers with phone, email and order count.'],
        'customer_login'   => ['Customers: app login', 'For a shop app: send and check the OTP of a customer, then show that customer\'s own orders and saved addresses and let them write a review.'],
    ];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        if (Orders::get('apikeys.schema', '') !== self::SCHEMA) {
            Database::execute("CREATE TABLE IF NOT EXISTS api_keys (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(100) NOT NULL,
                note VARCHAR(500) NULL,
                key_start VARCHAR(16) NOT NULL,
                key_hash CHAR(64) NOT NULL,
                scopes VARCHAR(1000) NOT NULL DEFAULT '',
                status VARCHAR(10) NOT NULL DEFAULT 'active',
                expires_at DATETIME NULL,
                last_used_at DATETIME NULL,
                last_ip VARCHAR(45) NULL,
                uses INT UNSIGNED NOT NULL DEFAULT 0,
                created_by VARCHAR(150) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_apikey_hash (key_hash)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Database::execute("CREATE TABLE IF NOT EXISTS api_requests (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                key_id INT UNSIGNED NOT NULL,
                method VARCHAR(8) NOT NULL,
                path VARCHAR(300) NOT NULL,
                status SMALLINT UNSIGNED NOT NULL,
                ip VARCHAR(45) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_apireq_key (key_id, created_at),
                KEY idx_apireq_time (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            if (Database::one("SHOW COLUMNS FROM api_keys LIKE 'rate_per_min'") === null) {
                // calls per minute for this key (empty = RATE_PER_MIN). Owner, 26 Nov: HRMS shares one key between ~55 salespeople.
                Database::execute('ALTER TABLE api_keys ADD COLUMN rate_per_min SMALLINT UNSIGNED NULL AFTER scopes');
            }
            Orders::set('apikeys.schema', self::SCHEMA);
        }
        self::$ready = true;
    }

    /** Only known scopes, in the standard order. */
    public static function cleanScopes(mixed $in): array
    {
        $in = is_array($in) ? array_map('strval', $in) : [];
        return array_values(array_filter(array_keys(self::SCOPES), static fn(string $s): bool => in_array($s, $in, true)));
    }

    public static function list(): array
    {
        self::ensure();
        $rows = Database::all('SELECT k.*, (SELECT COUNT(*) FROM api_requests r WHERE r.key_id = k.id AND r.created_at > NOW() - INTERVAL 1 DAY) AS today
            FROM api_keys k ORDER BY k.id DESC');
        return array_map([self::class, 'shape'], $rows);
    }

    private static function shape(array $r): array
    {
        $expired = $r['expires_at'] !== null && strtotime((string) $r['expires_at']) < time();
        return [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'note' => (string) ($r['note'] ?? ''),
            'start' => (string) $r['key_start'],
            'scopes' => array_values(array_filter(explode(',', (string) $r['scopes']))),
            'status' => $expired && $r['status'] === 'active' ? 'expired' : (string) $r['status'],
            'expires_at' => $r['expires_at'], 'last_used_at' => $r['last_used_at'], 'last_ip' => $r['last_ip'],
            'uses' => (int) $r['uses'], 'today' => (int) ($r['today'] ?? 0), 'rate' => self::rate($r),
            'created_by' => (string) ($r['created_by'] ?? ''), 'created_at' => (string) $r['created_at'],
        ];
    }

    /** Validated name / note / scopes / expiry from the admin form. */
    private static function fields(array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new ApiException('Write a name for this key (who uses it), up to 100 letters.', 422);
        }
        $scopes = self::cleanScopes($in['scopes'] ?? []);
        if (!$scopes) {
            throw new ApiException('Tick at least one thing this key may do.', 422);
        }
        $days = (int) ($in['days'] ?? 0);
        if (!in_array($days, [0, 7, 30, 90, 180, 365], true)) {
            throw new ApiException('Choose when the key stops working.', 422);
        }
        $rate = (int) ($in['rate'] ?? self::RATE_PER_MIN);
        if ($rate < 30 || $rate > 1000) {
            throw new ApiException('Calls per minute: between 30 and 1000.', 422);
        }
        return [
            'name' => $name, 'rate' => $rate,
            'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 500) ?: null,
            'scopes' => implode(',', $scopes),
            'days' => $days,
        ];
    }

    /** New key. The full key is returned only here, once. */
    public static function create(array $in, string $by): array
    {
        self::ensure();
        $f = self::fields($in);
        if ((int) Database::value('SELECT COUNT(*) FROM api_keys') >= self::MAX_KEYS) {
            throw new ApiException('You have ' . self::MAX_KEYS . ' keys. Delete an old one first.', 409);
        }
        $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $secret = '';
        for ($i = 0; $i < 40; $i++) {
            $secret .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $key = self::PREFIX . $secret;
        $id = Database::insert('api_keys', [
            'name' => $f['name'], 'note' => $f['note'], 'scopes' => $f['scopes'], 'rate_per_min' => $f['rate'],
            'key_start' => substr($key, 0, 12), 'key_hash' => hash('sha256', $key),
            'expires_at' => $f['days'] ? date('Y-m-d H:i:s', time() + $f['days'] * 86400) : null,
            'created_by' => mb_substr($by, 0, 150) ?: null,
        ]);
        app_log('API key #' . $id . ' "' . $f['name'] . '" created by ' . $by);
        return ['key' => $key, 'item' => self::get($id)];
    }

    /** Change name / note / scopes / expiry (the key itself stays the same). */
    public static function update(int $id, array $in): array
    {
        self::ensure();
        self::get($id);
        $f = self::fields($in);
        $set = ['name = ?', 'note = ?', 'scopes = ?', 'rate_per_min = ?'];
        $args = [$f['name'], $f['note'], $f['scopes'], $f['rate']];
        if (array_key_exists('days', $in) && ($in['days'] ?? '') !== 'keep') {
            $set[] = 'expires_at = ?';
            $args[] = $f['days'] ? date('Y-m-d H:i:s', time() + $f['days'] * 86400) : null;
        }
        $args[] = $id;
        Database::execute('UPDATE api_keys SET ' . implode(', ', $set) . ' WHERE id = ?', $args);
        return self::get($id);
    }

    public static function setActive(int $id, bool $on): array
    {
        self::ensure();
        self::get($id);
        Database::execute('UPDATE api_keys SET status = ? WHERE id = ?', [$on ? 'active' : 'paused', $id]);
        return self::get($id);
    }

    public static function delete(int $id): void
    {
        self::ensure();
        $k = self::get($id);
        Database::execute('DELETE FROM api_requests WHERE key_id = ?', [$id]);
        Database::execute('DELETE FROM api_keys WHERE id = ?', [$id]);
        app_log('API key #' . $id . ' "' . $k['name'] . '" deleted');
    }

    public static function get(int $id): array
    {
        $r = Database::one('SELECT k.*, (SELECT COUNT(*) FROM api_requests r WHERE r.key_id = k.id AND r.created_at > NOW() - INTERVAL 1 DAY) AS today FROM api_keys k WHERE k.id = ?', [$id]);
        if (!$r) {
            throw new ApiException('Key not found.', 404);
        }
        return self::shape($r);
    }

    /** The last calls made with one key (newest first). */
    public static function log(int $id): array
    {
        self::ensure();
        self::get($id);
        return array_map(static fn(array $r): array => [
            'at' => (string) $r['created_at'], 'method' => (string) $r['method'], 'path' => (string) $r['path'],
            'status' => (int) $r['status'], 'ip' => (string) $r['ip'],
        ], Database::all('SELECT created_at, method, path, status, ip FROM api_requests WHERE key_id = ? ORDER BY id DESC LIMIT 100', [$id]));
    }

    // ------------------------------------------------------------------ used by the public API

    /** The key row for a key sent by another company, or null. Paused / expired keys are refused with a reason. */
    /** Calls per minute allowed for this key row. */
    private static function rate(array $r): int
    {
        $n = (int) ($r['rate_per_min'] ?? 0);
        return $n > 0 ? $n : self::RATE_PER_MIN;
    }

    public static function check(string $key): array
    {
        self::ensure();
        if (!str_starts_with($key, self::PREFIX) || strlen($key) !== strlen(self::PREFIX) + 40) {
            throw new ApiException('Invalid API key.', 401);
        }
        $r = Database::one('SELECT * FROM api_keys WHERE key_hash = ?', [hash('sha256', $key)]);
        if (!$r || !hash_equals((string) $r['key_hash'], hash('sha256', $key))) {
            throw new ApiException('Invalid API key.', 401);
        }
        if ($r['status'] !== 'active') {
            throw new ApiException('This API key is paused. Ask the store owner.', 403);
        }
        if ($r['expires_at'] !== null && strtotime((string) $r['expires_at']) < time()) {
            throw new ApiException('This API key has expired. Ask the store owner for a new one.', 403);
        }
        $recent = (int) Database::value('SELECT COUNT(*) FROM api_requests WHERE key_id = ? AND created_at > NOW() - INTERVAL 1 MINUTE', [(int) $r['id']]);
        $limit = self::rate($r);
        if ($recent >= $limit) {
            header('Retry-After: 60');
            throw new ApiException('Too many requests: up to ' . $limit . ' per minute for this key. Wait a minute and try again (the owner can raise it in Settings > API keys).', 429);
        }
        $r['scope_list'] = array_values(array_filter(explode(',', (string) $r['scopes'])));
        return $r;
    }

    /** Writes one line in the key's history and updates "last used". Old lines (30+ days) are cleared now and then. */
    public static function record(int $keyId, string $method, string $path, int $status, string $ip): void
    {
        try {
            Database::insert('api_requests', ['key_id' => $keyId, 'method' => substr($method, 0, 8), 'path' => mb_substr($path, 0, 300), 'status' => $status, 'ip' => substr($ip, 0, 45) ?: null]);
            Database::execute('UPDATE api_keys SET last_used_at = NOW(), last_ip = ?, uses = uses + 1 WHERE id = ?', [substr($ip, 0, 45) ?: null, $keyId]);
            if (random_int(1, 200) === 1) {
                Database::execute('DELETE FROM api_requests WHERE created_at < NOW() - INTERVAL 30 DAY');
            }
        } catch (\Throwable $e) {
            app_log('API key log: ' . $e->getMessage());
        }
    }
}
