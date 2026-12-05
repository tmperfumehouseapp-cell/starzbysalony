<?php
/**
 * Varnish: the server's page cache in front of PHP (CloudPanel). After a change in the admin the old saved pages must go,
 * otherwise visitors see the old website until Varnish forgets them.
 *
 * Every page we send carries the tag "tmstore" (header X-Cache-Tags). purge() asks Varnish, from this same server and
 * the same way the CloudPanel Purge button does, to forget every page with that tag. It never stops a save: if Varnish
 * is missing or says no, the answer is only written to the log (backend/storage/logs).
 */

declare(strict_types=1);

namespace App\Services;

final class Varnish
{
    public const TAG = 'tmstore';
    private static bool $done = false;

    public static function purge(): void
    {
        if (self::$done || !function_exists('curl_init')) {
            return;
        }
        self::$done = true;
        $host = strtolower((string) (parse_url((string) config('app.url', ''), PHP_URL_HOST) ?: ($_SERVER['HTTP_HOST'] ?? '')));
        $host = preg_replace('/:\d+$/', '', $host) ?? '';
        if ($host === '' || $host === 'localhost' || str_starts_with($host, '127.') || !preg_match('/^[a-z0-9.-]+$/', $host)) {
            return;                         // local testing: no Varnish
        }
        // CloudPanel: Varnish itself listens on 127.0.0.1:6081 (the PURGE that answers "200 Purged"); 443/80 are nginx (405/301)
        $tries = [
            ['http://' . $host . ':6081/', 6081],
            ['https://' . $host . '/', 443],
            ['http://' . $host . '/', 80],
        ];
        foreach ($tries as [$url, $port]) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST  => 'PURGE',
                CURLOPT_RESOLVE        => [$host . ':' . $port . ':127.0.0.1'],
                CURLOPT_HTTPHEADER     => ['X-Cache-Tags: ' . self::TAG, 'X-Purge-Method: regex', 'Accept: */*'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_NOBODY         => false,
                CURLOPT_CONNECTTIMEOUT => 1,
                CURLOPT_TIMEOUT        => 3,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            app_log('varnish.purge ' . $url . ' -> ' . ($code ?: 'no answer') . ($err !== '' ? ' (' . $err . ')' : '') . ' ' . substr(preg_replace('/\s+/', ' ', strip_tags((string) $body)) ?? '', 0, 80));
            if ($code >= 200 && $code < 300) {
                return;
            }
        }
    }
}