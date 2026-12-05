<?php
/**
 * Pincodes: 6-digit pincode -> city + state, for the checkout address form.
 *
 *   1. looks in our own table `pincodes` first (instant)
 *   2. if the pincode is new, asks the India Post free service once (api.postalpincode.in), saves the answer in the table
 *      so the next customer with that pincode never waits
 *   3. if both fail the customer types city and state themselves (checkout never blocks)
 *
 * The table creates itself. To fill it in bulk later, import a CSV into it (pincode, city, district, state).
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class Pincodes
{
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Database::execute("CREATE TABLE IF NOT EXISTS pincodes (
            pincode CHAR(6) NOT NULL,
            city VARCHAR(120) NOT NULL,
            district VARCHAR(120) NOT NULL DEFAULT '',
            state VARCHAR(80) NOT NULL,
            areas VARCHAR(600) NOT NULL DEFAULT '',
            source VARCHAR(20) NOT NULL DEFAULT 'indiapost',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (pincode)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    /** @return array{pincode:string,city:string,state:string,areas:list<string>}|null */
    public static function lookup(string $pin): ?array
    {
        $pin = preg_replace('/\D/', '', $pin) ?? '';
        if (!preg_match('/^[1-9][0-9]{5}$/', $pin)) {
            return null;
        }
        self::ensure();
        $r = Database::one('SELECT * FROM pincodes WHERE pincode = ?', [$pin]);
        if (!$r) {
            $r = self::fetch($pin);
        }
        if (!$r) {
            return null;
        }
        return [
            'pincode' => $pin, 'city' => (string) $r['city'], 'state' => (string) $r['state'],
            'areas' => array_values(array_filter(array_map('trim', explode('|', (string) $r['areas'])))),
        ];
    }

    /** One call to India Post (3 second limit). Saves the answer. */
    private static function fetch(string $pin): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init('https://api.postalpincode.in/pincode/' . $pin);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($raw) || $code !== 200) {
            return null;
        }
        $j = json_decode($raw, true);
        $po = is_array($j) ? ($j[0]['PostOffice'] ?? null) : null;
        if (!is_array($po) || !$po) {
            return null;
        }
        $state = trim((string) ($po[0]['State'] ?? ''));
        $district = trim((string) ($po[0]['District'] ?? ''));
        if ($state === '' || $district === '') {
            return null;
        }
        $areas = [];
        foreach ($po as $p) {
            $n = trim((string) ($p['Name'] ?? ''));
            if ($n !== '') {
                $areas[] = $n;
            }
        }
        $row = ['pincode' => $pin, 'city' => mb_substr($district, 0, 120), 'district' => mb_substr($district, 0, 120), 'state' => mb_substr($state, 0, 80), 'areas' => mb_substr(implode('|', array_slice($areas, 0, 12)), 0, 600)];
        try {
            Database::execute('INSERT IGNORE INTO pincodes (pincode, city, district, state, areas) VALUES (?, ?, ?, ?, ?)', [$row['pincode'], $row['city'], $row['district'], $row['state'], $row['areas']]);
        } catch (\Throwable) {
            // saving is only a speed-up
        }
        return $row;
    }
}