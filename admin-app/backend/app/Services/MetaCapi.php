<?php
/**
 * MetaCapi: the Meta Conversions API ("server-side pixel"). When a website order (or a payment link) is paid, the SERVER
 * tells Meta about the Purchase directly, so a sale is not lost when the customer's browser blocks the pixel (ad blocker,
 * iPhone privacy, page closed early).
 *
 *   - Same Pixel ID as Marketing > Meta Pixel. Needs an access token from Events Manager > the pixel > Settings >
 *     Conversions API > Generate access token. The token is saved encrypted (Core\Secret) and never shown again.
 *   - event_id = the order number, the same id the browser pixel uses for its Purchase: Meta keeps ONE of the two.
 *   - Customer details are sent only as SHA-256 fingerprints (phone, email, name, city, state, pincode, country), as Meta
 *     requires. The browser id cookies (_fbp, _fbc), IP address and browser name are sent as they are and are wiped
 *     from our database once the event was sent.
 *   - Sent after the page reached the customer (end of the request), so paying is never slower. A failed send is tried
 *     again up to 3 times (5 minutes apart). Test-gateway payments are never sent.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;
use App\Core\Secret;

final class MetaCapi
{
    private const TICK_SECONDS = 60;
    private const MAX_TRIES = 3;
    private const VERSION = 'v23.0';

    private static bool $kick = false;
    private static bool $ready = false;

    /** Tests can put a function here instead of really calling Meta: fn(string $url, string $body): array{status:int, body:string} */
    public static $http = null;
    /** Tests only: also send orders paid with the test gateway. */
    public static bool $sendTestPayments = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Database::execute("CREATE TABLE IF NOT EXISTS meta_capi_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'queued',
            tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
            visitor TEXT NULL,
            error VARCHAR(300) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_capi_order (order_id),
            KEY idx_capi_status (status, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    // ------------------------------------------------------------------ settings

    /** @return array{on:bool, token_saved:bool, test_code:string} */
    public static function settings(): array
    {
        return [
            'on'          => Orders::get('capi.on', '0') === '1',
            'token_saved' => self::token() !== '',
            'test_code'   => Orders::get('capi.test_code', ''),
        ];
    }

    private static function token(): string
    {
        $box = Orders::get('capi.token', '');
        return $box === '' ? '' : Secret::decrypt($box);
    }

    public static function save(array $in): array
    {
        self::ensure();
        $token = preg_replace('/\s+/', '', (string) ($in['token'] ?? '')) ?? '';
        if ($token !== '' && !preg_match('/^[A-Za-z0-9_\-.|]{20,1000}$/', $token)) {
            throw new ApiException('The access token looks wrong. Paste the whole token from Events Manager > Settings > Conversions API.', 422);
        }
        $code = strtoupper(trim((string) ($in['test_code'] ?? '')));
        if ($code !== '' && !preg_match('/^TEST[A-Z0-9]{1,30}$/', $code)) {
            throw new ApiException('The test event code looks wrong. It starts with TEST, like TEST12345 (Events Manager > Test events).', 422);
        }
        if (!empty($in['token_clear'])) {
            Orders::set('capi.token', '');
        } elseif ($token !== '') {
            Orders::set('capi.token', Secret::encrypt($token));
        }
        Orders::set('capi.test_code', $code);
        $on = !empty($in['on']);
        if ($on && (self::token() === '' || Pixel::get()['id'] === '')) {
            Orders::set('capi.on', '0');
            throw new ApiException('Saved, but the Conversions API is still OFF: the Pixel ID (above) and the access token are needed first.', 422);
        }
        Orders::set('capi.on', $on ? '1' : '0');
        return self::settings();
    }

    /** The last events, newest first, for the settings page. */
    public static function recent(int $n = 15): array
    {
        self::ensure();
        return array_map(static fn($r) => [
            'number' => (string) $r['order_number'], 'status' => (string) $r['status'], 'tries' => (int) $r['tries'],
            'error' => (string) ($r['error'] ?? ''), 'at' => (string) $r['updated_at'],
        ], Database::all('SELECT e.*, o.order_number FROM meta_capi_events e JOIN orders o ON o.id = e.order_id ORDER BY e.id DESC LIMIT ' . max(1, min(50, $n))));
    }

    // ------------------------------------------------------------------ the visitor and the event

    /** The browser details Meta uses to match the sale to the ad click. Saved with the checkout attempt (checkout / payment link). */
    public static function visitor(): array
    {
        $ck = static fn(string $k): string => mb_substr(preg_replace('/[^A-Za-z0-9._\-]/', '', (string) ($_COOKIE[$k] ?? '')) ?? '', 0, 300);
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        return [
            'fbp' => $ck('_fbp'),
            'fbc' => $ck('_fbc'),
            'ip'  => client_ip(),
            'ua'  => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400),
            'url' => preg_match('#^https://#', $ref) ? mb_substr($ref, 0, 500) : '',
        ];
    }

    /** An order was paid: remember to send its Purchase (once). $gateway 'test' = a test payment, never sent. */
    public static function queue(int $orderId, array $visitor, string $gateway = ''): void
    {
        if (Orders::get('capi.on', '0') !== '1' || !Pixel::active() || ($gateway === 'test' && !self::$sendTestPayments)) {
            return;
        }
        try {
            self::ensure();
            Database::execute("INSERT IGNORE INTO meta_capi_events (order_id, status, visitor) VALUES (?, 'queued', ?)",
                [$orderId, json_encode($visitor, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
            self::$kick = true;
        } catch (\Throwable $e) {
            app_log('meta capi queue: ' . $e->getMessage());       // the order itself must never fail because of this
        }
    }

    /** Called at the end of requests. Cheap: does nothing unless an order was just paid or a minute has passed. */
    public static function tick(): void
    {
        $file = STORAGE_PATH . '/cache/capi.tick';
        $last = @filemtime($file) ?: 0;
        if (!self::$kick && $last > time() - self::TICK_SECONDS) {
            return;
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @touch($file);
        if (Orders::get('capi.on', '0') !== '1') {
            return;
        }
        if (function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') {
            @fastcgi_finish_request();
        }
        try {
            self::run(10);
        } catch (\Throwable $e) {
            app_log('Meta CAPI tick: ' . $e->getMessage());
        }
    }

    /** Sends the waiting events (and tries failed ones again). @return array{sent:int, failed:int} */
    public static function run(int $limit = 10): array
    {
        $out = ['sent' => 0, 'failed' => 0];
        self::ensure();
        $rows = Database::all("SELECT * FROM meta_capi_events
            WHERE status = 'queued'
               OR (status = 'failed' AND tries < ? AND updated_at < NOW() - INTERVAL 5 MINUTE)
               OR (status = 'sending' AND tries < ? AND updated_at < NOW() - INTERVAL 10 MINUTE)
            ORDER BY id LIMIT " . max(1, $limit), [self::MAX_TRIES, self::MAX_TRIES]);
        foreach ($rows as $m) {
            $took = Database::execute("UPDATE meta_capi_events SET status = 'sending', tries = tries + 1 WHERE id = ? AND status = ? AND updated_at = ?", [(int) $m['id'], (string) $m['status'], (string) $m['updated_at']]);
            if ($took === 0) {
                continue;
            }
            $tries = (int) $m['tries'] + 1;
            $o = Database::one('SELECT * FROM orders WHERE id = ?', [(int) $m['order_id']]);
            if (!$o) {
                Database::execute("UPDATE meta_capi_events SET status = 'failed', tries = ?, error = 'order not found', visitor = NULL WHERE id = ?", [self::MAX_TRIES, (int) $m['id']]);
                continue;
            }
            $visitor = json_decode((string) ($m['visitor'] ?? ''), true);
            try {
                self::post([self::purchase($o, is_array($visitor) ? $visitor : [])]);
                // sent: the browser details are not needed any more
                Database::execute("UPDATE meta_capi_events SET status = 'sent', error = NULL, visitor = NULL WHERE id = ?", [(int) $m['id']]);
                $out['sent']++;
            } catch (\Throwable $e) {
                $err = mb_substr($e->getMessage(), 0, 300);
                $last = $tries >= self::MAX_TRIES;
                Database::execute('UPDATE meta_capi_events SET status = ?, error = ?' . ($last ? ', visitor = NULL' : '') . ' WHERE id = ?', ['failed', $err, (int) $m['id']]);
                app_log('meta capi send failed for order ' . $o['order_number'] . ': ' . $err);
                $out['failed']++;
            }
        }
        return $out;
    }

    /** The Purchase event of an order, as Meta wants it. */
    public static function purchase(array $o, array $v): array
    {
        $items = Database::all('SELECT variant_id, quantity, price FROM order_items WHERE order_id = ? ORDER BY id', [(int) $o['id']]);
        $ids = Pixel::contentIds(array_map(static fn($i) => (int) $i['variant_id'], $items));
        $contents = [];
        $n = 0;
        foreach ($items as $i) {
            $vid = (string) (int) $i['variant_id'];
            if ((int) $vid <= 0) {
                continue;
            }
            $contents[] = ['id' => $ids[$vid] ?? $vid, 'quantity' => (int) $i['quantity'], 'item_price' => round((float) $i['price'], 2)];
            $n += (int) $i['quantity'];
        }
        $name = preg_split('/\s+/', trim((string) ($o['ship_name'] ?? ''))) ?: [];
        $first = (string) ($name[0] ?? '');
        $lastName = count($name) > 1 ? (string) end($name) : '';
        $phone = Orders::phone10((string) ($o['phone'] ?? ''));
        $user = array_filter([
            'ph'          => preg_match('/^[6-9]\d{9}$/', $phone) ? [self::h('91' . $phone)] : null,
            'em'          => filter_var((string) ($o['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? [self::h((string) $o['email'])] : null,
            'fn'          => $first !== '' ? [self::h($first)] : null,
            'ln'          => $lastName !== '' ? [self::h($lastName)] : null,
            'ct'          => self::place((string) ($o['ship_city'] ?? '')),
            'st'          => self::place((string) ($o['ship_state'] ?? '')),
            'zp'          => preg_match('/^\d{6}$/', (string) ($o['ship_pincode'] ?? '')) ? [self::h((string) $o['ship_pincode'])] : null,
            'country'     => [self::h('in')],
            'external_id' => $phone !== '' ? [self::h('91' . $phone)] : null,
            'client_ip_address' => ($v['ip'] ?? '') !== '' ? (string) $v['ip'] : null,
            'client_user_agent' => ($v['ua'] ?? '') !== '' ? (string) $v['ua'] : null,
            'fbp'         => ($v['fbp'] ?? '') !== '' ? (string) $v['fbp'] : null,
            'fbc'         => ($v['fbc'] ?? '') !== '' ? (string) $v['fbc'] : null,
        ], static fn($x) => $x !== null);
        $site = rtrim((string) config('app.url', ''), '/');
        $placed = strtotime((string) ($o['placed_at'] ?? '')) ?: time();
        return [
            'event_name'       => 'Purchase',
            'event_time'       => min(time(), max(time() - 6 * 86400, $placed)),          // Meta refuses events older than 7 days
            'event_id'         => (string) $o['order_number'],                              // = the browser Purchase eventID
            'action_source'    => 'website',
            'event_source_url' => ($v['url'] ?? '') !== '' ? (string) $v['url'] : ($site !== '' ? $site . '/checkout' : null),
            'user_data'        => $user,
            'custom_data'      => [
                'currency'     => 'INR',
                'value'        => round((float) $o['total'], 2),
                'order_id'     => (string) $o['order_number'],
                'content_type' => 'product',
                'content_ids'  => array_column($contents, 'id'),
                'contents'     => $contents,
                'num_items'    => $n,
            ],
        ];
    }

    /** SHA-256 of the trimmed, lower-case value (what Meta wants for customer details). */
    private static function h(string $s): string
    {
        return hash('sha256', mb_strtolower(trim($s)));
    }

    /** City / state: lower case without spaces or punctuation, then SHA-256. */
    private static function place(string $s): ?array
    {
        $s = preg_replace('/[^a-z]/', '', mb_strtolower($s)) ?? '';
        return $s !== '' ? [hash('sha256', $s)] : null;
    }

    /** Sends events to Meta. @return array the answer of Meta */
    private static function post(array $events, string $testCode = ''): array
    {
        $px = Pixel::get()['id'];
        $token = self::token();
        if ($px === '' || $token === '') {
            throw new ApiException('Pixel ID or access token missing', 422);
        }
        $testCode = $testCode !== '' ? $testCode : Orders::get('capi.test_code', '');
        $body = ['data' => array_map(static fn($e) => array_filter($e, static fn($x) => $x !== null), $events)];
        if ($testCode !== '') {
            $body['test_event_code'] = $testCode;
        }
        $body['access_token'] = $token;                       // in the body, not the address (addresses end up in logs)
        $url = 'https://graph.facebook.com/' . self::VERSION . '/' . rawurlencode($px) . '/events';
        $r = self::http($url, (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $j = json_decode($r['body'], true);
        if ($r['status'] >= 200 && $r['status'] < 300 && is_array($j) && (int) ($j['events_received'] ?? 0) >= 1) {
            return $j;
        }
        $why = is_array($j) ? (string) ($j['error']['error_user_msg'] ?? $j['error']['message'] ?? '') : '';
        throw new ApiException('Meta said ' . ($r['status'] ?: 'no answer') . ($why !== '' ? ': ' . $why : ''), 502);
    }

    /** "Send test event": a sample Purchase that shows only in Events Manager > Test events (needs the test code). */
    public static function test(string $code): array
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/^TEST[A-Z0-9]{1,30}$/', $code)) {
            throw new ApiException('Type the test event code first (Events Manager > your pixel > Test events, it starts with TEST).', 422);
        }
        $ev = [
            'event_name' => 'Purchase', 'event_time' => time(), 'event_id' => 'TEST-' . bin2hex(random_bytes(4)), 'action_source' => 'website',
            'event_source_url' => rtrim((string) config('app.url', ''), '/') . '/checkout',
            'user_data' => ['country' => [self::h('in')], 'client_ip_address' => client_ip(), 'client_user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'TM admin'), 0, 400)],
            'custom_data' => ['currency' => 'INR', 'value' => 1, 'content_type' => 'product', 'num_items' => 1],
        ];
        $j = self::post([$ev], $code);
        return ['ok' => true, 'received' => (int) ($j['events_received'] ?? 0)];
    }

    private static function http(string $url, string $body): array
    {
        if (is_callable(self::$http)) {
            return (self::$http)($url, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new ApiException('could not reach Meta (' . $err . ')', 502);
        }
        return ['status' => $code, 'body' => (string) $raw];
    }
}
