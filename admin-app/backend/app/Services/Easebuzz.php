<?php
/**
 * Easebuzz: the Easebuzz payment gateway for the checkout and for payment links.
 *
 *   TEST mode  -> https://testpay.easebuzz.in   (Easebuzz's demo environment, use the TEST key and salt from the Easebuzz dashboard)
 *   LIVE mode  -> https://pay.easebuzz.in       (real money)
 *
 * How a payment goes:
 *   1. start()    asks Easebuzz for an "access key" for this payment, then sends the customer to Easebuzz's secure payment screen.
 *   2. respond()  Easebuzz sends the customer back (and also calls our webhook). We check the signature (hash) with the SALT, check the
 *                 amount, and only then call Checkout::confirm(), which creates / settles the order once.
 *   The key and salt are typed in Settings > Payments & checkout. They are never written to a file, never shown again (only "saved").
 *
 * Money in this file: paise in, "199.00" strings out to Easebuzz.
 */

declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/Gateways.php';      // the PaymentGateway interface lives there

use App\Core\Database;

final class Easebuzz implements PaymentGateway
{
    /** Tests can put a function here instead of really calling Easebuzz: fn(string $url, array $fields): string (JSON text). */
    public static $transport = null;

    public function id(): string
    {
        return 'easebuzz';
    }

    public function label(): string
    {
        return 'Easebuzz' . (self::env() === 'test' ? ' (test / demo mode)' : '') . (self::configured() ? '' : ' - add the key and salt below first');
    }

    // ------------------------------------------------------------------ settings

    public static function env(): string
    {
        return Orders::get('easebuzz.env', 'test') === 'live' ? 'live' : 'test';
    }

    public static function key(): string
    {
        return trim(Orders::get('easebuzz.key', ''));
    }

    private static function salt(): string
    {
        // saved encrypted (Core\Secret); a salt saved before encryption existed is locked the first time it is read
        $raw = trim(Orders::get('easebuzz.salt', ''));
        if ($raw === '' || str_starts_with($raw, 'v1:')) {
            return $raw === '' ? '' : \App\Core\Secret::decrypt($raw);
        }
        Orders::set('easebuzz.salt', \App\Core\Secret::encrypt($raw));
        return $raw;
    }

    public static function configured(): bool
    {
        return self::key() !== '' && self::salt() !== '';
    }

    public static function saltSaved(): bool
    {
        return self::salt() !== '';
    }

    public static function base(): string
    {
        return self::env() === 'live' ? 'https://pay.easebuzz.in' : 'https://testpay.easebuzz.in';
    }

