<?php
/**
 * OfferLock: "Login to check". On the chosen product pages the secret 20 ml offer (the dark strip under Add to Cart,
 * the green "1 will cost you just ₹X…" line, the popup "1 bottle costs just ₹X" lines) stays locked until the visitor
 * logs in with mobile + OTP (the same login as My account and the checkout, cookie tm_cust, 30 days).
 * Price, sizes, combo cards and Add to Cart stay open for everyone: nobody is blocked from buying.
 *
 * Admin (Online Store > Offer login lock): off | some (chosen product handles) | all, and the "Offer logins" report.
 * Events (offer_events): saw, tap (from the page), sent, verified (from the server, verified = with consent).
 * HRMS reads the verified numbers through GET /api/v1/offer-logins (read_customers).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class OfferLock
{
    public const CONSENT = 'By continuing you agree to get order updates and offers from TM Perfume House on WhatsApp, SMS and RCS. Reply STOP anytime to stop.';
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        self::$ready = true;
        Database::execute("CREATE TABLE IF NOT EXISTS offer_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event VARCHAR(10) NOT NULL,
            handle VARCHAR(255) NOT NULL DEFAULT '',
            phone CHAR(10) NULL,
            ip VARCHAR(45) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id), KEY idx_oe_time (event, created_at), KEY idx_oe_phone (phone)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    // ------------------------------------------------------------------ settings

    /** @return array{mode:string, products:list<string>} */
    public static function settings(): array
    {
        $m = Orders::get('offerlock.mode', 'off');
        $p = json_decode(Orders::get('offerlock.products', '[]'), true);
        return ['mode' => in_array($m, ['off', 'some', 'all'], true) ? $m : 'off',
            'products' => is_array($p) ? array_values(array_filter(array_map('strval', $p))) : []];
    }

    public static function save(array $in): array
    {
        $mode = in_array($in['mode'] ?? '', ['off', 'some', 'all'], true) ? (string) $in['mode'] : 'off';
        $hs = [];
        foreach (array_slice((array) ($in['products'] ?? []), 0, 200) as $h) {
            $h = strtolower(trim((string) $h));
            if (preg_match('/^[a-z0-9][a-z0-9\-_]{0,250}$/', $h) && Database::value('SELECT 1 FROM products WHERE handle = ?', [$h])) {
                $hs[$h] = true;
            }
        }
        if ($mode !== 'off' && !Sms::ready()) {
            throw new ApiException('The lock needs the SMS company first: Settings > Customer login.', 422);
        }
        if ($mode === 'some' && !$hs) {
            throw new ApiException('Choose at least one product, or pick "All product pages".', 422);
        }
        Orders::set('offerlock.mode', $mode);
        Orders::set('offerlock.products', json_encode(array_keys($hs)));
        return self::settings();
    }

    public static function on(): bool
    {
        return self::settings()['mode'] !== 'off';
    }

    public static function appliesTo(string $handle): bool
    {
        $s = self::settings();
        return $s['mode'] === 'all' || ($s['mode'] === 'some' && in_array(strtolower($handle), $s['products'], true));
    }

    /** "up to X% OFF" from the real 20 ml offer (box price vs the usual price of the bottles), or null. */
    public static function pct(): ?int
    {
        foreach (Offers::forPage()['items'] as $o) {
            if ((int) $o['size'] === 20 && (int) ($o['was'] ?? 0) > (int) $o['price'] && (int) $o['price'] > 0) {
                return (int) floor(((int) $o['was'] - (int) $o['price']) / (int) $o['was'] * 100);
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ the page

    /** For the product page: is the offer locked for this visitor? */
    public static function state(string $handle): array
    {
        $me = CustomerAuth::me();
        $applies = self::appliesTo($handle);
        return ['lock' => $applies && $me === null, 'on' => $applies, 'pct' => $applies ? self::pct() : null,
            'phone' => $me ? substr($me['phone'], 0, 5) . ' ' . substr($me['phone'], 5) : '', 'consent' => self::CONSENT];
    }

    /** saw / tap from the page (at most 300 a day per network, so the numbers cannot be flooded). */
    public static function event(string $event, string $handle): void
    {
        if (!in_array($event, ['saw', 'tap'], true) || !self::appliesTo($handle)) {
            return;
        }
        self::log($event, $handle, null);
    }

    private static function log(string $event, string $handle, ?string $phone): void
    {
        self::ensure();
        $ip = client_ip_bucket();
        if ($phone === null && (int) Database::value('SELECT COUNT(*) FROM offer_events WHERE ip = ? AND created_at > NOW() - INTERVAL 1 DAY', [$ip]) >= 300) {
            return;
        }
        Database::insert('offer_events', ['event' => $event, 'handle' => mb_substr(strtolower($handle), 0, 255), 'phone' => $phone, 'ip' => $ip]);
    }

    public static function sendCode(string $phone, string $handle): array
    {
        $r = CustomerAuth::sendCode($phone);
        self::log('sent', $handle, CustomerAuth::phone($phone));
        return $r;
    }

    /** OTP checked = logged in (also for the checkout) + saved as a lead with consent. */
    public static function verify(string $phone, string $code, string $handle): array
    {
        CustomerAuth::verify($phone, $code);
        $p = CustomerAuth::me()['phone'] ?? CustomerAuth::phone($phone);
        self::log('verified', $handle, $p);
        return ['ok' => true, 'phone' => substr($p, 0, 5) . ' ' . substr($p, 5)];
    }

    // ------------------------------------------------------------------ admin report + HRMS

    /** The verified numbers since a day (newest first), with name, first product and whether they ordered after. */
    public static function leads(string $since, int $limit = 500): array
    {
        self::ensure();
        $rows = Database::all("SELECT phone, MIN(created_at) verified_at, SUBSTRING_INDEX(GROUP_CONCAT(handle ORDER BY id), ',', 1) handle
            FROM offer_events WHERE event = 'verified' AND phone IS NOT NULL AND created_at >= ? GROUP BY phone ORDER BY verified_at DESC LIMIT " . max(1, min(2000, $limit)), [$since]);
        $out = [];
        foreach ($rows as $r) {
            $p = (string) $r['phone'];
            $o = Database::one("SELECT order_number, ship_name FROM orders WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? AND is_draft = 0 AND placed_at >= ? ORDER BY id DESC LIMIT 1", [$p, $r['verified_at']]);
            $name = $o ? (string) $o['ship_name'] : (string) (Database::value("SELECT TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))) FROM customers WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? LIMIT 1", [$p]) ?: '');
            $out[] = ['phone' => $p, 'name' => trim($name), 'verified_at' => (string) $r['verified_at'], 'product_handle' => (string) $r['handle'],
                'product_title' => (string) (Database::value('SELECT title FROM products WHERE handle = ?', [(string) $r['handle']]) ?: ''),
                'consent' => true, 'ordered' => $o !== null, 'last_order_number' => $o ? (string) $o['order_number'] : null];
        }
        return $out;
    }

    /** Per day: saw, tapped, OTP sent, verified, ordered (verified numbers that ordered later). */
    public static function report(int $days): array
    {
        self::ensure();
        $days = max(1, min(90, $days));
        $since = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $by = [];
        foreach (Database::all("SELECT DATE(created_at) d, event, COUNT(*) n FROM offer_events WHERE created_at >= ? GROUP BY d, event", [$since]) as $r) {
            $by[(string) $r['d']][(string) $r['event']] = (int) $r['n'];
        }
        $leads = self::leads($since, 2000);
        foreach ($leads as $l) {
            $d = substr($l['verified_at'], 0, 10);
            if ($l['ordered']) {
                $by[$d]['ordered'] = ($by[$d]['ordered'] ?? 0) + 1;
            }
        }
        $daily = [];
        $tot = ['saw' => 0, 'tap' => 0, 'sent' => 0, 'verified' => 0, 'ordered' => 0];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i days"));
            $row = ['day' => $d];
            foreach ($tot as $k => $_) {
                $row[$k] = (int) ($by[$d][$k] ?? 0);
                $tot[$k] += $row[$k];
            }
            $daily[] = $row;
        }
        return ['days' => $days, 'totals' => $tot, 'daily' => $daily, 'leads' => array_slice($leads, 0, 300)];
    }
}
