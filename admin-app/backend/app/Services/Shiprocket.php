<?php
/**
 * Shiprocket: sends orders to Shiprocket and brings the courier, AWB and tracking back to the order.
 *
 *   Settings > Integrations > Shiprocket: the owner connects with a Shiprocket "API user" (email + password).
 *   The password is saved encrypted (Core\Secret). Shiprocket gives a login token that lasts 10 days; it is renewed by itself.
 *
 *   Automatic (when switched on):
 *     - every new order that is ready to ship (paid online, or COD) goes to Shiprocket within about a minute
 *       (only orders placed after auto-send was switched on: old imported orders are never sent by themselves)
 *     - optional: assign a courier (AWB) and request the pickup straight away
 *     - an order cancelled here is cancelled in Shiprocket too (if it was not picked up yet)
 *     - tracking: Shiprocket calls  /tm-ship/hook  on every status change (shipped, delivered, RTO ...);
 *       as a backup the open shipments are also checked every 30 minutes
 *   "About a minute": tick() runs at the end of normal page / admin requests (after the answer is sent, so nobody waits).
 *   bin/shiprocket.php can also be run by a cron job.
 *
 * Tables create themselves the first time.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;
use App\Core\Secret;

final class Shiprocket
{
    private const SCHEMA = '1';
    private const BASE = 'https://apiv2.shiprocket.in/v1/external';
    private const TICK_SECONDS = 60;
    private const TRACK_SECONDS = 600;          // status updates from Shiprocket every 10 minutes (owner, 26 Nov)
    private const LOGIN_ERRORS = ['API user is INACTIVE', 'did not accept', 'not connected'];
    public const PREFS = ['recommended' => 'Shiprocket recommended', 'cheapest' => 'Cheapest', 'fastest' => 'Fastest delivery'];

    private static bool $ready = false;
    /** The owner pressed Sync now: one login try is allowed even while the automatic rounds wait. */
    private static bool $ownerTry = false;
    private static bool $kick = false;

    // ------------------------------------------------------------------ settings

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Orders::ensure();
        if (Orders::get('sr.schema', '') !== self::SCHEMA) {
            Database::execute("CREATE TABLE IF NOT EXISTS shiprocket_orders (
                order_id BIGINT UNSIGNED NOT NULL,
                state VARCHAR(12) NOT NULL DEFAULT 'sending',
                sr_order_id BIGINT UNSIGNED NULL,
                shipment_id BIGINT UNSIGNED NULL,
                awb VARCHAR(60) NULL,
                courier_id INT UNSIGNED NULL,
                courier_name VARCHAR(150) NULL,
                sr_status VARCHAR(80) NULL,
                pickup_at VARCHAR(40) NULL,
                pickup_token VARCHAR(80) NULL,
                etd VARCHAR(40) NULL,
                label_url VARCHAR(1000) NULL,
                invoice_url VARCHAR(1000) NULL,
                error VARCHAR(1000) NULL,
                tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
                tracked_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (order_id),
                KEY idx_sr_state (state, updated_at),
                KEY idx_sr_awb (awb),
                KEY idx_sr_order (sr_order_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Orders::set('sr.schema', self::SCHEMA);
        }
        self::$ready = true;
    }

    private static function opt(string $k, string $def = ''): string
    {
        return Orders::get('sr.' . $k, $def);
    }

    private static function put(string $k, string $v): void
    {
        Orders::set('sr.' . $k, $v);
    }

    /** The last refused Shiprocket login (shown on the Orders page until the login works again), or ''. */
    public static function loginError(): string
    {
        $e = self::opt('login_error');
        return $e !== '' && strpos($e, '|') !== false ? (string) substr($e, strpos($e, '|') + 1) : '';
    }

    private static function isLoginError(string $msg): bool
    {
        foreach (self::LOGIN_ERRORS as $w) {
            if (stripos($msg, $w) !== false) {
                return true;
            }
        }
        return false;
    }

    public static function connected(): bool
    {
        return self::opt('email') !== '' && self::opt('pass') !== '';
    }

    public static function settings(): array
    {
        return [
            'pickup' => self::opt('pickup'), 'pickup_pin' => self::opt('pickup_pin'),
            'auto' => self::opt('auto', '0') === '1', 'since' => self::opt('since'),
            'auto_awb' => self::opt('auto_awb', '0') === '1', 'pref' => self::opt('pref', 'recommended'),
            'auto_pickup' => self::opt('auto_pickup', '0') === '1',
            'send_cod' => self::opt('send_cod', '1') === '1',
            'auto_cancel' => self::opt('auto_cancel', '1') === '1',
            // minutes an order waits before the automatic sending (time to cancel or correct it). Owner, 26 Nov: 5.
            'delay' => max(0, min(120, (int) self::opt('delay', '5'))),
            'login_error' => self::loginError(),
            'weight' => (float) self::opt('weight', '0.3'),
            'length' => (float) self::opt('length', '15'), 'breadth' => (float) self::opt('breadth', '10'), 'height' => (float) self::opt('height', '8'),
            'fallback_email' => self::opt('fallback_email'),
            'boxes' => self::boxes(),
            'wrules' => self::weightRules(),
        ];
    }

    /**
     * Boxes, picked by the parcel's weight (owner, 27 Nov 2026). Each row: up to `kg` kilos (0 = anything heavier) and at
     * least `min` items (0 = any number) -> L x B x H cm. The first row that fits is used, so a "many small bottles" box
     * placed before the flat boxes wins for orders with that many items.
     * @return array<int, array{kg:float,min:int,l:float,b:float,h:float}>
     */
    public static function boxes(): array
    {
        $j = json_decode(self::opt('boxes'), true);
        if (is_array($j) && $j && isset($j[0]['kg'])) {
            return $j;
        }
        return [
            ['kg' => 1, 'min' => 0, 'l' => 20, 'b' => 14, 'h' => 16],
            ['kg' => 2, 'min' => 5, 'l' => 23, 'b' => 15, 'h' => 12],
            ['kg' => 1.5, 'min' => 0, 'l' => 28, 'b' => 14, 'h' => 6],
            ['kg' => 2, 'min' => 0, 'l' => 32, 'b' => 14, 'h' => 6],
            ['kg' => 0, 'min' => 0, 'l' => 28, 'b' => 23, 'h' => 15],
        ];
    }

    /** The box for a parcel of this weight (kg) with this many items. @return array{l:float,b:float,h:float} */
    public static function boxFor(float $kg, int $units): array
    {
        $rows = self::boxes();
        foreach ($rows as $r) {
            if (((float) $r['kg'] <= 0 || $kg <= (float) $r['kg'] + 0.0001) && $units >= (int) $r['min']) {
                return ['l' => (float) $r['l'], 'b' => (float) $r['b'], 'h' => (float) $r['h']];
            }
        }
        $last = end($rows);
        return ['l' => (float) $last['l'], 'b' => (float) $last['b'], 'h' => (float) $last['h']];
    }

    /**
     * Packed weight of one item, in grams, by what it is (owner's values, 27 Nov 2026). A rule like "20 ml" matches the
     * size exactly (so "10 ml" never matches 100 ml); any other rule matches words in the product name, size or type.
     * First rule that matches wins; none -> the product's own weight, else the default weight.
     * @return array<int, array{match:string,g:int}>
     */
    public static function weightRules(): array
    {
        $j = json_decode(self::opt('wrules'), true);
        if (is_array($j)) {
            return $j;
        }
        return [
            ['match' => 'shower gel', 'g' => 370],
            ['match' => 'dress to impress', 'g' => 250],
            ['match' => 'chain', 'g' => 15],
            ['match' => '10 ml', 'g' => 15],
            ['match' => '20 ml', 'g' => 90],
            ['match' => '50 ml', 'g' => 200],
            ['match' => '60 ml', 'g' => 200],
            ['match' => '100 ml', 'g' => 350],
        ];
    }

    /** Grams for one unit of an order item (title, variant_title, product_type, weight_grams). */
    public static function gramsFor(array $i, float $defaultKg): float
    {
        $size = static function (string $t): ?float {
            return preg_match('/(\d+(?:\.\d+)?)\s*ml\b/i', $t, $m) ? (float) $m[1] : null;
        };
        $text = mb_strtolower(trim(($i['title'] ?? '') . ' ' . ($i['variant_title'] ?? '') . ' ' . ($i['product_type'] ?? '')));
        $ml = $size((string) ($i['variant_title'] ?? '')) ?? $size((string) ($i['title'] ?? ''));
        foreach (self::weightRules() as $r) {
            $m = mb_strtolower(trim((string) ($r['match'] ?? '')));
            if ($m === '' || (int) ($r['g'] ?? 0) <= 0) {
                continue;
            }
            $want = preg_match('/^\d+(?:\.\d+)?\s*ml$/', $m) ? $size($m) : null;
            if ($want !== null ? ($ml !== null && abs($ml - $want) < 0.01) : str_contains($text, $m)) {
                return (float) $r['g'];
            }
        }
        return !empty($i['weight_grams']) ? (float) $i['weight_grams'] : $defaultKg * 1000;
    }

    public static function saveSettings(array $in): array
    {
        self::ensure();
        $num = static function (mixed $v, float $min, float $max, string $what): float {
            if (!is_numeric($v) || (float) $v < $min || (float) $v > $max) {
                throw new ApiException($what . ' must be a number from ' . $min . ' to ' . $max . '.', 422);
            }
            return round((float) $v, 2);
        };
        $pickup = trim((string) ($in['pickup'] ?? ''));
        $pickups = self::pickupsCached();
        if ($pickup !== '' && $pickups && !in_array($pickup, array_column($pickups, 'name'), true)) {
            throw new ApiException('Choose a pickup address from the list.', 422);
        }
        $auto = filter_var($in['auto'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($auto && $pickup === '') {
            throw new ApiException('Choose the pickup address first.', 422);
        }
        $pref = (string) ($in['pref'] ?? 'recommended');
        if (!isset(self::PREFS[$pref])) {
            $pref = 'recommended';
        }
        $email = trim((string) ($in['fallback_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException('The fallback email is not valid.', 422);
        }
        $weight = $num($in['weight'] ?? 0.3, 0.05, 50, 'Weight per item');
        $l = $num($in['length'] ?? 15, 1, 200, 'Length');
        $b = $num($in['breadth'] ?? 10, 1, 200, 'Breadth');
        $h = $num($in['height'] ?? 8, 1, 200, 'Height');

        $was = self::opt('auto', '0') === '1';
        if ($auto && !$was) {
            self::put('since', date('Y-m-d H:i:s'));       // only orders from now on are sent by themselves
        }
        self::put('auto', $auto ? '1' : '0');
        self::put('pickup', $pickup);
        foreach ($pickups as $p) {
            if ($p['name'] === $pickup) {
                self::put('pickup_pin', (string) $p['pin']);
            }
        }
        self::put('auto_awb', filter_var($in['auto_awb'] ?? false, FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        self::put('auto_pickup', filter_var($in['auto_pickup'] ?? false, FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        self::put('send_cod', filter_var($in['send_cod'] ?? true, FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        self::put('auto_cancel', filter_var($in['auto_cancel'] ?? true, FILTER_VALIDATE_BOOLEAN) ? '1' : '0');
        self::put('pref', $pref);
        self::put('weight', (string) $weight);
        self::put('length', (string) $l);
        self::put('breadth', (string) $b);
        self::put('height', (string) $h);
        self::put('fallback_email', $email);
        if (isset($in['boxes']) && is_array($in['boxes'])) {
            $rows = [];
            foreach (array_slice(array_values($in['boxes']), 0, 8) as $i => $r) {
                if (!is_array($r)) {
                    continue;
                }
                $n = 'Box ' . ($i + 1);
                $kg = (float) str_replace(',', '.', (string) ($r['kg'] ?? 0));
                $min = (int) ($r['min'] ?? 0);
                if ($kg < 0 || $kg > 100 || $min < 0 || $min > 500) {
                    throw new ApiException($n . ': "up to kg" must be 0 to 100 and "items from" 0 to 500.', 422);
                }
                $rows[] = ['kg' => $kg, 'min' => $min, 'l' => $num($r['l'] ?? 0, 1, 200, $n . ' length'),
                    'b' => $num($r['b'] ?? 0, 1, 200, $n . ' breadth'), 'h' => $num($r['h'] ?? 0, 1, 200, $n . ' height')];
            }
            if ($rows) {
                $rows[count($rows) - 1]['kg'] = 0;      // the last box takes everything heavier
                $rows[count($rows) - 1]['min'] = 0;
            }
            self::put('boxes', $rows ? json_encode($rows) : '');
        }
        if (isset($in['wrules']) && is_array($in['wrules'])) {
            $rules = [];
            foreach (array_slice(array_values($in['wrules']), 0, 30) as $r) {
                $m = trim(preg_replace('/\s+/', ' ', (string) ($r['match'] ?? '')) ?? '');
                $g = (int) ($r['g'] ?? 0);
                if ($m === '' && $g === 0) {
                    continue;
                }
                if ($m === '' || mb_strlen($m) > 60 || $g < 1 || $g > 30000) {
                    throw new ApiException('Weight list: each line needs a name or size (like "20 ml") and grams from 1 to 30000.', 422);
                }
                $rules[] = ['match' => $m, 'g' => $g];
            }
            self::put('wrules', json_encode($rules));
        }
        return self::settings();
    }

    /** The secret Shiprocket sends with every tracking update (made once, shown on the settings page). */
    public static function hookToken(): string
    {
        $t = self::opt('hook_token');
        if ($t === '') {
            $t = bin2hex(random_bytes(20));
            self::put('hook_token', $t);
        }
        return $t;
    }

    // ------------------------------------------------------------------ talking to Shiprocket

    private static function base(): string
    {
        return rtrim((string) config('integrations.shiprocket_base', self::BASE), '/');
    }

    /** Logs in with the saved API user and keeps the token (10 days). */
    public static function connect(string $email, string $pass): array
    {
        self::ensure();
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') {
            throw new ApiException('Enter the Shiprocket API user email and password.', 422);
        }
        $token = self::login($email, $pass);
        self::put('email', $email);
        self::put('pass', Secret::encrypt($pass));
        self::saveToken($token);
        self::put('login_error', '');         // a working login: the waiting orders go on the next round
        self::put('login_wait', '0');
        self::kick();
        self::hookToken();
        try {
            self::pickups(true);
        } catch (\Throwable) {
        }
        app_log('Shiprocket connected as ' . $email);
        return ['email' => $email];
    }

    public static function disconnect(): void
    {
        self::ensure();
        foreach (['email', 'pass', 'token', 'token_until'] as $k) {
            self::put($k, '');
        }
        self::put('auto', '0');
        app_log('Shiprocket disconnected');
    }

    private static function login(string $email, string $pass): string
    {
        $r = self::http('POST', '/auth/login', ['email' => $email, 'password' => $pass], null);
        if ($r['code'] === 200 && !empty($r['json']['token'])) {
            return (string) $r['json']['token'];
        }
        if (in_array($r['code'], [400, 401, 403, 422], true)) {
            $why = self::errText($r);
            if (stripos($why, 'inactive') !== false) {      // the API user was switched off in Shiprocket (26 Nov: "Inactive User")
                throw new ApiException('Shiprocket says the API user is INACTIVE. Switch it on again in Shiprocket > Settings > API > Configure (or make a new API user and save it in Settings > Shipping).', 422);
            }
            throw new ApiException('Shiprocket did not accept the login (' . ($why !== '' ? $why : 'HTTP ' . $r['code']) . '). Use the API user (Shiprocket > Settings > API > Configure), not your normal login.', 422);
        }
        throw new ApiException('Could not reach Shiprocket: ' . self::errText($r), 502);
    }

    private static function saveToken(string $token): void
    {
        self::put('token', Secret::encrypt($token));
        self::put('token_until', (string) (time() + 9 * 86400));     // Shiprocket: 10 days; renew a day early
    }

    private static function token(bool $fresh = false): string
    {
        if (!$fresh) {
            $t = Secret::decrypt(self::opt('token'));
            if ($t !== '' && (int) self::opt('token_until', '0') > time()) {
                return $t;
            }
        }
        $email = self::opt('email');
        $pass = Secret::decrypt(self::opt('pass'));
        if ($email === '' || $pass === '') {
            throw new ApiException('Shiprocket is not connected. Open Settings > Integrations > Shiprocket.', 409);
        }
        // after a refused login the automatic rounds do NOT try again for a while: every refused try counts, and
        // Shiprocket blocks the user after too many (27 Nov 2026: "User blocked due to too many failed login attempts")
        if (!self::$ownerTry && (int) self::opt('login_wait', '0') > time()) {
            throw new ApiException(self::loginError() ?: 'Shiprocket did not accept the login. Connect again in Settings > Shiprocket.', 422);
        }
        self::$ownerTry = false;           // one try per press
        try {
            $t = self::login($email, $pass);
        } catch (ApiException $e) {
            if (stripos($e->getMessage(), 'did not accept') !== false || stripos($e->getMessage(), 'INACTIVE') !== false) {
                $blocked = stripos($e->getMessage(), 'blocked') !== false;
                self::put('login_wait', (string) (time() + ($blocked ? 6 * 3600 : 2 * 3600)));
                self::put('login_error', time() . '|' . $e->getMessage());
            }
            throw $e;
        }
        self::put('login_wait', '0');
        self::saveToken($t);
        return $t;
    }

    /** One call with the login token (logs in again once if Shiprocket says the token is old). */
    private static function call(string $method, string $path, ?array $body = null): array
    {
        $r = self::http($method, $path, $body, self::token());
        if ($r['code'] === 401) {
            $r = self::http($method, $path, $body, self::token(true));
        }
        return $r;
    }

    /** @return array{code:int, json:array, raw:string} */
    private static function http(string $method, string $path, ?array $body, ?string $token): array
    {
        $ch = curl_init(self::base() . $path);
        $headers = ['Accept: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            return ['code' => 0, 'json' => [], 'raw' => $err];
        }
        $j = json_decode((string) $raw, true);
        return ['code' => $code, 'json' => is_array($j) ? $j : [], 'raw' => (string) $raw];
    }

    /** Shiprocket's error message in readable words. */
    private static function errText(array $r): string
    {
        $j = $r['json'];
        $parts = [];
        if (!empty($j['message']) && is_string($j['message'])) {
            $parts[] = $j['message'];
        }
        if (!empty($j['errors']) && is_array($j['errors'])) {
            foreach ($j['errors'] as $f => $m) {
                $parts[] = (is_string($f) ? $f . ': ' : '') . (is_array($m) ? implode(' ', array_map('strval', $m)) : (string) $m);
            }
        }
        if (!$parts) {
            $parts[] = $r['code'] === 0 ? 'no answer (' . mb_substr($r['raw'], 0, 120) . ')' : 'error ' . $r['code'];
        }
        return mb_substr(implode(' · ', $parts), 0, 900);
    }

    private static function ok(array $r, string $what): array
    {
        if ($r['code'] < 200 || $r['code'] >= 300) {
            throw new ApiException($what . ': ' . self::errText($r), $r['code'] >= 400 && $r['code'] < 500 ? 422 : 502);
        }
        return $r['json'];
    }

    // ------------------------------------------------------------------ pickup addresses, couriers

    public static function pickupsCached(): array
    {
        $j = json_decode(self::opt('pickups', '[]'), true);
        return is_array($j) ? $j : [];
    }

    public static function pickups(bool $refresh = false): array
    {
        if (!$refresh && self::pickupsCached()) {
            return self::pickupsCached();
        }
        $j = self::ok(self::call('GET', '/settings/company/pickup'), 'Pickup addresses');
        $list = [];
        foreach ((array) ($j['data']['shipping_address'] ?? []) as $a) {
            $list[] = [
                'name' => (string) ($a['pickup_location'] ?? ''), 'pin' => (string) ($a['pin_code'] ?? ''),
                'text' => trim(implode(', ', array_filter([(string) ($a['address'] ?? ''), (string) ($a['city'] ?? ''), (string) ($a['state'] ?? ''), (string) ($a['pin_code'] ?? '')]))),
            ];
        }
        self::put('pickups', json_encode($list, JSON_UNESCAPED_UNICODE));
        if (self::opt('pickup') === '' && count($list) === 1) {
            self::put('pickup', $list[0]['name']);
            self::put('pickup_pin', $list[0]['pin']);
        }
        return $list;
    }

    /** Couriers that deliver to a pincode, cheapest first. */
    public static function couriers(string $pin, float $weight, bool $cod, float $value = 0): array
    {
        $from = self::opt('pickup_pin');
        if ($from === '') {
            throw new ApiException('Choose the pickup address in Shiprocket settings first.', 409);
        }
        if (!preg_match('/^\d{6}$/', $pin)) {
            throw new ApiException('Enter a 6 digit pincode.', 422);
        }
        $q = http_build_query(['pickup_postcode' => $from, 'delivery_postcode' => $pin, 'weight' => max(0.05, $weight), 'cod' => $cod ? 1 : 0, 'declared_value' => $value > 0 ? round($value) : null]);
        $r = self::call('GET', '/courier/serviceability/?' . $q);
        if ($r['code'] === 404) {
            return ['list' => [], 'recommended' => null];
        }
        $j = self::ok($r, 'Courier check');
        $list = [];
        foreach ((array) ($j['data']['available_courier_companies'] ?? []) as $c) {
            $list[] = [
                'id' => (int) ($c['courier_company_id'] ?? 0), 'name' => (string) ($c['courier_name'] ?? ''),
                'rate' => round((float) ($c['rate'] ?? $c['freight_charge'] ?? 0), 2),
                'days' => (string) ($c['estimated_delivery_days'] ?? ''), 'etd' => (string) ($c['etd'] ?? ''),
                'cod' => (bool) ($c['cod'] ?? false), 'rating' => isset($c['rating']) ? (float) $c['rating'] : null,
            ];
        }
        usort($list, static fn($a, $b) => $a['rate'] <=> $b['rate']);
        $rec = $j['data']['recommended_courier_company_id'] ?? null;
        return ['list' => $list, 'recommended' => $rec === null ? null : (int) $rec];
    }

    // ------------------------------------------------------------------ one order

    public static function row(int $orderId): ?array
    {
        self::ensure();
        return Database::one('SELECT * FROM shiprocket_orders WHERE order_id = ?', [$orderId]);
    }

    /** Why an order can (or cannot) go to Shiprocket now. '' = ready. */
    public static function notReady(array $o): string
    {
        if ((int) $o['is_draft'] === 1) {
            return 'It is a draft.';
        }
        if ($o['fulfillment_status'] === 'cancelled') {
            return 'The order is cancelled.';
        }
        if (trim((string) $o['ship_address1']) === Orders::PICKUP) {
            return 'Office pickup: the customer collects it at the office (nothing to ship).';
        }
        if (trim((string) $o['ship_address1']) === '' || !preg_match('/^\d{6}$/', trim((string) $o['ship_pincode'])) || trim((string) $o['ship_city']) === '') {
            return 'The shipping address is not complete (address, city, 6 digit pincode).';
        }
        if (!preg_match('/^[6-9]\d{9}$/', Orders::phone10((string) $o['phone']))) {
            return 'There is no valid 10 digit mobile number.';
        }
        if ((int) Database::value("SELECT COUNT(*) FROM order_payments WHERE order_id = ? AND gateway = 'test'", [(int) $o['id']]) > 0) {
            return 'It was paid with the TEST payment mode (no real money).';
        }
        if ($o['payment_status'] === 'paid') {
            return '';
        }
        if ($o['payment_method'] === 'cod' || $o['pay_mode'] === 'cod') {
            if ($o['pay_mode'] === 'link' && (float) $o['amount_paid'] <= 0) {
                return 'Waiting for the advance payment on the payment link.';
            }
            return '';
        }
        return 'Waiting for payment.';
    }

    private static function payload(array $o): array
    {
        $s = self::settings();
        if ($s['pickup'] === '') {
            throw new ApiException('Choose the pickup address in Shiprocket settings first.', 409);
        }
        $items = Database::all('SELECT i.*, v.weight_grams, p.product_type FROM order_items i LEFT JOIN product_variants v ON v.id = i.variant_id LEFT JOIN products p ON p.id = i.product_id WHERE i.order_id = ? ORDER BY i.id', [(int) $o['id']]);
        if (!$items) {
            throw new ApiException('The order has no items.', 422);
        }
        $lines = [];
        $sub = 0.0;
        $units = 0;
        $grams = 0.0;
        foreach ($items as $i) {
            $q = max(1, (int) $i['quantity']);
            $price = round((float) $i['price'], 2);
            if ((string) ($o['tax_included'] ?? '1') === '0' && $i['gst_rate'] !== null) {
                $price = round($price * (1 + (float) $i['gst_rate'] / 100), 2);      // GST was added on top: the courier value includes it
            }
            $sub += $price * $q;
            $units += $q;
            $grams += self::gramsFor($i, (float) $s['weight']) * $q;
            $sku = trim((string) $i['sku']);
            $sku = $sku !== '' ? mb_substr($sku, 0, 90) : 'TM-' . ((int) $i['variant_id'] ?: (int) $i['product_id'] ?: (int) $i['id']);
            // Shiprocket refuses an order with the same SKU twice: same SKU at the same price = one line with more units,
            // same SKU at another price (e.g. a free gift) = SKU-2, SKU-3 ...
            $dup = null;
            foreach ($lines as $k => $l) {
                if ($l['sku'] === $sku && abs($l['selling_price'] - $price) < 0.005) {
                    $dup = $k;
                    break;
                }
            }
            if ($dup !== null) {
                $lines[$dup]['units'] += $q;
                continue;
            }
            $base = $sku;
            for ($n = 2; in_array($sku, array_column($lines, 'sku'), true); $n++) {
                $sku = $base . '-' . $n;
            }
            $lines[] = [
                'name' => mb_substr((string) $i['title'] . ($i['variant_title'] ? ' - ' . $i['variant_title'] : ''), 0, 250),
                'sku' => $sku,
                'units' => $q, 'selling_price' => $price, 'discount' => 0,
                'tax' => $i['gst_rate'] === null ? '' : (float) $i['gst_rate'],
                'hsn' => (string) ($i['hsn_code'] ?? ''),
            ];
        }
        $prepaid = $o['payment_status'] === 'paid';
        $shipping = round((float) $o['shipping_total'], 2);
        $fee = round((float) $o['cod_fee'], 2);
        // what the courier collects: nothing for paid orders; for COD the balance (an advance already paid is shown as a discount)
        $target = $prepaid ? (float) $o['total'] : max(0.0, (float) $o['total'] - (float) $o['amount_paid']);
        $discount = round(max(0.0, $sub + $shipping + $fee - $target), 2);
        $name = trim((string) $o['ship_name']) ?: 'Customer';
        $sp = strpos($name, ' ');
        $first = $sp === false ? $name : substr($name, 0, $sp);
        $last = $sp === false ? '' : trim(substr($name, $sp + 1));
        $email = trim((string) $o['email']) ?: $s['fallback_email'];
        $note = [];
        if (!empty($o['rto_of'])) {
            $note[] = 'RTO RE-SHIP of ' . $o['rto_of'];
        }
        if (!$prepaid && (float) $o['amount_paid'] > 0) {
            $note[] = 'Advance paid Rs ' . number_format((float) $o['amount_paid'], 2) . ', collect Rs ' . number_format($target, 2);
        }
        if (trim((string) $o['note']) !== '') {
            $note[] = trim((string) $o['note']);
        }
        [$addr1, $addr2, $cut] = self::address((string) $o['ship_address1'], (string) $o['ship_address2'], $o);
        if ($cut !== '') {
            $note[] = 'Full address: ' . $cut;
        }
        $body = [
            'order_id' => (string) $o['order_number'],
            'order_date' => date('Y-m-d H:i', strtotime((string) $o['placed_at']) ?: time()),
            'pickup_location' => $s['pickup'],
            'comment' => mb_substr(implode(' | ', $note), 0, 250),
            'billing_customer_name' => mb_substr($first, 0, 100),
            'billing_last_name' => mb_substr($last, 0, 100),
            'billing_address' => $addr1,
            'billing_address_2' => $addr2,
            'billing_city' => (string) $o['ship_city'],
            'billing_pincode' => trim((string) $o['ship_pincode']),
            'billing_state' => (string) $o['ship_state'],
            'billing_country' => (string) ($o['ship_country'] ?: 'India'),
            'billing_phone' => Orders::phone10((string) $o['phone']),
            'shipping_is_billing' => true,
            'order_items' => $lines,
            'payment_method' => $prepaid ? 'Prepaid' : 'COD',
            'shipping_charges' => $shipping,
            'giftwrap_charges' => 0,
            'transaction_charges' => $fee,
            'total_discount' => $discount,
            'sub_total' => round($sub, 2),
            'length' => ($box = self::boxFor($grams / 1000, $units))['l'], 'breadth' => $box['b'], 'height' => $box['h'],
            'weight' => round(max(0.05, $grams / 1000), 3),
        ];
        if ($email !== '') {
            $body['billing_email'] = $email;
        }
        return $body;
    }

    /**
     * Shiprocket allows at most 190 characters for address line 1 + line 2 together.
     * Long addresses: extra spaces, repeated commas and the city / state / pincode at the end (they have their own
     * fields) are removed first; if it is still too long it is cut at a word and the full address goes in the comment.
     * Returns [line1, line2, full address when it had to be cut else ''].
     */
    public static function address(string $a1, string $a2, array $o = []): array
    {
        $clean = static fn(string $s): string => trim(preg_replace(['/\s+/u', '/\s*,[\s,]*/u'], [' ', ', '], $s) ?? $s, " ,.-\t\n");
        $a1 = $clean($a1);
        $a2 = $clean($a2);
        $max = 185;
        if (mb_strlen($a1) + mb_strlen($a2) <= $max) {
            return [$a1, $a2, ''];
        }
        $full = $clean($a1 . ($a2 !== '' ? ', ' . $a2 : ''));
        foreach (['ship_pincode', 'ship_state', 'ship_city', 'ship_country'] as $f) {        // already in their own fields
            $v = trim((string) ($o[$f] ?? ''));
            if ($v !== '' && mb_strlen($full) > $max) {
                $full = $clean(preg_replace('/[,\s-]*' . preg_quote($v, '/') . '[,\s.-]*$/iu', '', $full) ?? $full);
            }
        }
        if (mb_strlen($full) <= $max) {
            return [$full, '', ''];
        }
        $cut = mb_substr($full, 0, $max);
        $sp = mb_strrpos($cut, ' ');
        if ($sp !== false && $sp > 120) {
            $cut = mb_substr($cut, 0, $sp);
        }
        return [$clean($cut), '', $clean($a1 . ($a2 !== '' ? ', ' . $a2 : ''))];
    }

    private static function order(int $id): array
    {
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [$id]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        return $o;
    }

    /**
     * Sends one order. $auto: called by the automatic sync (then also AWB / pickup as set).
     * The row is claimed first, so two requests at the same moment never send the same order twice.
     */
    public static function push(int $orderId, bool $auto = false, array $by = ['name' => 'Shiprocket']): array
    {
        self::ensure();
        $o = self::order($orderId);
        if (($why = self::notReady($o)) !== '') {
            throw new ApiException('Not sent to Shiprocket: ' . $why, 409);
        }
        $row = self::row($orderId);
        if ($row && in_array($row['state'], ['sent', 'sending'], true) && !($row['state'] === 'sending' && strtotime((string) $row['updated_at']) < time() - 300)) {
            throw new ApiException('This order is already in Shiprocket.', 409);
        }
        if ($row) {
            $took = Database::execute("UPDATE shiprocket_orders SET state = 'sending', error = NULL, tries = tries + 1 WHERE order_id = ? AND state = ?", [$orderId, $row['state']]);
        } else {
            $took = Database::execute("INSERT IGNORE INTO shiprocket_orders (order_id, state, tries) VALUES (?, 'sending', 1)", [$orderId]);
        }
        if ($took !== 1) {
            throw new ApiException('This order is being sent right now.', 409);
        }
        try {
            $j = self::ok(self::call('POST', '/orders/create/adhoc', self::payload($o)), 'Shiprocket refused the order');
            if (empty($j['order_id']) || empty($j['shipment_id'])) {
                throw new ApiException('Shiprocket refused the order: ' . self::errText(['json' => $j, 'code' => 200, 'raw' => '']), 422);
            }
        } catch (\Throwable $e) {
            $msg = $e instanceof ApiException ? $e->getMessage() : 'Could not reach Shiprocket.';
            Database::execute("UPDATE shiprocket_orders SET state = 'failed', error = ? WHERE order_id = ?", [mb_substr($msg, 0, 1000), $orderId]);
            if (!$e instanceof ApiException) {
                app_log('Shiprocket push #' . $orderId . ': ' . $e->getMessage());
            }
            throw $e instanceof ApiException ? $e : new ApiException($msg, 502);
        }
        Database::execute("UPDATE shiprocket_orders SET state = 'sent', sr_order_id = ?, shipment_id = ?, sr_status = ?, error = NULL WHERE order_id = ?",
            [(int) $j['order_id'], (int) $j['shipment_id'], mb_substr((string) ($j['status'] ?? 'NEW'), 0, 80), $orderId]);
        Orders::event($orderId, 'shiprocket', 'Sent to Shiprocket (Shiprocket order ' . $j['order_id'] . ').', $by);
        if (!empty($j['awb_code'])) {
            self::saveAwb($orderId, (string) $j['awb_code'], (int) ($j['courier_company_id'] ?? 0), (string) ($j['courier_name'] ?? ''), $by);
        }

        $s = self::settings();
        if ($auto && $s['auto_awb'] && empty($j['awb_code'])) {
            try {
                self::assignAwb($orderId, null, $by);
                if ($s['auto_pickup']) {
                    self::pickup($orderId, $by);
                }
            } catch (ApiException $e) {
                Database::execute('UPDATE shiprocket_orders SET error = ? WHERE order_id = ?', [mb_substr('Sent, but: ' . $e->getMessage(), 0, 1000), $orderId]);
            }
        }
        return self::row($orderId) ?? [];
    }

    private static function need(int $orderId): array
    {
        $row = self::row($orderId);
        if (!$row || $row['state'] !== 'sent' || !$row['shipment_id']) {
            throw new ApiException('Send the order to Shiprocket first.', 409);
        }
        return $row;
    }

    private static function saveAwb(int $orderId, string $awb, int $courierId, string $courier, array $by): void
    {
        Database::execute('UPDATE shiprocket_orders SET awb = ?, courier_id = ?, courier_name = ?, sr_status = ? WHERE order_id = ?',
            [$awb, $courierId ?: null, mb_substr($courier, 0, 150) ?: null, 'AWB ASSIGNED', $orderId]);
        $o = self::order($orderId);
        Database::execute('UPDATE orders SET courier = ?, awb = ?, tracking_url = ?, fulfillment_status = ? WHERE id = ?', [
            mb_substr($courier, 0, 100) ?: $o['courier'], $awb, 'https://shiprocket.co/tracking/' . rawurlencode($awb),
            $o['fulfillment_status'] === 'unfulfilled' ? 'packed' : $o['fulfillment_status'], $orderId,
        ]);
        Orders::event($orderId, 'shiprocket', 'Courier assigned in Shiprocket: ' . trim($courier . ' ' . $awb) . '.', $by);
    }

    /** Courier + AWB. $courierId null = by the setting (recommended / cheapest / fastest). */
    public static function assignAwb(int $orderId, ?int $courierId, array $by): array
    {
        $row = self::need($orderId);
        if ($row['awb']) {
            throw new ApiException('A courier is already assigned (AWB ' . $row['awb'] . ').', 409);
        }
        if ($courierId === null) {
            $pref = self::settings()['pref'];
            if ($pref !== 'recommended') {
                $o = self::order($orderId);
                $c = self::couriers((string) $o['ship_pincode'], self::payload($o)['weight'], $o['payment_status'] !== 'paid', (float) $o['total']);
                $list = $c['list'];
                if ($pref === 'fastest') {
                    usort($list, static fn($a, $b) => [(int) $a['days'] ?: 99, $a['rate']] <=> [(int) $b['days'] ?: 99, $b['rate']]);
                }
                $courierId = $list ? (int) $list[0]['id'] : null;
            }
        }
        $body = ['shipment_id' => (int) $row['shipment_id']];
        if ($courierId) {
            $body['courier_id'] = $courierId;
        }
        $j = self::ok(self::call('POST', '/courier/assign/awb', $body), 'Courier not assigned');
        $d = $j['response']['data'] ?? [];
        if ((int) ($j['awb_assign_status'] ?? 0) !== 1 || empty($d['awb_code'])) {
            $m = (string) ($d['awb_assign_error'] ?? $j['message'] ?? $j['response']['data']['message'] ?? 'Shiprocket did not give an AWB (check your Shiprocket wallet balance).');
            throw new ApiException('Courier not assigned: ' . $m, 422);
        }
        self::saveAwb($orderId, (string) $d['awb_code'], (int) ($d['courier_company_id'] ?? 0), (string) ($d['courier_name'] ?? ''), $by);
        return self::row($orderId) ?? [];
    }

    public static function pickup(int $orderId, array $by): array
    {
        $row = self::need($orderId);
        if (!$row['awb']) {
            throw new ApiException('Assign a courier first.', 409);
        }
        $j = self::ok(self::call('POST', '/courier/generate/pickup', ['shipment_id' => [(int) $row['shipment_id']]]), 'Pickup not requested');
        if ((int) ($j['pickup_status'] ?? 0) !== 1) {
            throw new ApiException('Pickup not requested: ' . (string) ($j['message'] ?? $j['response']['data'] ?? 'no reason given'), 422);
        }
        $at = (string) ($j['response']['pickup_scheduled_date'] ?? '');
        Database::execute('UPDATE shiprocket_orders SET pickup_at = ?, pickup_token = ?, sr_status = ? WHERE order_id = ?',
            [mb_substr($at, 0, 40) ?: null, mb_substr((string) ($j['response']['pickup_token_number'] ?? ''), 0, 80) ?: null, 'PICKUP SCHEDULED', $orderId]);
        Orders::event($orderId, 'shiprocket', 'Pickup requested in Shiprocket' . ($at !== '' ? ' for ' . $at : '') . '.', $by);
        return self::row($orderId) ?? [];
    }

    public static function label(int $orderId): string
    {
        $row = self::need($orderId);
        if (!$row['awb']) {
            throw new ApiException('Assign a courier first: the label needs the AWB.', 409);
        }
        $j = self::ok(self::call('POST', '/courier/generate/label', ['shipment_id' => [(int) $row['shipment_id']]]), 'Label');
        $url = (string) ($j['label_url'] ?? '');
        if ((int) ($j['label_created'] ?? 0) !== 1 || !preg_match('~^https://~', $url)) {
            throw new ApiException('Shiprocket did not make the label: ' . (string) ($j['response'] ?? $j['message'] ?? 'no reason given'), 422);
        }
        Database::execute('UPDATE shiprocket_orders SET label_url = ? WHERE order_id = ?', [mb_substr($url, 0, 1000), $orderId]);
        return $url;
    }

    public static function invoice(int $orderId): string
    {
        $row = self::need($orderId);
        $j = self::ok(self::call('POST', '/orders/print/invoice', ['ids' => [(string) $row['sr_order_id']]]), 'Invoice');
        $url = (string) ($j['invoice_url'] ?? '');
        if (!preg_match('~^https://~', $url)) {
            throw new ApiException('Shiprocket did not make the invoice.', 422);
        }
        Database::execute('UPDATE shiprocket_orders SET invoice_url = ? WHERE order_id = ?', [mb_substr($url, 0, 1000), $orderId]);
        return $url;
    }

    public static function cancel(int $orderId, array $by): array
    {
        $row = self::need($orderId);
        self::ok(self::call('POST', '/orders/cancel', ['ids' => [(int) $row['sr_order_id']]]), 'Not cancelled in Shiprocket');
        Database::execute("UPDATE shiprocket_orders SET state = 'cancelled', sr_status = 'CANCELED', error = NULL WHERE order_id = ?", [$orderId]);
        Orders::event($orderId, 'shiprocket', 'Cancelled in Shiprocket.', $by);
        return self::row($orderId) ?? [];
    }

    /** Asks Shiprocket for the latest tracking of one order and saves it. Returns the scan list. */
    public static function track(int $orderId): array
    {
        $row = self::need($orderId);
        $r = $row['awb'] ? self::call('GET', '/courier/track/awb/' . rawurlencode((string) $row['awb'])) : self::call('GET', '/courier/track/shipment/' . (int) $row['shipment_id']);
        $j = self::ok($r, 'Tracking');
        $t = $j['tracking_data'] ?? null;
        if (!is_array($t)) {
            $first = reset($j);
            $t = is_array($first) ? ($first['tracking_data'] ?? []) : [];
        }
        $st = $t['shipment_track'][0] ?? [];
        $status = strtoupper(trim((string) ($st['current_status'] ?? '')));
        Database::execute('UPDATE shiprocket_orders SET tracked_at = NOW(), etd = COALESCE(?, etd) WHERE order_id = ?', [mb_substr((string) ($t['etd'] ?? $st['edd'] ?? ''), 0, 40) ?: null, $orderId]);
        if ($status !== '') {
            self::applyStatus($orderId, $status, (string) ($st['awb_code'] ?? ''), (string) ($st['courier_name'] ?? ''));
        }
        $scans = [];
        foreach ((array) ($t['shipment_track_activities'] ?? []) as $a) {
            $scans[] = ['at' => (string) ($a['date'] ?? ''), 'status' => (string) ($a['activity'] ?? $a['status'] ?? ''), 'place' => (string) ($a['location'] ?? '')];
        }
        return ['row' => self::row($orderId), 'scans' => array_slice($scans, 0, 30), 'track_url' => (string) ($t['track_url'] ?? '')];
    }

    /** Courier status words -> our order status. Moves forward only; never touches a cancelled order. */
    public static function applyStatus(int $orderId, string $status, string $awb = '', string $courier = ''): void
    {
        $status = strtoupper(trim($status));
        $row = self::row($orderId);
        if (!$row || $status === '') {
            return;
        }
        $changed = (string) $row['sr_status'] !== $status;
        Database::execute('UPDATE shiprocket_orders SET sr_status = ?, awb = COALESCE(NULLIF(?, \'\'), awb), courier_name = COALESCE(courier_name, NULLIF(?, \'\')) WHERE order_id = ?',
            [mb_substr($status, 0, 80), $awb, mb_substr($courier, 0, 150), $orderId]);
        if (str_contains($status, 'CANCEL')) {
            if ($changed) {
                Orders::event($orderId, 'shiprocket', 'Shiprocket: ' . ucwords(strtolower($status)) . '.', ['name' => 'Shiprocket']);
            }
            return;
        }
        $to = null;
        if (str_contains($status, 'RTO') || str_contains($status, 'RETURN')) {
            $to = 'rto';
        } elseif ($status === 'DELIVERED') {
            $to = 'delivered';
        } elseif (preg_match('/PICKED|TRANSIT|OUT FOR DELIVERY|SHIPPED|DESTINATION|UNDELIVERED|DELAYED|MISROUTED|REACHED|IN FLIGHT|CUSTODY/', $status)) {
            $to = 'shipped';
        } elseif (preg_match('/AWB|LABEL|PICKUP|MANIFEST|READY/', $status)) {
            $to = 'packed';
        }
        $o = self::order($orderId);
        $rank = ['unfulfilled' => 0, 'packed' => 1, 'shipped' => 2, 'delivered' => 3, 'rto' => 4, 'cancelled' => 9];
        $set = [];
        $args = [];
        if ($to !== null && $rank[$to] > ($rank[$o['fulfillment_status']] ?? 0)) {
            $set[] = 'fulfillment_status = ?';
            $args[] = $to;
        }
        if ($awb !== '' && (string) $o['awb'] !== $awb) {
            array_push($set, 'awb = ?', 'tracking_url = ?');
            array_push($args, $awb, 'https://shiprocket.co/tracking/' . rawurlencode($awb));
        }
        if ($courier !== '' && (string) $o['courier'] === '') {
            $set[] = 'courier = ?';
            $args[] = mb_substr($courier, 0, 100);
        }
        if ($set) {
            $args[] = $orderId;
            Database::execute('UPDATE orders SET ' . implode(', ', $set) . ' WHERE id = ?', $args);
        }
        if ($to === 'delivered') {
            Orders::codDelivered($orderId, ['name' => 'Shiprocket']);
        }
        if ($changed) {
            Orders::event($orderId, 'shiprocket', 'Shiprocket: ' . ucwords(strtolower($status)) . ($awb !== '' ? ' (' . trim($courier . ' ' . $awb) . ')' : '') . '.', ['name' => 'Shiprocket']);
        }
    }

    // ------------------------------------------------------------------ tracking updates sent by Shiprocket

    /** POST /tm-ship/hook  (Shiprocket > Settings > API > Webhooks; token in the x-api-key header). Always answers 200. */
    public static function webhook(): never
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        try {
            self::ensure();
            $sent = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
            $mine = self::opt('hook_token');
            if ($mine === '' || !hash_equals($mine, $sent)) {
                http_response_code(401);
                echo '{"ok":false}';
                exit;
            }
            $j = json_decode((string) file_get_contents('php://input', false, null, 0, 200_000), true);
            if (is_array($j)) {
                $awb = trim((string) ($j['awb'] ?? ''));
                $num = trim((string) ($j['order_id'] ?? ''));
                $srId = (int) ($j['sr_order_id'] ?? 0);
                $oid = null;
                if ($awb !== '') {
                    $oid = Database::value('SELECT order_id FROM shiprocket_orders WHERE awb = ? LIMIT 1', [$awb]);
                }
                if (!$oid && $srId > 0) {
                    $oid = Database::value('SELECT order_id FROM shiprocket_orders WHERE sr_order_id = ? LIMIT 1', [$srId]);
                }
                if (!$oid && $num !== '') {
                    $oid = Database::value('SELECT s.order_id FROM shiprocket_orders s JOIN orders o ON o.id = s.order_id WHERE o.order_number = ? LIMIT 1', [$num]);
                }
                if ($oid) {
                    if (!empty($j['etd'])) {
                        Database::execute('UPDATE shiprocket_orders SET etd = ? WHERE order_id = ?', [mb_substr((string) $j['etd'], 0, 40), (int) $oid]);
                    }
                    self::applyStatus((int) $oid, (string) ($j['current_status'] ?? $j['shipment_status'] ?? ''), $awb, (string) ($j['courier_name'] ?? ''));
                }
            }
        } catch (\Throwable $e) {
            app_log('Shiprocket hook: ' . $e->getMessage());
        }
        http_response_code(200);
        echo '{"ok":true}';
        exit;
    }

    // ------------------------------------------------------------------ automatic work

    /** An order was just placed / paid: run the sync at the end of this request (not after a minute). */
    public static function kick(): void
    {
        self::$kick = true;
    }

    /** Called at the end of requests. Cheap: does nothing unless a minute has passed (checked with a file, no database). */
    public static function tick(): void
    {
        $file = STORAGE_PATH . '/cache/shiprocket.tick';
        $last = @filemtime($file) ?: 0;
        if (!self::$kick && $last > time() - self::TICK_SECONDS) {
            return;
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @touch($file);
        if (function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') {
            @fastcgi_finish_request();         // the visitor already has the page; this work happens after
        }
        try {
            self::run(20);
        } catch (\Throwable $e) {
            app_log('Shiprocket tick: ' . $e->getMessage());
        }
    }

    /** One round of automatic work. Returns what happened (also used by "Sync now"). */
    public static function run(int $limit = 20, bool $manual = false): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'cancelled' => 0, 'tracked' => 0, 'errors' => []];
        if (!self::connected()) {
            return $out;
        }
        self::ensure();
        self::$ownerTry = $manual;
        @set_time_limit(120);
        $s = self::settings();
        $by = ['name' => 'Shiprocket (auto)'];
        if ($s['auto'] && $s['since'] !== '' && $s['pickup'] !== '') {
            // every order goes by itself once it is $delay minutes old (time to cancel it). A failed one is tried again 3 times;
            // one that failed only because the Shiprocket LOGIN was refused is tried again (without limit) as soon as the login works.
            $loginLike = implode(' OR ', array_fill(0, count(self::LOGIN_ERRORS), 's.error LIKE ?'));
            $args = [$s['since'], ...array_map(static fn($w) => '%' . $w . '%', self::LOGIN_ERRORS)];
            $rows = Database::all("SELECT o.* FROM orders o LEFT JOIN shiprocket_orders s ON s.order_id = o.id
                WHERE o.is_draft = 0 AND o.placed_at >= ? AND o.placed_at <= NOW() - INTERVAL " . (int) $s['delay'] . " MINUTE
                  AND o.order_number NOT LIKE 'LINK-%' AND o.fulfillment_status IN ('unfulfilled','packed') AND (o.awb IS NULL OR o.awb = '')
                  AND (o.payment_status = 'paid' OR o.payment_method = 'cod' OR o.pay_mode = 'cod')
                  AND NOT (o.pay_mode = 'link' AND o.payment_status <> 'paid' AND o.amount_paid <= 0)
                  AND (s.order_id IS NULL OR (s.state = 'failed' AND s.updated_at < NOW() - INTERVAL 10 MINUTE AND (s.tries < 3 OR $loginLike)))
                ORDER BY o.id LIMIT 500", $args);
            // Bug found 26 Nov: orders that are not ready (unpaid, no address) sat at the top of this list and used up the
            // places of each round, so newer orders were never reached. Now: unready ones are left out above and skipped
            // here WITHOUT counting; a round stops after $limit real tries.
            $tried = 0;
            foreach ($rows as $o) {
                if ($tried >= $limit) {
                    break;
                }
                if (self::notReady($o) !== '' || (!$s['send_cod'] && $o['payment_status'] !== 'paid')) {
                    continue;
                }
                $tried++;
                try {
                    self::push((int) $o['id'], true, $by);
                    $out['sent']++;
                    if (self::opt('login_error') !== '') {
                        self::put('login_error', '');          // the login works again
                    }
                } catch (ApiException $e) {
                    $out['failed']++;
                    $out['errors'][] = $o['order_number'] . ': ' . $e->getMessage();
                    if (self::isLoginError($e->getMessage())) {
                        // Shiprocket refuses the login: stop here (the other orders would fail the same way) and show it on the Orders page
                        self::put('login_error', time() . '|' . $e->getMessage());
                        app_log('Shiprocket login refused: ' . $e->getMessage());
                        break;
                    }
                }
            }
        }
        if ($s['auto_cancel']) {
            foreach (Database::all("SELECT s.order_id FROM shiprocket_orders s JOIN orders o ON o.id = s.order_id
                WHERE s.state = 'sent' AND o.fulfillment_status = 'cancelled' AND (s.sr_status IS NULL OR s.sr_status NOT REGEXP 'PICKED|TRANSIT|DELIVER|RTO|SHIPPED') LIMIT 10") as $r) {
                try {
                    self::cancel((int) $r['order_id'], $by);
                    $out['cancelled']++;
                } catch (ApiException $e) {
                    Database::execute('UPDATE shiprocket_orders SET error = ? WHERE order_id = ?', [mb_substr('Not cancelled in Shiprocket: ' . $e->getMessage(), 0, 1000), (int) $r['order_id']]);
                    $out['errors'][] = 'Cancel #' . $r['order_id'] . ': ' . $e->getMessage();
                }
            }
        }
        if ($manual || (int) self::opt('last_track', '0') < time() - self::TRACK_SECONDS) {
            self::put('last_track', (string) time());
            // the latest Shiprocket orders in one go: status + AWB of orders whose courier was assigned in Shiprocket itself
            try {
                $out['tracked'] += self::syncList();
            } catch (\Throwable $e) {
                $out['errors'][] = 'Status list: ' . $e->getMessage();
                if (self::isLoginError($e->getMessage())) {
                    self::put('login_error', time() . '|' . $e->getMessage());
                }
            }
            foreach (Database::all("SELECT s.order_id FROM shiprocket_orders s JOIN orders o ON o.id = s.order_id
                WHERE s.state = 'sent' AND s.awb IS NOT NULL AND o.fulfillment_status IN ('packed','shipped')
                  AND (s.tracked_at IS NULL OR s.tracked_at < NOW() - INTERVAL 25 MINUTE) ORDER BY s.tracked_at LIMIT 15") as $r) {
                try {
                    self::track((int) $r['order_id']);
                    $out['tracked']++;
                } catch (ApiException) {
                    Database::execute('UPDATE shiprocket_orders SET tracked_at = NOW() WHERE order_id = ?', [(int) $r['order_id']]);
                }
            }
        }
        if ($out['sent'] || $out['cancelled'] || $out['tracked']) {
            \App\Core\Cache::flush('pages');
        }
        return $out;
    }

    /**
     * Reads the newest Shiprocket orders (up to 300, newest first) and copies each one's status, AWB and courier to our order
     * (only orders that we sent: matched by the Shiprocket order id). Covers AWBs assigned by the team inside Shiprocket.
     * @return int orders updated
     */
    private static function syncList(): int
    {
        $n = 0;
        for ($page = 1; $page <= 3; $page++) {
            $j = self::ok(self::call('GET', '/orders?per_page=100&page=' . $page . '&sort=DESC&sort_by=id'), 'Shiprocket orders');
            $items = is_array($j['data'] ?? null) ? $j['data'] : [];
            if (!$items) {
                break;
            }
            $ids = array_values(array_filter(array_map(static fn($x) => (int) ($x['id'] ?? 0), $items)));
            $ours = $ids ? array_column(Database::all('SELECT order_id, sr_order_id, sr_status, awb FROM shiprocket_orders WHERE sr_order_id IN (' . implode(',', $ids) . ')'), null, 'sr_order_id') : [];
            foreach ($items as $x) {
                $row = $ours[(int) ($x['id'] ?? 0)] ?? null;
                if (!$row) {
                    continue;
                }
                $sh = is_array($x['shipments'] ?? null) ? ($x['shipments'][0] ?? []) : [];
                $awb = trim((string) ($sh['awb'] ?? $sh['awb_code'] ?? $x['awb_code'] ?? ''));
                $courier = trim((string) ($sh['courier'] ?? $sh['courier_name'] ?? $x['courier_name'] ?? ''));
                $status = strtoupper(trim((string) ($x['status'] ?? $sh['status'] ?? '')));
                if ($status === '' || ($status === (string) $row['sr_status'] && $awb === (string) $row['awb'])) {
                    continue;
                }
                if ($status === 'NEW' && $awb !== '') {
                    $status = 'AWB ASSIGNED';
                }
                self::applyStatus((int) $row['order_id'], $status, $awb, $courier);
                $n++;
            }
            if (count($items) < 100) {
                break;
            }
        }
        return $n;
    }

    // ------------------------------------------------------------------ for the admin pages

    public static function stats(): array
    {
        self::ensure();
        $c = [];
        foreach (Database::all('SELECT state, COUNT(*) n FROM shiprocket_orders GROUP BY state') as $r) {
            $c[$r['state']] = (int) $r['n'];
        }
        return ['sent' => $c['sent'] ?? 0, 'failed' => $c['failed'] ?? 0, 'cancelled' => $c['cancelled'] ?? 0];
    }

    public static function recent(): array
    {
        self::ensure();
        return array_map(static fn(array $r): array => [
            'order_id' => (int) $r['order_id'], 'number' => (string) $r['order_number'], 'name' => (string) $r['ship_name'],
            'state' => (string) $r['state'], 'status' => (string) $r['sr_status'], 'awb' => (string) $r['awb'], 'courier' => (string) $r['courier_name'],
            'error' => (string) $r['error'], 'at' => (string) $r['updated_at'],
        ], Database::all('SELECT s.*, o.order_number, o.ship_name FROM shiprocket_orders s JOIN orders o ON o.id = s.order_id ORDER BY (s.state = \'failed\') DESC, s.updated_at DESC LIMIT 40'));
    }

    /** Everything the order page shows in its Shiprocket box. */
    public static function forOrder(int $orderId): array
    {
        self::ensure();
        $o = self::order($orderId);
        $row = self::row($orderId);
        return [
            'connected' => self::connected(),
            'not_ready' => self::notReady($o),
            'row' => $row ? [
                'state' => $row['state'], 'sr_order_id' => $row['sr_order_id'] ? (int) $row['sr_order_id'] : null, 'shipment_id' => $row['shipment_id'] ? (int) $row['shipment_id'] : null,
                'awb' => (string) $row['awb'], 'courier' => (string) $row['courier_name'], 'status' => (string) $row['sr_status'],
                'pickup_at' => (string) $row['pickup_at'], 'etd' => (string) $row['etd'], 'error' => (string) $row['error'],
                'label_url' => (string) $row['label_url'], 'invoice_url' => (string) $row['invoice_url'],
                'track_url' => $row['awb'] ? 'https://shiprocket.co/tracking/' . rawurlencode((string) $row['awb']) : '',
            ] : null,
            'weight' => $row === null && self::notReady($o) === '' && self::opt('pickup') !== '' ? self::payload($o)['weight'] : null,
        ];
    }
}
