<?php
/**
 * Sms: sends the login OTP to a customer's mobile through the SMS company chosen in
 * Settings > Customer login (MSG91, Fast2SMS, 2Factor or SMS Alert). The API key is saved encrypted (Core\Secret).
 * "Fast2SMS – with brand name" uses Fast2SMS Quick SMS: our own text with the shop name, no DLT, sent from a number.
 *
 * Indian rule (TRAI DLT): the OTP text must be a template approved for your sender. Each company asks for it
 * once, in their own panel; here you only paste the key (and the template id / name where the company needs it).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Secret;

final class Sms
{
    /** The SMS company's own words when it refused the last OTP (shown only to the owner on the test button). */
    public static string $lastError = '';

    public const PROVIDERS = [
        'msg91'    => ['label' => 'MSG91',    'needs' => ['key' => 'Auth key', 'template' => 'OTP template ID']],
        'fast2sms' => ['label' => 'Fast2SMS', 'needs' => ['key' => 'API key (authorization)']],
        'fast2sms_q' => ['label' => 'Fast2SMS – with brand name', 'needs' => ['key' => 'API key (authorization)']],
        '2factor'  => ['label' => '2Factor',  'needs' => ['key' => 'API key', 'template' => 'Template name (optional)']],
        'smsalert' => ['label' => 'SMS Alert (DLT)', 'needs' => ['key' => 'API key', 'sender' => 'Sender ID (header)', 'template' => 'DLT template ID (for your notes)']],
    ];

    /** SMS Alert: the sender ID registered on DLT for this shop. */
    public const SMSALERT_SENDER = 'FOPIVE';

    private const URLS = [
        'msg91'    => 'https://control.msg91.com/api/v5/otp',
        'fast2sms' => 'https://www.fast2sms.com/dev/bulkV2',
        'fast2sms_q' => 'https://www.fast2sms.com/dev/bulkV2',
        '2factor'  => 'https://2factor.in/API/V1',
        'smsalert' => 'https://www.smsalert.co.in/api/push.json',
    ];

    public static function provider(): string
    {
        $p = Orders::get('sms.provider', '');
        return isset(self::PROVIDERS[$p]) ? $p : '';
    }

    /** Local testing only (config integrations.sms_test = true): no SMS is sent, the code is written to the log. */
    public static function testMode(): bool
    {
        return config('integrations.sms_test', false) === true;
    }

    public static function ready(): bool
    {
        return self::testMode() || (self::provider() !== '' && self::key() !== '');
    }

    private static function key(): string
    {
        return Secret::decrypt(Orders::get('sms.key', ''));
    }

    private static function sender(): string
    {
        $s = trim(Orders::get('sms.sender', ''));
        return $s !== '' ? $s : self::SMSALERT_SENDER;
    }

    public static function settings(): array
    {
        return [
            'provider' => self::provider(),
            'has_key' => self::key() !== '',
            'key_end' => self::key() !== '' ? substr(self::key(), -4) : '',
            'template' => Orders::get('sms.template', ''),
            'sender' => self::sender(),
            'providers' => array_map(static fn($p) => $p, self::PROVIDERS),
            'test_mode' => self::testMode(),
        ];
    }

    /** Params: provider, key (empty = keep the saved one), template */
    public static function save(array $in): array
    {
        $p = (string) ($in['provider'] ?? '');
        if ($p !== '' && !isset(self::PROVIDERS[$p])) {
            throw new ApiException('Choose an SMS company.', 422);
        }
        $key = trim((string) ($in['key'] ?? ''));
        $tpl = trim((string) ($in['template'] ?? ''));
        if (strlen($key) > 300 || mb_strlen($tpl) > 100 || preg_match('/[\s\/?#]/', $key . $tpl)) {
            throw new ApiException('The key or template has spaces or wrong characters. Copy it again.', 422);
        }
        // a new company needs its key; Fast2SMS <-> Fast2SMS with brand name keep the same key
        $family = static fn(string $x): string => explode('_', $x)[0];
        if ($p !== '' && $family(Orders::get('sms.provider', '')) !== $family($p) && $key === '') {
            throw new ApiException('Paste the API key of ' . self::PROVIDERS[$p]['label'] . '.', 422);
        }
        $sender = strtoupper(trim((string) ($in['sender'] ?? '')));
        if ($sender === '') {
            $sender = self::SMSALERT_SENDER;
        }
        if (!preg_match('/^[A-Z0-9]{3,11}$/', $sender)) {
            throw new ApiException('The sender ID has 3 to 11 letters or numbers (for example FOPIVE).', 422);
        }
        if ($p === 'msg91' && $tpl === '') {
            throw new ApiException('MSG91 needs the OTP template ID.', 422);
        }
        Orders::set('sms.provider', $p);
        if ($key !== '') {
            Orders::set('sms.key', Secret::encrypt($key));
        }
        if ($p === '') {
            Orders::set('sms.key', '');
        }
        Orders::set('sms.template', $tpl);
        Orders::set('sms.sender', $sender);
        return self::settings();
    }

    /** Sends "<code>" to a 10 digit Indian mobile. Throws ApiException with a readable reason when the company refuses. */
    public static function sendOtp(string $phone10, string $code): void
    {
        if (self::testMode()) {
            app_log('SMS TEST MODE: OTP for ' . substr($phone10, 0, 2) . '******' . substr($phone10, -2) . ' is ' . $code);
            return;
        }
        $p = self::provider();
        $key = self::key();
        if ($p === '' || $key === '') {
            throw new ApiException('Login by OTP is not set up yet. Please contact us on WhatsApp.', 503);
        }
        $tpl = Orders::get('sms.template', '');
        $base = rtrim((string) config('integrations.sms_base.' . $p, self::URLS[$p]), '/');
        if ($p === 'msg91') {
            [$code_, $j, $raw] = self::http('POST', $base . '?' . http_build_query(['template_id' => $tpl, 'mobile' => '91' . $phone10, 'otp' => $code, 'otp_length' => strlen($code)]), ['authkey: ' . $key, 'Content-Type: application/json'], '{}');
            $ok = ($j['type'] ?? '') === 'success';
        } elseif ($p === 'smsalert') {
            // SMS Alert push API: POST apikey, sender, mobileno, text. There is no template field: SMS Alert matches the text
            // with the DLT template saved in its panel, so the text must be exactly the approved one.
            [$code_, $j, $raw] = self::http('POST', $base, ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['apikey' => $key, 'sender' => self::sender(), 'mobileno' => '91' . $phone10, 'text' => self::dltText($code)]));
            $ok = ($j['status'] ?? '') === 'success';
        } elseif ($p === 'fast2sms_q') {
            [$code_, $j, $raw] = self::http('POST', $base, ['authorization: ' . $key, 'Content-Type: application/json'], json_encode(['route' => 'q', 'message' => self::brandText($code), 'language' => 'english', 'flash' => 0, 'numbers' => $phone10]));
            $ok = ($j['return'] ?? false) === true;
        } elseif ($p === 'fast2sms') {
            [$code_, $j, $raw] = self::http('POST', $base, ['authorization: ' . $key, 'Content-Type: application/json'], json_encode(['route' => 'otp', 'variables_values' => $code, 'numbers' => $phone10]));
            $ok = ($j['return'] ?? false) === true;
        } else {
            $url = $base . '/' . rawurlencode($key) . '/SMS/' . $phone10 . '/' . $code . ($tpl !== '' ? '/' . rawurlencode($tpl) : '');
            [$code_, $j, $raw] = self::http('GET', $url, [], null);
            $ok = strcasecmp((string) ($j['Status'] ?? ''), 'Success') === 0;
        }
        if (!$ok) {
            $why = (string) ($j['message'] ?? $j['Details'] ?? '');
            if (is_array($j['message'] ?? null)) {
                $why = implode(' ', array_map('strval', $j['message']));
            }
            if ($p === 'smsalert') {
                $d = $j['description'] ?? '';
                $why = is_array($d) ? (string) json_encode($d) : (string) $d;
            }
            self::$lastError = mb_substr(trim(strip_tags($why !== '' ? $why : $raw)), 0, 300) . ($code_ ? ' (HTTP ' . $code_ . ')' : '');
            app_log('SMS ' . $p . ' refused (' . $code_ . '): ' . mb_substr($why !== '' ? $why : $raw, 0, 300));
            throw new ApiException('We could not send the OTP right now. Please try again in a minute.', 502);
        }
    }

    /**
     * The OTP text for SMS Alert: must match the DLT-approved template character for character:
     * "TM Perfume House: {#var#} is your OTP. Valid for 10 minutes. Do not share it with anyone.\n\n@tmperfumehouse.com #{#var#}"
     * Fixed on purpose (not taken from the site address), so the test address cannot break it.
     */
    public static function dltText(string $code): string
    {
        return 'TM Perfume House: ' . $code . ' is your OTP. Valid for 10 minutes. Do not share it with anyone.' . "\n\n@tmperfumehouse.com #" . $code;
    }

    /** The OTP text with the shop name (Fast2SMS with brand name). */
    public static function brandText(string $code): string
    {
        $shop = trim((string) config('integrations.sms_brand', '')) ?: 'TM Perfume House';
        // the last line lets Android Chrome fill the code in by itself (WebOTP): "@domain #code"
        $host = (string) parse_url((string) config('app.url', ''), PHP_URL_HOST);
        return $shop . ': ' . $code . ' is your OTP. Valid for 10 minutes. Do not share it with anyone.' . ($host !== '' ? "\n\n@" . $host . ' #' . $code : '');
    }

    /** @return array{0:int,1:array,2:string} */
    private static function http(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 15, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers)];
        if ($body !== null) {
            $opt[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opt);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $j = json_decode((string) $raw, true);
        return [$code, is_array($j) ? $j : [], $raw === false ? $err : (string) $raw];
    }
}