    /** @param array<string,mixed> $in easebuzz_env, easebuzz_key, easebuzz_salt (empty salt = keep the saved one) */
    public static function saveSettings(array $in): void
    {
        if (array_key_exists('easebuzz_env', $in)) {
            Orders::set('easebuzz.env', ($in['easebuzz_env'] ?? '') === 'live' ? 'live' : 'test');
        }
        if (array_key_exists('easebuzz_key', $in)) {
            Orders::set('easebuzz.key', substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $in['easebuzz_key']) ?? '', 0, 40));
        }
        $salt = preg_replace('/[^A-Za-z0-9]/', '', (string) ($in['easebuzz_salt'] ?? '')) ?? '';
        if ($salt !== '') {
            Orders::set('easebuzz.salt', \App\Core\Secret::encrypt(substr($salt, 0, 80)));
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
        return self::origin() . '/tm-checkout/easebuzz-webhook';
    }

    // ------------------------------------------------------------------ signatures

    /** key|txnid|amount|productinfo|firstname|email|udf1..udf10|salt  (sha512) */
    public static function hash(array $f, string $salt): string
    {
        $p = [$f['key'] ?? '', $f['txnid'] ?? '', $f['amount'] ?? '', $f['productinfo'] ?? '', $f['firstname'] ?? '', $f['email'] ?? ''];
        for ($i = 1; $i <= 10; $i++) {
            $p[] = $f['udf' . $i] ?? '';
        }
        $p[] = $salt;
        return hash('sha512', implode('|', array_map('strval', $p)));
    }

    /** salt|status|udf10..udf1|email|firstname|productinfo|amount|txnid|key  (sha512) - what Easebuzz signs the answer with */
    public static function reverseHash(array $f, string $salt): string
    {
        $p = [$salt, $f['status'] ?? ''];
        for ($i = 10; $i >= 1; $i--) {
            $p[] = $f['udf' . $i] ?? '';
        }
        array_push($p, $f['email'] ?? '', $f['firstname'] ?? '', $f['productinfo'] ?? '', $f['amount'] ?? '', $f['txnid'] ?? '', $f['key'] ?? '');
        return hash('sha512', implode('|', array_map('strval', $p)));
    }

    // ------------------------------------------------------------------ start

    private static function send(string $url, array $fields): array
    {
        if (self::$transport !== null) {
            $raw = (string) (self::$transport)($url, $fields);
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);
            $raw = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                throw new \RuntimeException('Could not reach Easebuzz: ' . $err);
            }
        }
        $j = json_decode((string) $raw, true);
        if (!is_array($j)) {
            throw new \RuntimeException('Easebuzz sent an unreadable answer.');
        }
        return $j;
    }

    /** Asks Easebuzz for an access key. @return string the access key */
    private static function initiate(string $txn, string $amount, string $first, string $email, string $phone, string $udf1, string $info): string
    {
        $salt = self::salt();
        $f = [
            'key' => self::key(), 'txnid' => $txn, 'amount' => $amount, 'productinfo' => $info, 'firstname' => $first, 'email' => $email, 'phone' => $phone,
            'surl' => self::origin() . '/tm-checkout/easebuzz-return', 'furl' => self::origin() . '/tm-checkout/easebuzz-return', 'udf1' => $udf1,
        ];
        $f['hash'] = self::hash($f, $salt);
        $j = self::send(self::base() . '/payment/initiateLink', $f);
        if ((string) ($j['status'] ?? '') !== '1' || !is_string($j['data'] ?? null) || $j['data'] === '') {
            $why = is_string($j['data'] ?? null) ? $j['data'] : (is_string($j['error_desc'] ?? null) ? $j['error_desc'] : 'no reason given');
            throw new \RuntimeException('Easebuzz refused the payment: ' . mb_substr($why, 0, 200));
        }
        return $j['data'];
    }

    public function start(array $attempt, int $amountPaise, array $opts): array
    {
        $snap = json_decode((string) ($attempt['snapshot'] ?? ''), true);
        $snap = is_array($snap) ? $snap : [];
        $phone = preg_replace('/\D/', '', (string) ($attempt['phone'] ?? '')) ?? '';
        $first = trim(preg_replace('/[^A-Za-z ]/', '', (string) (explode(' ', trim((string) ($attempt['name'] ?? '')))[0] ?? '')) ?? '');
        $first = $first !== '' ? mb_substr($first, 0, 40) : 'Customer';
        $email = (string) ($snap['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = 'noreply+' . $phone . '@tmperfumehouse.com';      // Easebuzz needs an email; real receipts go by WhatsApp
        }
        $txn = 'TM' . (int) $attempt['id'] . 'T' . strtoupper(bin2hex(random_bytes(3)));
        $access = self::initiate($txn, number_format($amountPaise / 100, 2, '.', ''), $first, $email, substr($phone, -10), (string) $attempt['token'], 'TM Perfume House order');
        return ['type' => 'redirect', 'url' => self::base() . '/pay/' . rawurlencode($access), 'ref' => $txn];
    }

    /** "Test connection" in the admin: asks Easebuzz for an access key for Rs. 1 (no money moves). @return array{ok:bool,message:string} */
    public static function selfTest(): array
    {
        if (!self::configured()) {
            return ['ok' => false, 'message' => 'Save the merchant key and the salt first.'];
        }
        try {
            self::initiate('TMTEST' . strtoupper(bin2hex(random_bytes(4))), '1.00', 'Test', 'test@tmperfumehouse.com', '9999999999', 'selftest', 'Connection test');
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        return ['ok' => true, 'message' => 'Connected to Easebuzz ' . (self::env() === 'live' ? 'LIVE' : 'TEST') . '. The key, salt and mode are correct.'];
    }

    // ------------------------------------------------------------------ the answer (customer coming back, and the webhook)

    /**
     * @param array<string,mixed> $p what Easebuzz posted
     * @return array{url:string,state:string} where to send the customer; state = paid | pending | failed | unverified | unknown
     */
    public static function respond(array $p): array
    {
        Checkout::ensure();
        $token = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($p['udf1'] ?? ''))) ?? '';
        $a = strlen($token) === 32 ? Database::one('SELECT * FROM checkout_attempts WHERE token = ?', [$token]) : null;
        $txn = mb_substr((string) ($p['txnid'] ?? ''), 0, 60);
        $status = strtolower(trim((string) ($p['status'] ?? '')));

        $given = strtolower(trim((string) ($p['hash'] ?? '')));
        $calc = self::reverseHash($p, self::salt());
        if (!self::configured() || $given === '' || !hash_equals($calc, $given) || (string) ($p['key'] ?? '') !== self::key()) {
            app_log('easebuzz answer NOT verified: txn=' . $txn . ' status=' . $status . ' amount=' . ($p['amount'] ?? '?') . ' (signature did not match)');
            // never say "failed" here: the money may have moved. The thank-you page waits and explains.
            return ['url' => $a ? '/checkout/thank-you?t=' . $token : '/checkout?failed=1', 'state' => 'unverified'];
        }
        if (!$a) {
            app_log('easebuzz answer for an unknown payment: txn=' . $txn);
            return ['url' => '/checkout?failed=1', 'state' => 'unknown'];
        }

        if ($status === 'success') {
            $paid = (int) round(((float) ($p['amount'] ?? 0)) * 100);
            if ($paid < (int) $a['pay_now']) {
                app_log('easebuzz amount mismatch: txn=' . $txn . ' paid=' . $paid . ' expected=' . $a['pay_now']);
                Database::execute("UPDATE checkout_attempts SET status = 'failed' WHERE id = ? AND status = 'awaiting_payment'", [(int) $a['id']]);
                return ['url' => '/checkout/thank-you?t=' . $token, 'state' => 'failed'];
            }
            $r = Checkout::confirm($token, mb_substr((string) ($p['easepayid'] ?? '') !== '' ? (string) $p['easepayid'] : $txn, 0, 150), $paid);
            if (!$r['ok']) {
                app_log('easebuzz confirm failed: txn=' . $txn . ' ' . ($r['error'] ?? ''));
            }
            return ['url' => '/checkout/thank-you?t=' . $token, 'state' => $r['ok'] ? 'paid' : 'failed'];
        }
        if ($status === 'pending' || $status === 'initiated') {
            return ['url' => '/checkout/thank-you?t=' . $token, 'state' => 'pending'];        // the webhook will settle it
        }
        Database::execute("UPDATE checkout_attempts SET status = 'failed' WHERE id = ? AND status = 'awaiting_payment'", [(int) $a['id']]);
        return ['url' => Checkout::failUrl($a), 'state' => 'failed'];
    }
}