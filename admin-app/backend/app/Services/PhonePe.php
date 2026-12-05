<?php
/**
 * PhonePe: the PhonePe Payment Gateway (Standard Checkout, API v2) for the checkout and for payment links.
 *
 *   TEST mode  -> https://api-preprod.phonepe.com/apis/pg-sandbox   (PhonePe's sandbox, use the TEST client id / secret)
 *   LIVE mode  -> https://api.phonepe.com/apis/pg                   (real money; the login is on .../apis/identity-manager)
 *
 * How a payment goes:
 *   1. start()     gets a login token (client id + secret, kept until it expires), creates the payment at PhonePe
 *                  (/checkout/v2/pay) and sends the customer to PhonePe's secure payment page.
 *   2. The customer comes back to /tm-checkout/phonepe-return?t=..., and PhonePe also calls our webhook. Neither is trusted on
 *      its own: reconcile() always asks PhonePe for the order status (/checkout/v2/order/{id}/status, the source of truth),
 *      checks the amount, and only then calls Checkout::confirm(), which creates / settles the order once.
 *   3. While a payment is still pending, the thank-you page asks again every few seconds (Checkout::order -> reconcile).
 *   The webhook is accepted only with the Authorization header PhonePe makes from the webhook username + password
 *   (SHA256 of "username:password"), set in the PhonePe dashboard and in Settings > Payments & checkout.
 *
 * Secrets (client secret, webhook password) are saved encrypted (Core\Secret) and never shown again.
 * Money: paise everywhere (PhonePe uses paise too).
 */

declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/Gateways.php';      // the PaymentGateway interface lives there

use App\Core\Database;

final class PhonePe implements PaymentGateway
{
    /** Tests can put a function here instead of really calling PhonePe: fn(string $method, string $url, array $headers, string $body): array{status:int, body:string} */
    public static $transport = null;

    public function id(): string
    {
        return 'phonepe';
    }

    public function label(): string
    {
        return 'PhonePe' . (self::env() === 'test' ? ' (test / sandbox mode)' : '') . (self::configured() ? '' : ' - add the client id and secret below first');
    }

    // ------------------------------------------------------------------ settings

    public static function env(): string
    {
        return Orders::get('phonepe.env', 'test') === 'live' ? 'live' : 'test';
    }

    public static function clientId(): string
    {
        return trim(Orders::get('phonepe.client_id', ''));
    }

    public static function clientVersion(): string
    {
        $v = trim(Orders::get('phonepe.client_version', '1'));
        return $v !== '' ? $v : '1';
    }

    private static function secret(string $key): string
    {
        $raw = trim(Orders::get($key, ''));
        return $raw === '' ? '' : \App\Core\Secret::decrypt($raw);
    }

    public static function webhookUser(): string
    {
        return trim(Orders::get('phonepe.hook_user', ''));
    }

    public static function configured(): bool
    {
        return self::clientId() !== '' && self::secret('phonepe.client_secret') !== '';
    }

    public static function secretSaved(): bool
    {
        return self::secret('phonepe.client_secret') !== '';
    }

    public static function hookPassSaved(): bool
    {
        return self::secret('phonepe.hook_pass') !== '';
    }

