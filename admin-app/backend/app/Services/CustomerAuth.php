<?php
/**
 * CustomerAuth: customers log in to "My account" with their mobile number and a one-time code (OTP).
 *
 * Safety:
 *   - the code is 6 digits, works for 10 minutes, only once, and only 5 wrong tries (then a new code is needed)
 *   - only a keyed fingerprint (HMAC) of the code is saved, never the code itself
 *   - sending is limited: 1 code per 30 seconds, 5 per hour and 10 per day per number, 15 per hour and 40 per day per internet address
 *   - checking is limited: 25 wrong codes per hour per internet address
 *   - the login is a random 256-bit cookie (HttpOnly, Secure, SameSite=Lax); only its SHA-256 is saved; 30 days;
 *     logging out (or "log out everywhere") deletes it on the server
 *   - customers only ever see orders placed with their own mobile number
 *
 * Tables create themselves the first time.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class CustomerAuth
{
    private const SCHEMA = '1';
    public const COOKIE = 'tm_cust';
    private const DAYS = 30;
    private const CODE_MINUTES = 10;
    private const MAX_TRIES = 5;

    private static bool $ready = false;
    private static ?array $me = null;
    private static bool $meLoaded = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Orders::ensure();
        if (Orders::get('custauth.schema', '') !== self::SCHEMA) {
            Database::execute("CREATE TABLE IF NOT EXISTS customer_otps (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                phone CHAR(10) NOT NULL,
                code_hash CHAR(64) NOT NULL,
                tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
                ip VARCHAR(45) NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_otp_phone (phone, created_at),
                KEY idx_otp_ip (ip, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Database::execute("CREATE TABLE IF NOT EXISTS customer_sessions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                token_hash CHAR(64) NOT NULL,
                customer_id BIGINT UNSIGNED NOT NULL,
                phone CHAR(10) NOT NULL,
                ip VARCHAR(45) NULL,
                agent VARCHAR(255) NULL,
                expires_at DATETIME NOT NULL,
                last_seen DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_cs_token (token_hash),
                KEY idx_cs_customer (customer_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Database::execute("CREATE TABLE IF NOT EXISTS customer_login_fails (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                ip VARCHAR(45) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_clf_ip (ip, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Orders::set('custauth.schema', self::SCHEMA);
        }
        self::$ready = true;
    }

    public static function enabled(): bool
    {
        return Orders::get('accounts.enabled', '0') === '1';
    }

    /** Codes can be sent / checked: My account login is on, or the checkout asks for an OTP. */
    public static function otpOpen(): bool
    {
        return self::enabled() || Checkout::otpMode() !== 'off' || OfferLock::on() || Reviews::formOn();
    }

    /**
     * This browser verified THIS mobile number by OTP in the last $days days (checkout: 30, same as the login).
     * Server side check: the checkout refuses an order whose number was not verified here.
     */
    public static function verifiedFor(string $phone10, int $days = self::DAYS): bool
    {
        $me = self::me();
        return $me !== null && $phone10 !== '' && hash_equals($me['phone'], $phone10)
            && strtotime((string) $me['created']) > time() - $days * 86400;
    }

    private static function ip(): string
    {
        return substr(client_ip_bucket(), 0, 45);
    }

    public static function phone(string $raw): string
    {
        $p = Orders::phone10($raw);
        if (!preg_match('/^[6-9]\d{9}$/', $p)) {
            throw new ApiException('Enter your 10 digit mobile number.', 422);
        }
        return $p;
    }

    private static function codeHash(string $phone, string $code, int $id): string
    {
        return hash_hmac('sha256', $id . '|' . $phone . '|' . $code, \App\Core\Secret::hmacKey());
    }

    // ------------------------------------------------------------------ 1. send the code

    /** Returns seconds until a new code may be asked for. */
    /** True while the shop API (a key with "customer_login") calls: the app's server asks for many customers from one address,
     *  so the limits per network address are skipped (the limits per mobile number stay). */
    public static bool $apiCall = false;

    public static function sendCode(string $rawPhone): array
    {
        self::ensure();
        if (!self::otpOpen()) {
            throw new ApiException('Login is not open yet. Please contact us on WhatsApp.', 503);
        }
        $phone = self::phone($rawPhone);
        $ip = self::$apiCall ? '' : self::ip();
        $last = Database::one('SELECT created_at FROM customer_otps WHERE phone = ? ORDER BY id DESC LIMIT 1', [$phone]);
        if ($last && strtotime((string) $last['created_at']) > time() - 30) {
            $wait = 30 - (time() - strtotime((string) $last['created_at']));
            throw new ApiException('Please wait ' . max(1, $wait) . ' seconds before asking for a new OTP.', 429);
        }
        if ((int) Database::value('SELECT COUNT(*) FROM customer_otps WHERE phone = ? AND created_at > NOW() - INTERVAL 1 HOUR', [$phone]) >= 5) {
            throw new ApiException('Too many OTPs for this number. Please try again after an hour.', 429);
        }
        // a day cap too, so nobody can keep guessing codes for one number day after day (10 codes x 5 tries a day at most)
        if ((int) Database::value('SELECT COUNT(*) FROM customer_otps WHERE phone = ? AND created_at > NOW() - INTERVAL 1 DAY', [$phone]) >= 10) {
            throw new ApiException('Too many OTPs for this number today. Please try again tomorrow or WhatsApp us.', 429);
        }
        if ($ip !== '' && ((int) Database::value('SELECT COUNT(*) FROM customer_otps WHERE ip = ? AND created_at > NOW() - INTERVAL 1 HOUR', [$ip]) >= 15
            || (int) Database::value('SELECT COUNT(*) FROM customer_otps WHERE ip = ? AND created_at > NOW() - INTERVAL 1 DAY', [$ip]) >= 40)) {
            throw new ApiException('Too many OTPs from this network. Please try again later.', 429);
        }
        $code = (string) random_int(100000, 999999);
        // old codes for this number stop working
        Database::execute('UPDATE customer_otps SET used_at = NOW() WHERE phone = ? AND used_at IS NULL', [$phone]);
        $id = Database::insert('customer_otps', ['phone' => $phone, 'code_hash' => str_repeat('0', 64), 'ip' => $ip ?: null, 'expires_at' => date('Y-m-d H:i:s', time() + self::CODE_MINUTES * 60)]);
        Database::execute('UPDATE customer_otps SET code_hash = ? WHERE id = ?', [self::codeHash($phone, $code, $id), $id]);
        try {
            Sms::sendOtp($phone, $code);
        } catch (ApiException $e) {
            Database::execute('DELETE FROM customer_otps WHERE id = ?', [$id]);       // not sent: does not count
            throw $e;
        }
        if (random_int(1, 50) === 1) {
            Database::execute('DELETE FROM customer_otps WHERE created_at < NOW() - INTERVAL 2 DAY');
            Database::execute('DELETE FROM customer_login_fails WHERE created_at < NOW() - INTERVAL 2 DAY');
            Database::execute('DELETE FROM customer_sessions WHERE expires_at < NOW()');
        }
        return ['sent' => true, 'phone' => '******' . substr($phone, -4), 'wait' => 30];
    }

    // ------------------------------------------------------------------ 2. check the code, log in

    public static function verify(string $rawPhone, string $code): array
    {
        self::ensure();
        if (!self::otpOpen()) {
            throw new ApiException('Login is not open yet. Please contact us on WhatsApp.', 503);
        }
        $phone = self::phone($rawPhone);
        $ip = self::$apiCall ? '' : self::ip();
        if ($ip !== '' && (int) Database::value('SELECT COUNT(*) FROM customer_login_fails WHERE ip = ? AND created_at > NOW() - INTERVAL 1 HOUR', [$ip]) >= 25) {
            throw new ApiException('Too many wrong OTPs. Please try again after an hour.', 429);
        }
        $code = preg_replace('/\D/', '', $code) ?? '';
        $otp = Database::one('SELECT * FROM customer_otps WHERE phone = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1', [$phone]);
        if (!$otp || strtotime((string) $otp['expires_at']) < time()) {
            throw new ApiException('This OTP has expired. Tap "Resend OTP".', 422);
        }
        if ((int) $otp['tries'] >= self::MAX_TRIES) {
            throw new ApiException('Too many wrong tries. Tap "Resend OTP" for a new one.', 429);
        }
        // count the try first (two requests at the same moment cannot both get extra tries)
        Database::execute('UPDATE customer_otps SET tries = tries + 1 WHERE id = ?', [(int) $otp['id']]);
        if (strlen($code) !== 6 || !hash_equals((string) $otp['code_hash'], self::codeHash($phone, $code, (int) $otp['id']))) {
            if ($ip !== '') {
                Database::insert('customer_login_fails', ['ip' => $ip]);
            }
            $left = self::MAX_TRIES - (int) $otp['tries'] - 1;
            throw new ApiException($left > 0 ? 'Wrong OTP. ' . $left . ' tr' . ($left === 1 ? 'y' : 'ies') . ' left.' : 'Wrong OTP. Tap "Resend OTP" for a new one.', 422);
        }
        // used once only: the update succeeds for exactly one request
        if (Database::execute('UPDATE customer_otps SET used_at = NOW() WHERE id = ? AND used_at IS NULL', [(int) $otp['id']]) !== 1) {
            throw new ApiException('This OTP was already used. Tap "Resend OTP".', 422);
        }
        $cid = (int) Database::value("SELECT id FROM customers WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? ORDER BY id LIMIT 1", [$phone]);
        if ($cid <= 0) {
            $o = Database::one("SELECT ship_name, email FROM orders WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? AND is_draft = 0 ORDER BY id DESC LIMIT 1", [$phone]);
            $parts = preg_split('/\s+/', trim((string) ($o['ship_name'] ?? '')), 2) ?: [''];
            $email = filter_var((string) ($o['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? (string) $o['email'] : null;
            if ($email !== null && Database::value('SELECT COUNT(*) FROM customers WHERE email = ?', [$email])) {
                $email = null;
            }
            $cid = Database::insert('customers', ['phone' => $phone, 'first_name' => mb_substr($parts[0] ?? '', 0, 150) ?: null, 'last_name' => mb_substr($parts[1] ?? '', 0, 150) ?: null, 'email' => $email]);
        }
        $token = bin2hex(random_bytes(32));
        $sid = Database::insert('customer_sessions', [
            'token_hash' => hash('sha256', $token), 'customer_id' => $cid, 'phone' => $phone, 'ip' => $ip ?: null,
            'agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
            'expires_at' => date('Y-m-d H:i:s', time() + self::DAYS * 86400), 'last_seen' => date('Y-m-d H:i:s'),
        ]);
        if (self::$apiCall) {
            return ['ok' => true, 'token' => $token, 'customer_id' => $cid, 'phone' => $phone, 'expires_at' => date('Y-m-d H:i:s', time() + self::DAYS * 86400)];
        }
        self::setCookie($token, time() + self::DAYS * 86400);
        self::$me = ['id' => $cid, 'phone' => $phone, 'session' => $sid, 'created' => date('Y-m-d H:i:s')];       // logged in for the rest of this request too
        self::$meLoaded = true;
        return ['ok' => true];
    }

    private static function setCookie(string $value, int $until): void
    {
        $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || str_starts_with((string) config('app.url', ''), 'https://');
        setcookie(self::COOKIE, $value, ['expires' => $until, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    }

    // ------------------------------------------------------------------ who is logged in

    /** The logged-in customer (id, phone, session id) or null. */
    /** The customer of an app login token (from verify() in an API call), or null. */
    public static function byToken(string $t): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $t)) {
            return null;
        }
        self::ensure();
        $s = Database::one('SELECT * FROM customer_sessions WHERE token_hash = ? AND expires_at > NOW()', [hash('sha256', $t)]);
        return $s ? ['id' => (int) $s['customer_id'], 'phone' => (string) $s['phone'], 'session' => (int) $s['id']] : null;
    }

    public static function me(): ?array
    {
        if (self::$meLoaded) {
            return self::$me;
        }
        self::$meLoaded = true;
        $t = (string) ($_COOKIE[self::COOKIE] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $t)) {
            return self::$me = null;
        }
        self::ensure();
        $s = Database::one('SELECT * FROM customer_sessions WHERE token_hash = ? AND expires_at > NOW()', [hash('sha256', $t)]);
        if (!$s) {
            return self::$me = null;
        }
        if ($s['last_seen'] === null || strtotime((string) $s['last_seen']) < time() - 600) {
            Database::execute('UPDATE customer_sessions SET last_seen = NOW() WHERE id = ?', [(int) $s['id']]);
        }
        return self::$me = ['id' => (int) $s['customer_id'], 'phone' => (string) $s['phone'], 'session' => (int) $s['id'], 'created' => (string) $s['created_at']];
    }

    private static function need(): array
    {
        $me = self::me();
        if (!$me) {
            throw new ApiException('Please log in again.', 401);
        }
        return $me;
    }

    public static function logout(bool $everywhere = false): void
    {
        $me = self::me();
        if ($me) {
            if ($everywhere) {
                Database::execute('DELETE FROM customer_sessions WHERE customer_id = ?', [$me['id']]);
            } else {
                Database::execute('DELETE FROM customer_sessions WHERE id = ?', [$me['session']]);
            }
        }
        self::setCookie('', time() - 3600);
        self::$me = null;
    }

    // ------------------------------------------------------------------ the account page

    public static function account(): array
    {
        $me = self::need();
        $c = Database::one('SELECT id, first_name, last_name, email, phone, reward_points, created_at FROM customers WHERE id = ?', [$me['id']]) ?? [];
        $rows = Database::all("SELECT * FROM orders WHERE is_draft = 0 AND (customer_id = ? OR RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ?) ORDER BY placed_at DESC, id DESC LIMIT 100", [$me['id'], $me['phone']]);
        $ids = array_map(static fn($r) => (int) $r['id'], $rows);
        $items = $sr = [];
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach (Database::all("SELECT i.order_id, i.title, i.variant_title, i.quantity, i.price, p.handle, p.featured_image
                FROM order_items i LEFT JOIN products p ON p.id = i.product_id WHERE i.order_id IN ($in) ORDER BY i.id", $ids) as $i) {
                $img = (string) ($i['featured_image'] ?? '');
                $items[(int) $i['order_id']][] = [
                    'title' => trim((string) preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', (string) $i['title'])),
                    'variant' => (string) $i['variant_title'], 'qty' => (int) $i['quantity'], 'price' => round((float) $i['price'], 2),
                    'url' => $i['handle'] ? '/products/' . $i['handle'] : '',
                    'img' => str_starts_with($img, '/uploads/') ? '/cdn/img/' . substr($img, 9) . '?width=160' : (preg_match('~^https://~', $img) ? $img : ''),
                ];
            }
            try {
                Shiprocket::ensure();
                foreach (Database::all("SELECT order_id, etd, sr_status FROM shiprocket_orders WHERE order_id IN ($in)", $ids) as $s) {
                    $sr[(int) $s['order_id']] = $s;
                }
            } catch (\Throwable) {
            }
        }
        $orders = array_map(static function (array $o) use ($items, $sr): array {
            $id = (int) $o['id'];
            $cod = $o['payment_status'] !== 'paid' && ($o['payment_method'] === 'cod' || $o['pay_mode'] === 'cod');
            return [
                'number' => (string) $o['order_number'], 'date' => (string) $o['placed_at'],
                'items' => $items[$id] ?? [],
                'subtotal' => round((float) $o['subtotal'], 2), 'discount' => round((float) $o['discount_total'], 2),
                'shipping' => round((float) $o['shipping_total'], 2), 'cod_fee' => round((float) $o['cod_fee'], 2),
                'total' => round((float) $o['total'], 2), 'paid' => round((float) ($o['amount_paid'] ?? 0), 2),
                'tax' => round((float) $o['tax_total'], 2), 'tax_added' => isset($o['tax_included']) && (string) $o['tax_included'] === '0',
                'payment' => $o['payment_status'] === 'paid' ? 'Paid' : ($o['payment_status'] === 'refunded' ? 'Refunded' : ($cod ? 'Cash on delivery' : 'Payment pending')),
                'status' => (string) $o['fulfillment_status'],
                'courier' => (string) $o['courier'], 'awb' => (string) $o['awb'],
                'track_url' => preg_match('~^https://~', (string) $o['tracking_url']) ? (string) $o['tracking_url'] : '',
                'etd' => (string) ($sr[$id]['etd'] ?? ''),
                'address' => array_values(array_filter([(string) $o['ship_name'], (string) $o['ship_address1'], (string) $o['ship_address2'],
                    trim($o['ship_city'] . ' ' . $o['ship_pincode']), (string) $o['ship_state']])),
            ];
        }, $rows);
        return [
            'customer' => [
                'first_name' => (string) ($c['first_name'] ?? ''), 'last_name' => (string) ($c['last_name'] ?? ''),
                'email' => (string) ($c['email'] ?? ''), 'phone' => $me['phone'], 'points' => (int) ($c['reward_points'] ?? 0),
                'since' => (string) ($c['created_at'] ?? ''),
            ],
            'orders' => $orders,
            'spent' => round(array_sum(array_map(static fn($o) => $o['status'] === 'cancelled' ? 0 : $o['total'], $orders)), 2),
        ];
    }

    public static function saveProfile(array $in): array
    {
        $me = self::need();
        $first = trim((string) ($in['first_name'] ?? ''));
        $last = trim((string) ($in['last_name'] ?? ''));
        $email = trim((string) ($in['email'] ?? ''));
        if ($first === '' || mb_strlen($first) > 100 || mb_strlen($last) > 100 || preg_match('/[<>"]/', $first . $last)) {
            throw new ApiException('Enter your name (letters only).', 422);
        }
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 200)) {
            throw new ApiException('Enter a valid email, or leave it empty.', 422);
        }
        if ($email !== '' && Database::value('SELECT COUNT(*) FROM customers WHERE email = ? AND id <> ?', [$email, $me['id']])) {
            throw new ApiException('This email is already used by another account.', 409);
        }
        Database::execute('UPDATE customers SET first_name = ?, last_name = ?, email = ? WHERE id = ?', [$first, $last ?: null, $email ?: null, $me['id']]);
        return self::account();
    }

    // ------------------------------------------------------------------ admin numbers

    public static function stats(): array
    {
        self::ensure();
        return [
            'otps_today' => (int) Database::value('SELECT COUNT(*) FROM customer_otps WHERE created_at > CURDATE()'),
            'logins_today' => (int) Database::value('SELECT COUNT(*) FROM customer_sessions WHERE created_at > CURDATE()'),
            'active_sessions' => (int) Database::value('SELECT COUNT(*) FROM customer_sessions WHERE expires_at > NOW()'),
            'wrong_today' => (int) Database::value('SELECT COUNT(*) FROM customer_login_fails WHERE created_at > CURDATE()'),
        ];
    }
}
