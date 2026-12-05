<?php
/**
 * Cashfree: the Cashfree Payment Gateway (PG API, version 2023-08-01) for the checkout and for payment links.
 *
 *   TEST mode  -> https://sandbox.cashfree.com/pg   (sandbox App ID / Secret key from the Cashfree test dashboard)
 *   LIVE mode  -> https://api.cashfree.com/pg       (real money)
 *
 * How a payment goes:
 *   1. start() creates the order at Cashfree (/orders) and keeps its payment_session_id for 30 minutes. The customer goes to
 *      /tm-checkout/cashfree-pay?t=..., a small page of ours that opens Cashfree's secure checkout with Cashfree's own script.
 *   2. The customer comes back to /tm-checkout/cashfree-return?t=..., and Cashfree also calls our webhook. Neither is trusted on
 *      its own: reconcile() always asks Cashfree for the order (/orders/{id}, the source of truth), checks the amount, and only
 *      then calls Checkout::confirm(), which creates / settles the order once.
 *   3. While a payment is still pending, the thank-you page asks again every few seconds (Checkout::order -> reconcile).
 *   The webhook is accepted only with Cashfree's signature: base64(HMAC-SHA256(timestamp + body, secret key)).
 *
 * The secret key is saved encrypted (Core\Secret) and never shown again. Money: paise inside, rupees towards Cashfree.
 */

declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/Gateways.php';      // the PaymentGateway interface lives there

use App\Core\Cache;
use App\Core\Database;

final class Cashfree implements PaymentGateway
{
    private const API_VERSION = '2023-08-01';

    /** Tests can put a function here instead of really calling Cashfree: fn(string $method, string $url, array $headers, string $body): array{status:int, body:string} */
    public static $transport = null;

    public function id(): string
    {
        return 'cashfree';
    }

    public function label(): string
    {
        return 'Cashfree' . (self::env() === 'test' ? ' (test / sandbox mode)' : '') . (self::configured() ? '' : ' - add the App ID and Secret key below first');
    }

    // ------------------------------------------------------------------ settings

    public static function env(): string
    {
        return Orders::get('cashfree.env', 'test') === 'live' ? 'live' : 'test';
    }

    public static function appId(): string
    {
        return trim(Orders::get('cashfree.app_id', ''));
    }

    private static function secretKey(): string
    {
        $raw = trim(Orders::get('cashfree.secret', ''));
        return $raw === '' ? '' : \App\Core\Secret::decrypt($raw);
    }

    public static function configured(): bool
    {
        return self::appId() !== '' && self::secretKey() !== '';
    }

    public static function secretSaved(): bool
    {
        return self::secretKey() !== '';
    }

