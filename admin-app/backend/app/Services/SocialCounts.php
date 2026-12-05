<?php
/**
 * Follower numbers that update by themselves (Online Store > Facts & numbers > Automatic follower numbers).
 *
 * Twice a day the server asks:
 *   - Meta (Graph API, read-only key): Instagram followers of the business account, Facebook Page followers
 *   - YouTube (Data API key): channel subscribers
 * and writes them into the facts instagram_followers / facebook_followers / youtube_subscribers, so every place
 * on the website that shows them (data-fact, {{ facts.x }}) shows the new number. Formatted like the current
 * text: 198K, 15.2K, 1.2M (a "+" stays when the old text had one).
 * Keys are stored encrypted (Secret) and never shown again.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;
use App\Core\Secret;

final class SocialCounts
{
    private const EVERY = 43200;          // 12 hours
    private const GRAPH = 'https://graph.facebook.com/v21.0/';
    private const DEFAULTS = ['ig_id' => '17841474033166236', 'fb_page' => '107181225779485', 'yt_handle' => 'tmperfumehouse'];
    private const FACTS = ['ig' => ['instagram_followers', 'Instagram followers'], 'fb' => ['facebook_followers', 'Facebook followers'], 'yt' => ['youtube_subscribers', 'YouTube subscribers']];

    private static function get(string $k): string
    {
        Orders::ensure();
        return Orders::get('social.' . $k, '');
    }

    private static function set(string $k, string $v): void
    {
        Orders::set('social.' . $k, $v);
    }

    public static function cfg(): array
    {
        $c = json_decode(self::get('cfg'), true);
        return array_merge(self::DEFAULTS, is_array($c) ? array_intersect_key($c, self::DEFAULTS) : []);
    }

    /** What the admin box shows (never the keys themselves). */
    public static function status(): array
    {
        $last = json_decode(self::get('last'), true) ?: [];
        return self::cfg() + [
            'meta_key' => self::get('meta_token') !== '', 'yt_key' => self::get('yt_key') !== '',
            'last' => $last,
        ];
    }

    /** Params: ig_id, fb_page, yt_handle, meta_token (empty = keep), yt_key (empty = keep), remove_meta, remove_yt */
    public static function save(array $in): array
    {
        $c = self::cfg();
        $ig = trim((string) ($in['ig_id'] ?? $c['ig_id']));
        $fb = trim((string) ($in['fb_page'] ?? $c['fb_page']));
        $yt = ltrim(trim((string) ($in['yt_handle'] ?? $c['yt_handle'])), '@');
        if (!preg_match('/^\d{5,25}$/', $ig) || !preg_match('/^\d{5,25}$/', $fb)) {
            throw new ApiException('The Instagram account and Facebook Page must be number IDs.', 422);
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $yt)) {
            throw new ApiException('Type the YouTube handle without spaces, e.g. tmperfumehouse.', 422);
        }
        self::set('cfg', (string) json_encode(['ig_id' => $ig, 'fb_page' => $fb, 'yt_handle' => $yt]));
        $mt = trim((string) ($in['meta_token'] ?? ''));
        if ($mt !== '') {
            if (!preg_match('/^[A-Za-z0-9_\-|.]{40,600}$/', $mt)) {
                throw new ApiException('That does not look like a Meta access token.', 422);
            }
            self::set('meta_token', Secret::encrypt($mt));
        } elseif (!empty($in['remove_meta'])) {
            self::set('meta_token', '');
        }
        $yk = trim((string) ($in['yt_key'] ?? ''));
        if ($yk !== '') {
            if (!preg_match('/^[A-Za-z0-9_\-]{30,60}$/', $yk)) {
                throw new ApiException('That does not look like a YouTube API key (it starts with AIza).', 422);
            }
            self::set('yt_key', Secret::encrypt($yk));
        } elseif (!empty($in['remove_yt'])) {
            self::set('yt_key', '');
        }
        return self::status();
    }

    /** Called at the end of requests: does the real work at most every 12 hours (checked with a file, no database). */
    public static function tick(): void
    {
        $file = STORAGE_PATH . '/cache/social.tick';
        if ((@filemtime($file) ?: 0) > time() - self::EVERY) {
            return;
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @touch($file);
        if (function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') {
            @fastcgi_finish_request();
        }
        try {
            if (self::get('meta_token') !== '' || self::get('yt_key') !== '') {
                self::run();
            }
        } catch (\Throwable $e) {
            app_log('social counts: ' . $e->getMessage());
        }
    }

    /** Ask Meta and YouTube now and write the facts. @return array status */
    public static function run(): array
    {
        $c = self::cfg();
        $got = [];
        $err = [];
        $mt = self::get('meta_token') !== '' ? Secret::decrypt(self::get('meta_token')) : '';
        if ($mt !== '') {
            foreach (['ig' => $c['ig_id'], 'fb' => $c['fb_page']] as $k => $id) {
                $r = self::http(self::GRAPH . rawurlencode($id) . '?' . http_build_query(['fields' => 'followers_count', 'access_token' => $mt]));
                if (isset($r['followers_count']) && is_numeric($r['followers_count'])) {
                    $got[$k] = (int) $r['followers_count'];
                } else {
                    $err[] = ($k === 'ig' ? 'Instagram' : 'Facebook') . ': ' . self::why($r);
                }
            }
        }
        $yk = self::get('yt_key') !== '' ? Secret::decrypt(self::get('yt_key')) : '';
        if ($yk !== '') {
            $r = self::http('https://www.googleapis.com/youtube/v3/channels?' . http_build_query(['part' => 'statistics', 'forHandle' => '@' . $c['yt_handle'], 'key' => $yk]));
            $n = $r['items'][0]['statistics']['subscriberCount'] ?? null;
            if (is_numeric($n)) {
                $got['yt'] = (int) $n;
            } else {
                $err[] = 'YouTube: ' . (isset($r['items']) && !$r['items'] ? 'channel @' . $c['yt_handle'] . ' not found' : self::why($r));
            }
        }
        $changed = false;
        foreach ($got as $k => $n) {
            $changed = self::write(self::FACTS[$k][0], self::FACTS[$k][1], $n) || $changed;
        }
        if ($changed) {
            \App\Core\Cache::flush('data');
            \App\Core\Cache::flush('pages');
            Varnish::purge();
        }
        $last = json_decode(self::get('last'), true) ?: [];
        foreach ($got as $k => $n) {
            $last[$k] = $n;
        }
        $last['at'] = date('Y-m-d H:i');
        $last['error'] = implode(' · ', $err);
        self::set('last', (string) json_encode($last));
        if ($err) {
            app_log('social counts: ' . implode(' | ', $err));
        }
        return self::status();
    }

    /** 197800 -> "198K", 15230 -> "15.2K", 1234567 -> "1.2M" */
    public static function short(int $n): string
    {
        $f = static function (float $v, int $d): string {
            $t = number_format($v, $d, '.', '');
            return $d > 0 ? rtrim(rtrim($t, '0'), '.') : $t;      // "15.0" -> "15", but "100" stays "100"
        };
        return match (true) {
            $n >= 1000000 => $f($n / 1000000, 1) . 'M',
            $n >= 100000 => $f($n / 1000, 0) . 'K',
            $n >= 1000 => $f($n / 1000, 1) . 'K',
            default => (string) $n,
        };
    }

    /** Write the fact (added when it does not exist yet). @return bool changed */
    private static function write(string $key, string $label, int $n): bool
    {
        StoreFacts::ensureTable();
        $row = Database::one('SELECT value, source FROM store_facts WHERE skey = ?', [$key]);
        if ($row && $row['source'] !== null) {
            return false;                                  // the owner made it an automatic count of something else
        }
        $old = (string) ($row['value'] ?? '');
        $new = self::short($n) . (str_ends_with($old, '+') ? '+' : '');
        if ($row === null) {
            $pos = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM store_facts');
            Database::execute("INSERT INTO store_facts (skey, label, kind, value, source, position) VALUES (?, ?, 'text', ?, NULL, ?)", [$key, $label, $new, $pos]);
            return true;
        }
        if ($new === $old) {
            return false;
        }
        Database::execute('UPDATE store_facts SET value = ? WHERE skey = ?', [$new, $key]);
        return true;
    }

    private static function why(array $r): string
    {
        $m = (string) ($r['error']['message'] ?? $r['_http'] ?? 'no answer');
        return mb_substr(preg_replace('/access_token=[^&\s]+|key=[^&\s]+/', '***', $m) ?? $m, 0, 160);
    }

    /** GET a JSON answer (8 s). Errors come back as ['_http' => text] or the service's own ['error' => …]. */
    private static function http(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            return ['_http' => 'could not connect (' . $cerr . ')'];
        }
        $j = json_decode((string) $body, true);
        return is_array($j) ? $j : ['_http' => 'HTTP ' . $code];
    }
}
