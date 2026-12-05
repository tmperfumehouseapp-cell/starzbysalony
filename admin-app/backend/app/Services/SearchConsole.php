<?php
/**
 * Google Search Console for Marketing > SEO Center > Google tab: the words people type in Google before they reach the shop,
 * clicks, how often the shop was shown, and its place in Google.
 *
 * Connection: a Google "service account" (a robot Google user). The owner uploads its key file (JSON) once in the admin;
 * it is saved encrypted (Core\Secret). The robot's e-mail is added in Search Console > Settings > Users and permissions.
 * Read only (scope webmasters.readonly): it can never change anything in Google.
 * Google's numbers are 2-3 days late, so every range ends 2 days ago. Reports are kept 6 hours (Core\Cache).
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Cache;
use App\Core\Secret;

final class SearchConsole
{
    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const API = 'https://searchconsole.googleapis.com/webmasters/v3';
    private const CACHE_TTL = 21600;

    /** Tests put a function here: fn(string $method, string $url, array $headers, string $body): array{status:int, body:string} */
    public static $transport = null;

    private static ?string $token = null;

    // ------------------------------------------------------------------ settings

    /** @return array{type:string, client_email:string, private_key:string, project_id?:string}|null */
    private static function key(): ?array
    {
        $box = trim(Orders::get('gsc.key', ''));
        if ($box === '') {
            return null;
        }
        $k = json_decode(Secret::decrypt($box), true);
        return is_array($k) && !empty($k['client_email']) && !empty($k['private_key']) ? $k : null;
    }

    public static function site(): string
    {
        return trim(Orders::get('gsc.site', ''));
    }

    /** What the admin may see: never the private key. */
    public static function status(): array
    {
        $k = self::key();
        $out = ['connected' => $k !== null, 'email' => $k['client_email'] ?? '', 'site' => self::site(), 'sites' => [], 'error' => ''];
        if ($k === null) {
            return $out;
        }
        try {
            $out['sites'] = self::sites();
        } catch (\Throwable $e) {
            $out['error'] = $e->getMessage();
        }
        if ($out['site'] === '' && count($out['sites']) > 0) {       // only one choice that fits the shop: take it
            $pick = self::bestSite($out['sites']);
            if ($pick !== '') {
                Orders::set('gsc.site', $pick);
                $out['site'] = $pick;
            }
        }
        return $out;
    }

    /** Params: key (the JSON file's text; empty = keep the saved one), site (a property from the list), remove = 1 */
    public static function save(array $in): array
    {
        if (!empty($in['remove'])) {
            self::forget();
            Orders::set('gsc.key', '');
            Orders::set('gsc.site', '');
            return self::status();
        }
        $raw = trim((string) ($in['key'] ?? ''));
        if ($raw !== '') {
            $k = json_decode($raw, true);
            if (!is_array($k) || ($k['type'] ?? '') !== 'service_account' || empty($k['client_email']) || empty($k['private_key'])) {
                throw new \App\Api\ApiException('This is not a Google service account key file. In Google Cloud open the service account > Keys > Add key > JSON, and upload that file.', 422);
            }
            if (openssl_pkey_get_private((string) $k['private_key']) === false) {
                throw new \App\Api\ApiException('The key inside this file cannot be read. Download a new JSON key from Google Cloud.', 422);
            }
            $keep = ['type' => 'service_account', 'client_email' => (string) $k['client_email'], 'private_key' => (string) $k['private_key'], 'project_id' => (string) ($k['project_id'] ?? '')];
            Orders::set('gsc.key', Secret::encrypt((string) json_encode($keep)));
            self::$token = null;
            self::forget();
        }
        if (array_key_exists('site', $in)) {
            $site = trim((string) $in['site']);
            if ($site !== '' && !preg_match('#^(sc-domain:[a-z0-9.-]+|https?://[^\s]+/)$#i', $site)) {
                throw new \App\Api\ApiException('Choose a property from the list.', 422);
            }
            Orders::set('gsc.site', $site);
            self::forget();
        }
        return self::status();
    }

    /** Drops the kept reports (new key, other property, or "Refresh"). */
    public static function forget(): void
    {
        foreach ([7, 28, 90] as $d) {
            Cache::forget('gsc.report.' . md5(self::site()) . '.' . $d);
        }
    }

    /** The shop's own property first: the domain one (all addresses), else the https one. */
    private static function bestSite(array $sites): string
    {
        $host = 'tmperfumehouse.com';
        foreach (['sc-domain:' . $host, 'https://' . $host . '/', 'https://www.' . $host . '/'] as $want) {
            foreach ($sites as $s) {
                if (strcasecmp($s['url'], $want) === 0) {
                    return $s['url'];
                }
            }
        }
        return count($sites) === 1 ? $sites[0]['url'] : '';
    }

    // ------------------------------------------------------------------ Google

    /** @return array{status:int, body:string} */
    private static function http(string $method, string $url, array $headers, string $body = ''): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $headers, $body);
        }
        $ch = curl_init($url);
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false];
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
            throw new \RuntimeException('Could not reach Google: ' . $err);
        }
        return ['status' => $code, 'body' => (string) $raw];
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** A 1-hour access token for the robot (signed JWT, RS256). */
    private static function token(): string
    {
        if (self::$token !== null) {
            return self::$token;
        }
        $k = self::key();
        if ($k === null) {
            throw new \RuntimeException('Google Search Console is not connected yet.');
        }
        $now = time();
        $unsigned = self::b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' .
            self::b64((string) json_encode(['iss' => $k['client_email'], 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600]));
        $sig = '';
        if (!openssl_sign($unsigned, $sig, (string) $k['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('The saved Google key cannot sign. Upload the JSON key file again.');
        }
        $res = self::http('POST', self::TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned . '.' . self::b64($sig)]));
        $j = json_decode($res['body'], true);
        if ($res['status'] !== 200 || empty($j['access_token'])) {
            app_log('gsc token error: ' . $res['status'] . ' ' . mb_substr($res['body'], 0, 200));
            throw new \RuntimeException('Google did not accept the key (' . ($j['error_description'] ?? $j['error'] ?? 'HTTP ' . $res['status']) . '). Upload a new JSON key file.');
        }
        return self::$token = (string) $j['access_token'];
    }

    private static function call(string $method, string $path, ?array $json = null): array
    {
        $res = self::http($method, self::API . $path, ['Authorization: Bearer ' . self::token(), 'Content-Type: application/json', 'Accept: application/json'],
            $json === null ? '' : (string) json_encode($json));
        $j = json_decode($res['body'], true);
        if ($res['status'] === 403) {
            $k = self::key();
            throw new \RuntimeException('Google says this robot has no access to the property. In Search Console > Settings > Users and permissions, add ' . ($k['client_email'] ?? 'the robot e-mail') . ' (Restricted is enough).');
        }
        if ($res['status'] !== 200 || !is_array($j)) {
            app_log('gsc api error: ' . $res['status'] . ' ' . $path . ' ' . mb_substr($res['body'], 0, 200));
            throw new \RuntimeException('Google Search Console answered with an error (' . ($j['error']['message'] ?? 'HTTP ' . $res['status']) . ').');
        }
        return $j;
    }

    /** @return list<array{url:string, level:string}> properties the robot can read */
    public static function sites(): array
    {
        $out = [];
        foreach ((array) (self::call('GET', '/sites')['siteEntry'] ?? []) as $s) {
            if (($s['permissionLevel'] ?? '') !== 'siteUnverifiedUser') {
                $out[] = ['url' => (string) $s['siteUrl'], 'level' => (string) ($s['permissionLevel'] ?? '')];
            }
        }
        return $out;
    }

    /** @return list<array{keys:list<string>, clicks:float, impressions:float, ctr:float, position:float}> */
    private static function query(string $from, string $to, array $dims, int $limit): array
    {
        $body = ['startDate' => $from, 'endDate' => $to, 'dimensions' => $dims, 'rowLimit' => $limit, 'dataState' => 'final'];
        return (array) (self::call('POST', '/sites/' . rawurlencode(self::site()) . '/searchAnalytics/query', $body)['rows'] ?? []);
    }

    // ------------------------------------------------------------------ report

    /** Params: range 7d | 28d | 90d. Everything the Google tab shows. */
    public static function report(string $range): array
    {
        $days = ['7d' => 7, '28d' => 28, '90d' => 90][$range] ?? 28;
        if (self::key() === null) {
            return ['ready' => false] + self::status();
        }
        if (self::site() === '') {
            $st = self::status();                // picks the shop's property when the robot can see it
            if ($st['site'] === '' || $st['error'] !== '') {
                return ['ready' => false] + $st;
            }
        }
        $site = self::site();
        return Cache::remember('gsc.report.' . md5($site) . '.' . $days, self::CACHE_TTL, static function () use ($days, $site): array {
            $end = date('Y-m-d', strtotime('-2 days'));
            $from = date('Y-m-d', strtotime($end . ' -' . ($days - 1) . ' days'));
            $pEnd = date('Y-m-d', strtotime($from . ' -1 day'));
            $pFrom = date('Y-m-d', strtotime($pEnd . ' -' . ($days - 1) . ' days'));

            $daily = self::query($from, $end, ['date'], 500);
            $prev = self::query($pFrom, $pEnd, ['date'], 500);
            $queries = self::query($from, $end, ['query'], 1000);
            $pages = self::query($from, $end, ['page'], 500);
            $devices = self::query($from, $end, ['device'], 10);
            $prevQ = self::query($pFrom, $pEnd, ['query'], 1000);

            $sum = static function (array $rows): array {
                $c = 0.0; $i = 0.0; $pw = 0.0;
                foreach ($rows as $r) {
                    $c += (float) $r['clicks'];
                    $i += (float) $r['impressions'];
                    $pw += (float) $r['position'] * (float) $r['impressions'];
                }
                return ['clicks' => (int) round($c), 'impressions' => (int) round($i), 'ctr' => $i > 0 ? round($c / $i * 100, 2) : 0.0, 'position' => $i > 0 ? round($pw / $i, 1) : 0.0];
            };
            $row = static fn(array $r): array => ['key' => (string) ($r['keys'][0] ?? ''), 'clicks' => (int) round((float) $r['clicks']), 'impressions' => (int) round((float) $r['impressions']),
                'ctr' => round((float) $r['ctr'] * 100, 1), 'position' => round((float) $r['position'], 1)];
            $q = array_map($row, $queries);
            $prevPos = [];
            foreach ($prevQ as $r) {
                $prevPos[(string) ($r['keys'][0] ?? '')] = round((float) $r['position'], 1);
            }
            foreach ($q as &$x) {
                $x['before'] = $prevPos[$x['key']] ?? null;          // place in Google in the period before (lower = better)
            }
            unset($x);

            // almost on page 1: shown often at places 8-20; one push (better title, text, links) brings real clicks
            $almost = array_values(array_filter($q, static fn($x) => $x['position'] >= 8 && $x['position'] <= 20 && $x['impressions'] >= 20));
            usort($almost, static fn($a, $b) => $b['impressions'] <=> $a['impressions']);
            // seen but not clicked: on page 1 yet few clicks -> the Google title / description does not invite the click
            $lowCtr = array_values(array_filter($q, static fn($x) => $x['position'] <= 7 && $x['impressions'] >= 50 && $x['ctr'] < max(1.0, 12 - $x['position'] * 1.4)));
            usort($lowCtr, static fn($a, $b) => $b['impressions'] <=> $a['impressions']);
            $brand = static fn($x) => (bool) preg_match('/\btm\b|perfume ?house|tmph|tm perfume/i', $x['key']);
            $brandC = array_sum(array_map(static fn($x) => $x['clicks'], array_filter($q, $brand)));
            $otherC = array_sum(array_map(static fn($x) => $x['clicks'], array_filter($q, static fn($x) => !$brand($x))));

            $pg = array_map(static function (array $r) use ($row): array {
                $x = $row($r);
                $x['path'] = (string) (parse_url($x['key'], PHP_URL_PATH) ?: '/');
                return $x;
            }, $pages);

            return [
                'ready' => true, 'site' => $site, 'from' => $from, 'to' => $end, 'days' => $days,
                'totals' => $sum($daily), 'before' => $sum($prev),
                'daily' => array_map(static fn($r) => ['date' => (string) $r['keys'][0], 'clicks' => (int) $r['clicks'], 'impressions' => (int) $r['impressions']], $daily),
                'queries' => array_slice($q, 0, 300),
                'pages' => array_slice($pg, 0, 150),
                'devices' => array_map($row, $devices),
                'almost' => array_slice($almost, 0, 30),
                'low_ctr' => array_slice($lowCtr, 0, 30),
                'brand_clicks' => $brandC, 'other_clicks' => $otherC, 'query_count' => count($q),
                'at' => date('Y-m-d H:i'),
            ];
        });
    }
}