    /** @param array<string,mixed> $in cashfree_env, cashfree_app_id, cashfree_secret (empty secret = keep the saved one) */
    public static function saveSettings(array $in): void
    {
        if (array_key_exists('cashfree_env', $in)) {
            Orders::set('cashfree.env', ($in['cashfree_env'] ?? '') === 'live' ? 'live' : 'test');
        }
        if (array_key_exists('cashfree_app_id', $in)) {
            Orders::set('cashfree.app_id', substr(preg_replace('/[^A-Za-z0-9_.-]/', '', (string) $in['cashfree_app_id']) ?? '', 0, 100));
        }
        $sec = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) ($in['cashfree_secret'] ?? '')) ?? '';
        if ($sec !== '') {
            Orders::set('cashfree.secret', \App\Core\Secret::encrypt(substr($sec, 0, 300)));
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
        return self::origin() . '/tm-checkout/cashfree-webhook';
    }

    /** Tests may point it elsewhere with config cashfree.base_url. */
    private static function base(): string
    {
        $t = (string) config('cashfree.base_url', '');
        if ($t !== '') {
            return rtrim($t, '/');
        }
        return self::env() === 'live' ? 'https://api.cashfree.com/pg' : 'https://sandbox.cashfree.com/pg';
    }

    /** "sandbox" or "production" for Cashfree's own checkout script. */
    public static function sdkMode(): string
    {
        return self::env() === 'live' ? 'production' : 'sandbox';
    }

    // ------------------------------------------------------------------ talking to Cashfree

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
            throw new \RuntimeException('Could not reach Cashfree: ' . $err);
        }
        return ['status' => $code, 'body' => (string) $raw];
    }

    private static function api(string $method, string $path, ?array $json = null): array
    {
        if (!self::configured()) {
            throw new \RuntimeException('Cashfree is not set up: save the App ID and Secret key first.');
        }
        $res = self::http($method, self::base() . $path, [
            'Content-Type: application/json', 'Accept: application/json',
            'x-api-version: ' . self::API_VERSION, 'x-client-id: ' . self::appId(), 'x-client-secret: ' . self::secretKey(),
        ], $json !== null ? (string) json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '');
        $j = json_decode($res['body'], true);
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new \RuntimeException('Cashfree did not accept the App ID / Secret key (HTTP ' . $res['status'] . '). Check them and the mode (test / live).');
        }
        if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($j)) {
            $why = is_array($j) ? (string) ($j['message'] ?? $j['code'] ?? '') : '';
            throw new \RuntimeException('Cashfree answered HTTP ' . $res['status'] . ($why !== '' ? ': ' . mb_substr($why, 0, 200) : '') . '.');
        }
        return $j;
    }

    // ------------------------------------------------------------------ start a payment

    /** @return array{session:string, cf_order_id:string} */
    private static function create(string $orderId, int $amountPaise, string $token, string $phone, string $name): array
    {
        $phone = preg_replace('/\D/', '', $phone) ?? '';
        $phone = strlen($phone) >= 10 ? substr($phone, -10) : '9999999999';
        $j = self::api('POST', '/orders', [
            'order_id' => $orderId,
            'order_amount' => round($amountPaise / 100, 2),
            'order_currency' => 'INR',
            'customer_details' => [
                'customer_id' => 'c' . $phone,
                'customer_phone' => $phone,
                'customer_name' => mb_substr(trim($name) !== '' ? trim($name) : 'Customer', 0, 100),
            ],
            'order_meta' => [
                'return_url' => self::origin() . '/tm-checkout/cashfree-return?t=' . rawurlencode($token),
                'notify_url' => self::webhookUrl(),
            ],
            'order_note' => 'TM Perfume House order',
            'order_expiry_time' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]);
        $sid = (string) ($j['payment_session_id'] ?? '');
        if ($sid === '') {
            throw new \RuntimeException('Cashfree did not send a payment session.');
        }
        return ['session' => $sid, 'cf_order_id' => (string) ($j['cf_order_id'] ?? '')];
    }

    public function start(array $attempt, int $amountPaise, array $opts): array
    {
        if ($amountPaise < 100) {
            throw new \RuntimeException('Cashfree needs at least Rs. 1.');
        }
        $oid = 'TM' . (int) $attempt['id'] . 'C' . strtoupper(bin2hex(random_bytes(4)));     // our id for this payment (unique, max 45 chars)
        $token = (string) $attempt['token'];
        $r = self::create($oid, $amountPaise, $token, (string) ($attempt['phone'] ?? ''), (string) ($attempt['name'] ?? ''));
        Cache::put('cashfree.sess.' . $token, $r['session'], 1800);
        return ['type' => 'redirect', 'url' => '/tm-checkout/cashfree-pay?t=' . rawurlencode($token), 'ref' => $oid];
    }

    /** The page that opens Cashfree's checkout (its own script, sdk.cashfree.com). */
    public static function payPage(string $token): string
    {
        $token = preg_replace('/[^a-f0-9]/', '', strtolower($token)) ?? '';
        $sid = strlen($token) === 32 ? Cache::get('cashfree.sess.' . $token) : null;
        if (!is_string($sid) || $sid === '') {
            return '';
        }
        $data = json_encode(['s' => $sid, 'm' => self::sdkMode(), 'back' => '/checkout'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>Secure payment</title><style>body{margin:0;font:16px/1.5 -apple-system,Segoe UI,Roboto,Arial,sans-serif;background:#f6f6f6;color:#111;display:grid;place-items:center;min-height:100vh}'
            . '.b{text-align:center;padding:24px}.s{width:34px;height:34px;border-radius:50%;border:3px solid #ddd;border-top-color:#111;margin:0 auto 14px;animation:r 1s linear infinite}'
            . '@keyframes r{to{transform:rotate(360deg)}}a{color:#111;font-weight:700}#e{display:none;margin-top:12px;color:#b00020}</style></head><body><div class="b"><div class="s"></div>'
            . '<b>Opening secure payment…</b><div style="color:#666;font-size:14px;margin-top:4px">UPI, cards and netbanking by Cashfree</div>'
            . '<div id="e">The payment screen did not open. <a href="/checkout">Go back and try again</a></div></div>'
            . '<script>window.__CF=' . $data . ';</script>'
            . '<script src="https://sdk.cashfree.com/js/v3/cashfree.js"></script>'
            . '<script>(function(){var d=window.__CF;function bad(){document.getElementById("e").style.display="block";}'
            . 'try{if(!window.Cashfree){bad();return;}window.Cashfree({mode:d.m}).checkout({paymentSessionId:d.s,redirectTarget:"_self"});}catch(x){bad();}'
            . 'setTimeout(function(){if(document.visibilityState!=="hidden"&&!document.querySelector("iframe")){bad();}},15000);})();</script></body></html>';
    }

    /** "Test connection" in the admin: creates a Rs. 1 order that nobody pays (no money moves). */
    public static function selfTest(): array
    {
        if (!self::configured()) {
            return ['ok' => false, 'message' => 'Save the App ID and Secret key first.'];
        }
        try {
            self::create('TMTEST' . strtoupper(bin2hex(random_bytes(5))), 100, str_repeat('0', 32), '9999999999', 'Connection test');
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        return ['ok' => true, 'message' => 'Connected to Cashfree ' . (self::env() === 'live' ? 'LIVE' : 'TEST (sandbox)') . '. The App ID, Secret key and mode are correct.'];
    }

    // ------------------------------------------------------------------ the answer

    /**
     * Cashfree's answer for one of our orders: state PAID | ACTIVE | EXPIRED | TERMINATED, the amount (paise), the payment id,
     * and "last" = the newest payment try: SUCCESS | PENDING | FAILED | USER_DROPPED | NOT_ATTEMPTED | '' (none yet).
     */
    public static function status(string $orderId): array
    {
        $j = self::api('GET', '/orders/' . rawurlencode($orderId));
        $state = strtoupper((string) ($j['order_status'] ?? ''));
        $txn = '';
        $last = '';
        try {
            $pays = self::api('GET', '/orders/' . rawurlencode($orderId) . '/payments');
            $newest = 0;
            foreach ((array) $pays as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $st = strtoupper((string) ($p['payment_status'] ?? ''));
                if ($st === 'SUCCESS') {
                    $txn = (string) ($p['cf_payment_id'] ?? '');
                }
                $t = strtotime((string) ($p['payment_time'] ?? $p['payment_completion_time'] ?? '')) ?: 0;
                if ($last === '' || $t >= $newest) {
                    $newest = $t;
                    $last = $st;
                }
            }
        } catch (\Throwable) {
            // the payments list only refines the answer; /orders is the source of truth for PAID
        }
        return ['state' => $state, 'amount' => (int) round(((float) ($j['order_amount'] ?? 0)) * 100), 'cf_order_id' => (string) ($j['cf_order_id'] ?? ''), 'txn' => $txn, 'last' => $last];
    }

    /**
     * Ask Cashfree about a payment of ours and settle it (the only place that marks a Cashfree payment paid).
     * @return string paid | pending | unpaid | failed | error
     */
    public static function reconcile(array $a, ?string $ref = null): string
    {
        if ((string) $a['status'] === 'paid') {
            return 'paid';
        }
        // $ref: a payment of this checkout other than the newest one (28 Nov 2026: a customer paid, pressed Pay again a minute
        // later, the new try replaced the paid one and the paid one was never turned into an order)
        $ref = $ref ?? (string) ($a['gateway_ref'] ?? '');
        if ($ref === '' || (string) ($a['gateway'] ?? '') !== 'cashfree') {
            return 'error';
        }
        try {
            $s = self::status($ref);
        } catch (\Throwable $e) {
            app_log('cashfree status error: ref=' . $ref . ' ' . $e->getMessage());
            return 'error';
        }
        if ($s['state'] === 'PAID') {
            if ($s['amount'] < (int) $a['pay_now']) {
                app_log('cashfree amount mismatch: ref=' . $ref . ' paid=' . $s['amount'] . ' expected=' . $a['pay_now']);
                Database::execute("UPDATE checkout_attempts SET status = 'failed' WHERE id = ? AND status = 'awaiting_payment'", [(int) $a['id']]);
                return 'failed';
            }
            $r = Checkout::confirm((string) $a['token'], mb_substr($s['txn'] !== '' ? 'CF' . $s['txn'] : ($s['cf_order_id'] !== '' ? 'CF' . $s['cf_order_id'] : $ref), 0, 150), $s['amount']);
            if (!$r['ok']) {
                app_log('cashfree confirm failed: ref=' . $ref . ' ' . ($r['error'] ?? ''));
                return 'failed';
            }
            return 'paid';
        }
        if (in_array($s['state'], ['EXPIRED', 'TERMINATED'], true)) {
            Database::execute("UPDATE checkout_attempts SET status = 'failed' WHERE id = ? AND status = 'awaiting_payment'", [(int) $a['id']]);
            return 'failed';
        }
        if (in_array($s['last'], ['', 'FAILED', 'USER_DROPPED', 'CANCELLED', 'NOT_ATTEMPTED', 'VOID'], true)) {
            return 'unpaid';      // ACTIVE with no payment going on: the customer closed the window or the bank said no; they can try again
        }
        return 'pending';         // a payment is still being processed (e.g. UPI waiting for the bank)
    }

    /** The customer is back from Cashfree (?t=token). @return string where to send them */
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
        if ($st === 'unpaid') {
            return Checkout::failUrl($a);       // back to the checkout with "the payment did not go through"; the cart is still there
        }
        return '/checkout/thank-you?t=' . $token;
    }

    /** Cashfree's server message. Accepted only with a valid signature; the status is then asked from Cashfree. */
    public static function webhook(string $signature, string $timestamp, string $body): array
    {
        $key = self::secretKey();
        if ($key === '') {
            return ['ok' => false, 'state' => 'not_set_up'];
        }
        $want = base64_encode(hash_hmac('sha256', $timestamp . $body, $key, true));
        if ($signature === '' || $timestamp === '' || !hash_equals($want, trim($signature))) {
            app_log('cashfree webhook NOT verified (signature did not match)');
            return ['ok' => false, 'state' => 'unverified'];
        }
        $j = json_decode($body, true);
        $oid = is_array($j) ? (string) ($j['data']['order']['order_id'] ?? '') : '';
        if ($oid === '' || !preg_match('/^[A-Za-z0-9_-]{1,45}$/', $oid)) {
            return ['ok' => true, 'state' => 'ignored'];
        }
        Checkout::ensure();
        $a = Database::one("SELECT * FROM checkout_attempts WHERE gateway = 'cashfree' AND gateway_ref = ?", [$oid]);
        if (!$a && preg_match('/^TM(\d+)C[0-9A-F]+$/', $oid, $m)) {
            // an earlier payment of a checkout that was tried again: our id says which checkout it is (TM<checkout>C<random>)
            $a = Database::one("SELECT * FROM checkout_attempts WHERE gateway = 'cashfree' AND id = ?", [(int) $m[1]]);
        }
        if (!$a) {
            app_log('cashfree webhook for an unknown payment: ' . $oid);
            return ['ok' => true, 'state' => 'unknown'];
        }
        return ['ok' => true, 'state' => self::reconcile($a, $oid)];
    }
}
