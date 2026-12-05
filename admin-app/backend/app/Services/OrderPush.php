<?php
/**
 * OrderPush: "New order" notifications on the owner's phone / computer (Web Push, like the Shopify app).
 *
 *   - Settings > Order notifications: the owner taps "Turn on" on each phone; the browser gives a subscription that is
 *     saved here (push_subs). Owner logins only.
 *   - When a website order is placed (checkout, checkout link) or a payment link is paid, queue() remembers it and,
 *     after the answer reached the customer, run() sends one small encrypted message per phone to Google / Apple /
 *     Mozilla, who deliver it. Nothing is polled, nothing runs in the background, no library: about 1 KB per phone.
 *   - VAPID keys (the shop's push identity) are made once and kept in site_settings (the private key encrypted).
 *   - A phone that unsubscribed (410 / 404) is removed. A failed send is tried again 2 more times, then dropped.
 *     The order itself never waits for this and never fails because of it.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;
use App\Core\Secret;

final class OrderPush
{
    private const TICK_SECONDS = 60;
    private const MAX_TRIES = 3;
    /** SubjectPublicKeyInfo prefix of a P-256 public key (then 65 bytes: 04 || X || Y). */
    private const P256_SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    private static bool $kick = false;
    private static bool $ready = false;
    /** Tests can replace the sender: fn(string $url, array $headers, string $body): int (HTTP status) */
    public static $http = null;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        self::$ready = true;
        Database::execute("CREATE TABLE IF NOT EXISTS push_subs (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            endpoint VARCHAR(700) NOT NULL,
            p256dh VARCHAR(120) NOT NULL,
            auth VARCHAR(40) NOT NULL,
            device VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_ok DATETIME NULL,
            PRIMARY KEY (id), UNIQUE KEY uq_push_ep (endpoint(255)), KEY idx_push_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS push_queue (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'web',
            status VARCHAR(10) NOT NULL DEFAULT 'queued',
            tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id), UNIQUE KEY uq_pq_order (order_id), KEY idx_pq_status (status, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    // ------------------------------------------------------------------ keys

    /** The public VAPID key (base64url, 65 bytes raw) the browser needs to subscribe. Made once. */
    public static function publicKey(): string
    {
        return self::keys()['pub'];
    }

    /** @return array{pub:string, pem:string} */
    private static function keys(): array
    {
        $saved = json_decode(Orders::get('push.vapid', ''), true);
        if (is_array($saved) && !empty($saved['pub']) && !empty($saved['key'])) {
            $pem = Secret::decrypt((string) $saved['key']);
            if ($pem !== '') {
                return ['pub' => (string) $saved['pub'], 'pem' => $pem];
            }
        }
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($k === false || !openssl_pkey_export($k, $pem)) {
            throw new ApiException('This server cannot make notification keys (OpenSSL).', 500);
        }
        $pub = self::b64(self::rawPublic($k));
        Orders::set('push.vapid', json_encode(['pub' => $pub, 'key' => Secret::encrypt($pem)]));
        return ['pub' => $pub, 'pem' => $pem];
    }

    private static function rawPublic($key): string
    {
        $d = openssl_pkey_get_details($key);
        return "\x04" . str_pad((string) $d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad((string) $d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }

    // ------------------------------------------------------------------ phones

    public static function subscribe(int $userId, array $in): array
    {
        self::ensure();
        $ep = (string) ($in['endpoint'] ?? '');
        $p = (string) ($in['keys']['p256dh'] ?? $in['p256dh'] ?? '');
        $a = (string) ($in['keys']['auth'] ?? $in['auth'] ?? '');
        if (!preg_match('#^https://[a-z0-9.\-]+(:\d+)?/#i', $ep) || strlen($ep) > 700
            || strlen(self::unb64($p)) !== 65 || strlen(self::unb64($a)) !== 16) {
            throw new ApiException('This browser gave a notification address we cannot use.', 422);
        }
        $dev = mb_substr(trim((string) ($in['device'] ?? '')), 0, 120);
        Database::execute('INSERT INTO push_subs (user_id, endpoint, p256dh, auth, device) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth), device = VALUES(device)',
            [$userId, $ep, $p, $a, $dev]);
        return self::devices($userId);
    }

    public static function unsubscribe(int $userId, string $endpoint): array
    {
        self::ensure();
        Database::execute('DELETE FROM push_subs WHERE user_id = ? AND endpoint = ?', [$userId, $endpoint]);
        return self::devices($userId);
    }

    public static function removeDevice(int $userId, int $id): array
    {
        self::ensure();
        Database::execute('DELETE FROM push_subs WHERE user_id = ? AND id = ?', [$userId, $id]);
        return self::devices($userId);
    }

    /** @return array{devices:list<array{id:int,device:string,since:string,last_ok:string,endpoint_end:string}>} */
    public static function devices(int $userId): array
    {
        self::ensure();
        return ['devices' => array_map(static fn($r) => ['id' => (int) $r['id'], 'device' => (string) $r['device'], 'since' => (string) $r['created_at'],
            'last_ok' => (string) ($r['last_ok'] ?? ''), 'endpoint_end' => substr((string) $r['endpoint'], -24)],
            Database::all('SELECT * FROM push_subs WHERE user_id = ? ORDER BY id DESC', [$userId]))];
    }

    /** A test notification to this owner's phones. */
    public static function test(int $userId): array
    {
        self::ensure();
        $subs = Database::all('SELECT * FROM push_subs WHERE user_id = ?', [$userId]);
        if (!$subs) {
            throw new ApiException('No phone is turned on yet. Tap "Turn on for this phone" first.', 422);
        }
        $ok = 0;
        foreach ($subs as $s) {
            $ok += self::deliver($s, ['title' => '🔔 Notifications work', 'body' => 'New orders will show here like this.', 'url' => '/admin/orders/index.html', 'tag' => 'tm-test', 'say' => ['total' => 2200, 'city' => 'Surat', 'pay' => 'paid']]) ? 1 : 0;
        }
        return ['sent' => $ok, 'phones' => count($subs)];
    }

    // ------------------------------------------------------------------ orders

    /** An order was placed / paid: remember to tell the phones (once per order). kind: web | link. Never throws. */
    public static function queue(int $orderId, string $kind = 'web', string $gateway = ''): void
    {
        if ($gateway === 'test') {
            return;
        }
        try {
            self::ensure();
            if (!(int) Database::value('SELECT COUNT(*) FROM push_subs')) {
                return;                                                   // nobody turned it on: nothing to do
            }
            Database::execute("INSERT IGNORE INTO push_queue (order_id, kind) VALUES (?, ?)", [$orderId, $kind === 'link' ? 'link' : 'web']);
            self::$kick = true;
        } catch (\Throwable $e) {
            app_log('order push queue: ' . $e->getMessage());
        }
    }

    /** Something was queued in this request (ShipAsk): send it at the end of the request. */
    public static function kick(): void
    {
        self::$kick = true;
    }

    /** One message to every phone of one admin login. @return int phones that accepted it */
    public static function sendTo(int $userId, array $msg): int
    {
        self::ensure();
        $ok = 0;
        foreach (Database::all('SELECT s.* FROM push_subs s JOIN admin_users u ON u.id = s.user_id WHERE s.user_id = ? AND u.active = 1', [$userId]) as $s) {
            $ok += self::deliver($s, $msg) ? 1 : 0;
        }
        return $ok;
    }

    /** End of requests: sends what is queued. Does nothing unless an order was just queued or a minute passed. */
    public static function tick(): void
    {
        $file = STORAGE_PATH . '/cache/push.tick';
        $last = @filemtime($file) ?: 0;
        if (!self::$kick && $last > time() - self::TICK_SECONDS) {
            return;
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @touch($file);
        try {
            self::ensure();
            $orders = (int) Database::value("SELECT COUNT(*) FROM push_queue WHERE status IN ('queued','failed')");
            $ship = ShipAsk::pending();
            if (!$orders && !$ship) {
                return;
            }
            if (function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') {
                @fastcgi_finish_request();
            }
            if ($orders) {
                self::run(10);
            }
            if ($ship) {
                ShipAsk::run(10);                 // "tap OK to send the AWB" for the person who created a team order
            }
        } catch (\Throwable $e) {
            app_log('order push tick: ' . $e->getMessage());
        }
    }

    public static function run(int $limit = 10): array
    {
        self::ensure();
        $out = ['sent' => 0, 'failed' => 0];
        $subs = Database::all('SELECT s.* FROM push_subs s JOIN admin_users u ON u.id = s.user_id WHERE u.role = ? AND u.active = 1', ['owner']);
        $rows = Database::all("SELECT * FROM push_queue WHERE status = 'queued'
            OR (status = 'failed' AND tries < ? AND updated_at < NOW() - INTERVAL 2 MINUTE) ORDER BY id LIMIT " . max(1, $limit), [self::MAX_TRIES]);
        foreach ($rows as $q) {
            if (Database::execute("UPDATE push_queue SET status = 'sending', tries = tries + 1 WHERE id = ? AND status = ?", [(int) $q['id'], (string) $q['status']]) === 0) {
                continue;
            }
            $o = Database::one('SELECT id, order_number, total, payment_method, ship_city, ship_name, amount_paid FROM orders WHERE id = ?', [(int) $q['order_id']]);
            if (!$o || !$subs) {
                Database::execute("UPDATE push_queue SET status = 'done' WHERE id = ?", [(int) $q['id']]);
                continue;
            }
            $msg = self::message($o, (string) $q['kind']);
            $any = false;
            foreach ($subs as $s) {
                $any = self::deliver($s, $msg) || $any;
            }
            Database::execute('UPDATE push_queue SET status = ? WHERE id = ?', [$any ? 'done' : 'failed', (int) $q['id']]);
            $any ? $out['sent']++ : $out['failed']++;
        }
        if (random_int(1, 200) === 1) {
            Database::execute('DELETE FROM push_queue WHERE created_at < NOW() - INTERVAL 7 DAY');
        }
        return $out;
    }

    /** The text of a "new order" notification. */
    public static function message(array $o, string $kind): array
    {
        $rs = '₹' . number_format((float) $o['total'], 0, '.', ',');
        $cod = (string) $o['payment_method'] === 'cod';
        $how = $kind === 'link' ? 'Payment link paid' : ($cod ? 'COD' : 'Paid online');
        $first = trim(explode(' ', trim((string) $o['ship_name']))[0] ?? '');
        $body = $how . ($first !== '' ? ' · ' . $first : '') . ((string) $o['ship_city'] !== '' ? ' · ' . $o['ship_city'] : '');
        return ['title' => '🛍️ New order ' . $o['order_number'] . ' · ' . $rs, 'body' => $body,
            'url' => '/admin/orders/view.html?id=' . (int) $o['id'], 'tag' => 'tm-order-' . (int) $o['id'],
            // for the sound + spoken "new order" when the admin is open (assets/order-sound.js)
            'say' => ['total' => (int) round((float) $o['total']), 'city' => (string) $o['ship_city'], 'pay' => $kind === 'link' ? 'link' : ($cod ? 'cod' : 'paid')]];
    }

    // ------------------------------------------------------------------ Web Push (RFC 8291 aes128gcm + RFC 8292 VAPID)

    /** Sends one notification to one phone. true = accepted by the push service. */
    private static function deliver(array $s, array $msg): bool
    {
        try {
            $ep = (string) $s['endpoint'];
            $body = self::encrypt(json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::unb64((string) $s['p256dh']), self::unb64((string) $s['auth']));
            $k = self::keys();
            $origin = (string) parse_url($ep, PHP_URL_SCHEME) . '://' . (string) parse_url($ep, PHP_URL_HOST);
            $site = rtrim((string) config('app.url', ''), '/');
            $jwt = self::jwt(['aud' => $origin, 'exp' => time() + 43200, 'sub' => $site !== '' && str_starts_with($site, 'https://') ? $site : 'https://tmperfumehouse.com'], $k['pem']);
            $headers = ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: high',
                'Topic: ' . substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $msg['tag']) ?? 'tm', 0, 32),
                'Authorization: vapid t=' . $jwt . ', k=' . $k['pub']];
            $code = self::$http ? (int) (self::$http)($ep, $headers, $body) : self::post($ep, $headers, $body);
            if ($code === 404 || $code === 410) {
                Database::execute('DELETE FROM push_subs WHERE id = ?', [(int) $s['id']]);   // the phone turned it off
                return false;
            }
            if ($code >= 200 && $code < 300) {
                Database::execute('UPDATE push_subs SET last_ok = NOW() WHERE id = ?', [(int) $s['id']]);
                return true;
            }
            app_log('order push: ' . $code . ' from ' . (string) parse_url($ep, PHP_URL_HOST));
        } catch (\Throwable $e) {
            app_log('order push send: ' . $e->getMessage());
        }
        return false;
    }

    private static function post(string $url, array $headers, string $body): int
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code;
    }

    /** RFC 8291: the message, encrypted for this one browser (only it can read it). */
    public static function encrypt(string $plain, string $uaPublic, string $authSecret): string
    {
        $eph = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $asPublic = self::rawPublic($eph);
        $peer = openssl_pkey_get_public(self::pem($uaPublic));
        $ecdh = openssl_pkey_derive($peer, $eph, 32);
        if ($ecdh === false) {
            throw new \RuntimeException('key agreement failed');
        }
        $prkKey = hash_hmac('sha256', $ecdh, $authSecret, true);
        $ikm = substr(hash_hmac('sha256', "WebPush: info\0" . $uaPublic . $asPublic . "\x01", $prkKey, true), 0, 32);
        $salt = random_bytes(16);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
        $tag = '';
        $ct = openssl_encrypt($plain . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ct === false) {
            throw new \RuntimeException('encryption failed');
        }
        return $salt . pack('N', 4096) . chr(65) . $asPublic . $ct . $tag;
    }

    /** RFC 8292: a short signed note saying this push really comes from this shop. */
    private static function jwt(array $claims, string $pem): string
    {
        $data = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));
        if (!openssl_sign($data, $der, $pem, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('signing failed');
        }
        return $data . '.' . self::b64(self::derToRaw($der));
    }

    /** ECDSA signature: DER (what OpenSSL gives) -> r||s, 64 bytes (what JWT wants). */
    private static function derToRaw(string $der): string
    {
        $o = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7f : 0);
        $rl = ord($der[$o + 1]);
        $r = substr($der, $o + 2, $rl);
        $o += 2 + $rl;
        $sl = ord($der[$o + 1]);
        $s = substr($der, $o + 2, $sl);
        $fix = static fn(string $x): string => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
        return $fix($r) . $fix($s);
    }

    private static function pem(string $raw65): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::P256_SPKI) . $raw65), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }
}