    /** @param array<string,mixed> $in phonepe_env, phonepe_client_id, phonepe_client_version, phonepe_client_secret, phonepe_hook_user, phonepe_hook_pass (empty secret / password = keep the saved one) */
    public static function saveSettings(array $in): void
    {
        $before = self::env() . '|' . self::clientId() . '|' . self::clientVersion();
        if (array_key_exists('phonepe_env', $in)) {
            Orders::set('phonepe.env', ($in['phonepe_env'] ?? '') === 'live' ? 'live' : 'test');
        }
        if (array_key_exists('phonepe_client_id', $in)) {
            Orders::set('phonepe.client_id', substr(preg_replace('/[^A-Za-z0-9_.-]/', '', (string) $in['phonepe_client_id']) ?? '', 0, 100));
        }
        if (array_key_exists('phonepe_client_version', $in)) {
            $v = preg_replace('/\D/', '', (string) $in['phonepe_client_version']) ?? '';
            Orders::set('phonepe.client_version', $v !== '' ? substr($v, 0, 4) : '1');
        }
        $sec = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) ($in['phonepe_client_secret'] ?? '')) ?? '';
        if ($sec !== '') {
            Orders::set('phonepe.client_secret', \App\Core\Secret::encrypt(substr($sec, 0, 200)));
            $before = '';
        }
        if (array_key_exists('phonepe_hook_user', $in)) {
            Orders::set('phonepe.hook_user', mb_substr(trim((string) $in['phonepe_hook_user']), 0, 100));
        }
        $pass = trim((string) ($in['phonepe_hook_pass'] ?? ''));
        if ($pass !== '') {
            Orders::set('phonepe.hook_pass', \App\Core\Secret::encrypt(mb_substr($pass, 0, 200)));
        }
        if ($before !== self::env() . '|' . self::clientId() . '|' . self::clientVersion()) {
            self::forgetToken();          // other account / mode: log in again
        }
    }

    private static function origin(): string
    {
        $o = rtrim((string) config('app.url', ''), '/');
        if ($o === '') {
            $o = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        return $o;
    }

    public static function webhookUrl(): string
    {
        return self::origin() . '/tm-checkout/phonepe-webhook';
    }

    /** Payments + status (tests may point it elsewhere with config phonepe.base_url). */
    private static function pgBase(): string
    {
        $t = (string) config('phonepe.base_url', '');
        if ($t !== '') {
            return rtrim($t, '/');
        }
        return self::env() === 'live' ? 'https://api.phonepe.com/apis/pg' : 'https://api-preprod.phonepe.com/apis/pg-sandbox';
    }

    /** The login address is different from the payments address on live (not only the host). */
    private static function authUrl(): string
    {
        $t = (string) config('phonepe.base_url', '');
        if ($t !== '') {
            return rtrim($t, '/') . '/v1/oauth/token';
        }
        return self::env() === 'live' ? 'https://api.phonepe.com/apis/identity-manager/v1/oauth/token' : 'https://api-preprod.phonepe.com/apis/pg-sandbox/v1/oauth/token';
    }

    // ------------------------------------------------------------------ talking to PhonePe

    /** @return array{status:int, body:string} */
    private static function http(string $method, string $url, array $headers, string $body = ''): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $headers, $body);
        }
        $ch = curl_init($url);
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false];
        if ($method === 'POST') {
            $opt[CURLOPT_POST] = true;
            $opt[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opt);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new \RuntimeException('Could not reach PhonePe: ' . $err);
        }
        return ['status' => $code, 'body' => (string) $raw];
    }

    private static function tokenFile(): string
    {
        return STORAGE_PATH . '/cache/phonepe_token_' . substr(hash('sha256', self::env() . '|' . self::clientId()), 0, 16) . '.json';
    }

    public static function forgetToken(): void
    {
        foreach (glob(STORAGE_PATH . '/cache/phonepe_token_*.json') ?: [] as $f) {
            @unlink($f);
        }
    }

    /** Login token (O-Bearer), kept on disk until a minute before it expires. */
    private static function token(bool $fresh = false): string
    {
        $file = self::tokenFile();
        if (!$fresh && is_file($file)) {
            $c = json_decode((string) file_get_contents($file), true);
            if (is_array($c) && !empty($c['t']) && (int) ($c['exp'] ?? 0) > time() + 60) {
                return \App\Core\Secret::decrypt((string) $c['t']);
            }
        }
        if (!self::configured()) {
            throw new \RuntimeException('PhonePe is not set up: save the client id and client secret first.');
        }
        $res = self::http('POST', self::authUrl(), ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query([
            'client_id' => self::clientId(), 'client_version' => self::clientVersion(), 'client_secret' => self::secret('phonepe.client_secret'), 'grant_type' => 'client_credentials',
        ]));
        $j = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($j) || empty($j['access_token'])) {
            throw new \RuntimeException('PhonePe did not accept the login (HTTP ' . $res['status'] . '). Check the client id, client version, client secret and the mode (test / live).');
        }
        $exp = (int) ($j['expires_at'] ?? 0);
        if ($exp < time() + 120) {
            $exp = time() + 3000;
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @file_put_contents($file, json_encode(['t' => \App\Core\Secret::encrypt((string) $j['access_token']), 'exp' => $exp]), LOCK_EX);
        return (string) $j['access_token'];
    }

    /** A call with the login token; logs in again once if PhonePe says the token is no longer valid. */
    private static function api(string $method, string $path, ?array $json = null): array
    {
        for ($try = 0; $try < 2; $try++) {
            $res = self::http($method, self::pgBase() . $path, array_filter([
                'Content-Type: application/json', 'Accept: application/json', 'Authorization: O-Bearer ' . self::token($try > 0),
            ]), $json !== null ? (string) json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '');
            if ($res['status'] === 401 && $try === 0) {
                continue;
            }
            $j = json_decode($res['body'], true);
            if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($j)) {
                $why = is_array($j) ? (string) ($j['message'] ?? $j['code'] ?? '') : '';
                throw new \RuntimeException('PhonePe answered HTTP ' . $res['status'] . ($why !== '' ? ': ' . mb_substr($why, 0, 200) : '') . '.');
            }
            return $j;
        }
        throw new \RuntimeException('PhonePe did not accept the login.');
    }

    // ------------------------------------------------------------------ start a payment

    /** @return array{order_id:string, url:string} */
    private static function create(string $merchantOrderId, int $amountPaise, string $token, string $message): array
    {
        $j = self::api('POST', '/checkout/v2/pay', [
            'merchantOrderId' => $merchantOrderId,
            'amount' => $amountPaise,
            'expireAfter' => 1200,                     // 20 minutes to finish the payment
            'metaInfo' => ['udf1' => $token],
            'paymentFlow' => [
                'type' => 'PG_CHECKOUT',
                'message' => $message,
                'merchantUrls' => ['redirectUrl' => self::origin() . '/tm-checkout/phonepe-return?t=' . rawurlencode($token)],
            ],
        ]);
        $url = (string) ($j['redirectUrl'] ?? '');
        if (!preg_match('#^https://[a-z0-9.-]+\.phonepe\.com/#i', $url) && (string) config('phonepe.base_url', '') === '') {
            throw new \RuntimeException('PhonePe did not send a payment page address.');
        }
        return ['order_id' => (string) ($j['orderId'] ?? ''), 'url' => $url];
    }

    public function start(array $attempt, int $amountPaise, array $opts): array
    {
        if ($amountPaise < 100) {
            throw new \RuntimeException('PhonePe needs at least Rs. 1.');
        }
        $mo = 'TM' . (int) $attempt['id'] . 'T' . strtoupper(bin2hex(random_bytes(4)));      // our id for this payment (unique, max 63 chars)
        $r = self::create($mo, $amountPaise, (string) $attempt['token'], 'TM Perfume House order');
        return ['type' => 'redirect', 'url' => $r['url'], 'ref' => $mo];
    }

    /** "Test connection" in the admin: logs in and creates a Rs. 1 payment that nobody pays (no money moves). */
    public static function selfTest(): array
    {
        if (!self::configured()) {
            return ['ok' => false, 'message' => 'Save the client id and client secret first.'];
        }
        try {
            self::token(true);
            self::create('TMTEST' . strtoupper(bin2hex(random_bytes(5))), 100, str_repeat('0', 32), 'Connection test');
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        return ['ok' => true, 'message' => 'Connected to PhonePe ' . (self::env() === 'live' ? 'LIVE' : 'TEST (sandbox)') . '. The client id, secret and mode are correct.'];
    }

    // ------------------------------------------------------------------ the answer

    /** PhonePe's answer for one of our payments: COMPLETED | FAILED | PENDING, with the amount and its transaction id. */
    public static function status(string $merchantOrderId): array
    {
        $j = self::api('GET', '/checkout/v2/order/' . rawurlencode($merchantOrderId) . '/status?details=false');
        $txn = '';
        $mode = '';
        foreach (array_reverse((array) ($j['paymentDetails'] ?? [])) as $d) {
            if (is_array($d) && strtoupper((string) ($d['state'] ?? '')) === 'COMPLETED') {
                $txn = (string) ($d['transactionId'] ?? '');
                $mode = (string) ($d['paymentMode'] ?? '');
                break;
            }
        }
        return ['state' => strtoupper((string) ($j['state'] ?? '')), 'amount' => (int) ($j['amount'] ?? 0), 'order_id' => (string) ($j['orderId'] ?? ''), 'txn' => $txn, 'mode' => $mode];
    }

    /**
     * Ask PhonePe about a payment of ours and settle it (the only place that marks a PhonePe payment paid).
     * @param array<string,mixed> $a the checkout_attempts row
     * @return string paid | pending | failed | error
     */
    public static function reconcile(array $a, ?string $ref = null): string
    {
        if ((string) $a['status'] === 'paid') {
            return 'paid';
        }
        $ref = $ref ?? (string) ($a['gateway_ref'] ?? '');            // an earlier payment of this checkout (see Cashfree::reconcile)
        if ($ref === '' || (string) ($a['gateway'] ?? '') !== 'phonepe') {
            return 'error';
        }
        try {
            $s = self::status($ref);
        } catch (\Throwable $e) {
            app_log('phonepe status error: ref=' . $ref . ' ' . $e->getMessage());
            return 'error';
        }
        if ($s['state'] === 'COMPLETED') {
            if ($s['amount'] < (int) $a['pay_now']) {
                app_log('phonepe amount mismatch: ref=' . $ref . ' paid=' . $s['amount'] . ' expected=' . $a['pay_now']);
                Database::execute("UPDATE checkout_attempts SET status = 'failed' WHERE id = ? AND status = 'awaiting_payment'", [(int) $a['id']]);
                return 'failed';
            }
            $r = Checkout::confirm((string) $a['token'], mb_substr($s['txn'] !== '' ? $s['txn'] : ($s['order_id'] !== '' ? $s['order_id'] : $ref), 0, 150), $s['amount']);
            if (!$r['ok']) {
                app_log('phonepe confirm failed: ref=' . $ref . ' ' . ($r['error'] ?? ''));
                return 'failed';
            }
            return 'paid';
        }
        if ($s['state'] === 'FAILED') {
            Database::execute("UPDATE checkout_attempts SET status = 'failed' WHERE id = ? AND status = 'awaiting_payment'", [(int) $a['id']]);
            return 'failed';
        }
        return 'pending';
    }

    /** The customer is back from PhonePe (?t=token). @return string where to send them */
    public static function returned(string $token): string
    {
        Checkout::ensure();
        $token = preg_replace('/[^a-f0-9]/', '', strtolower($token)) ?? '';
        $a = strlen($token) === 32 ? Database::one('SELECT * FROM checkout_attempts WHERE token = ?', [$token]) : null;
        if (!$a) {
            return '/checkout';
        }
        $st = self::reconcile($a);
        if ($st === 'failed') {
            $fresh = Database::one('SELECT * FROM checkout_attempts WHERE id = ?', [(int) $a['id']]) ?: $a;
            return (string) $fresh['status'] === 'paid' ? '/checkout/thank-you?t=' . $token : Checkout::failUrl($fresh);
        }
        return '/checkout/thank-you?t=' . $token;        // paid, or pending: the thank-you page waits and asks again
    }

    /** PhonePe's server message. Accepted only with the right Authorization header; the status is then asked from PhonePe. */
    public static function webhook(string $authHeader, string $body): array
    {
        $user = self::webhookUser();
        $pass = self::secret('phonepe.hook_pass');
        if ($user === '' || $pass === '') {
            app_log('phonepe webhook ignored: the webhook username / password are not saved in Settings > Payments & checkout');
            return ['ok' => false, 'state' => 'not_set_up'];
        }
        $want = hash('sha256', $user . ':' . $pass);
        $given = strtolower(trim(preg_replace('/^(SHA256|Bearer|Basic)\s+/i', '', trim($authHeader)) ?? ''));
        if ($given === '' || !hash_equals($want, $given)) {
            app_log('phonepe webhook NOT verified (Authorization header did not match)');
            return ['ok' => false, 'state' => 'unverified'];
        }
        $j = json_decode($body, true);
        $mo = is_array($j) ? (string) ($j['payload']['merchantOrderId'] ?? '') : '';
        if ($mo === '' || !preg_match('/^[A-Za-z0-9_-]{1,63}$/', $mo)) {
            return ['ok' => true, 'state' => 'ignored'];         // e.g. a refund event: nothing to settle here
        }
        Checkout::ensure();
        $a = Database::one("SELECT * FROM checkout_attempts WHERE gateway = 'phonepe' AND gateway_ref = ?", [$mo]);
        if (!$a && preg_match('/^TM(\d+)T[0-9A-F]+$/', $mo, $m)) {
            $a = Database::one("SELECT * FROM checkout_attempts WHERE gateway = 'phonepe' AND id = ?", [(int) $m[1]]);
        }
        if (!$a) {
            app_log('phonepe webhook for an unknown payment: ' . $mo);
            return ['ok' => true, 'state' => 'unknown'];
        }
        return ['ok' => true, 'state' => self::reconcile($a, $mo)];
    }
}
