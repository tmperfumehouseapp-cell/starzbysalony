<?php
/**
 * Judge.me reviews: copies every published review from Judge.me (the reviews app used on Shopify) into this site's
 * `reviews` table, so the product pages show them and they stay even when the Shopify store is closed.
 * The owner pastes the PRIVATE API token in Admin > Settings > Reviews (Judge.me > Settings > Integrations > Judge.me API).
 * The token is saved encrypted (Core\Secret). Importing again only adds new reviews and updates changed ones (by Judge.me id).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;
use App\Core\Secret;
use App\Theme\ShopifyLinks;

final class JudgeMe
{
    private const API = 'https://judge.me/api/v1';
    private const PER_PAGE = 100;
    /** @var callable|null tests replace the HTTP call */
    public static $http = null;
    private static bool $ensured = false;

    public static function ensure(): void
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        $cols = array_column(Database::all('SHOW COLUMNS FROM reviews'), 'Field');
        if (!in_array('jm_id', $cols, true)) {
            Database::execute('ALTER TABLE reviews ADD COLUMN jm_id BIGINT UNSIGNED NULL, ADD UNIQUE KEY uq_reviews_jm (jm_id)');
        }
    }

    // ------------------------------------------------------------------ settings

    public static function settings(): array
    {
        self::ensure();
        $last = json_decode(Orders::get('jm.last', ''), true);
        return [
            'token_saved' => self::token() !== '',
            'shop' => self::shop(),
            'last' => is_array($last) ? $last : null,
            'count' => (int) Database::value('SELECT COUNT(*) FROM reviews WHERE jm_id IS NOT NULL'),
            'published' => (int) Database::value("SELECT COUNT(*) FROM reviews WHERE jm_id IS NOT NULL AND status = 'published'"),
            'diag' => json_decode(Orders::get('jm.diag', ''), true) ?: null,
        ];
    }

    private static function token(): string
    {
        $box = Orders::get('jm.token', '');
        return $box === '' ? '' : Secret::decrypt($box);
    }

    private static function shop(): string
    {
        $s = Orders::get('jm.shop', '');
        return $s !== '' ? $s : ShopifyLinks::STORE;
    }

    public static function save(array $in): array
    {
        $token = preg_replace('/\s+/', '', (string) ($in['token'] ?? '')) ?? '';
        if ($token !== '' && !preg_match('/^[A-Za-z0-9_\-]{10,200}$/', $token)) {
            throw new ApiException('The API token looks wrong. Copy the Private API token from Judge.me > Settings > Integrations > Judge.me API.', 422);
        }
        $shop = strtolower(trim((string) ($in['shop'] ?? '')));
        $shop = preg_replace('#^https?://#', '', rtrim($shop, '/')) ?? '';
        if ($shop !== '' && !preg_match('/^[a-z0-9][a-z0-9\-]*\.myshopify\.com$/', $shop)) {
            throw new ApiException('The shop must be your .myshopify.com address, like tmfragrance.myshopify.com.', 422);
        }
        if (!empty($in['token_clear'])) {
            Orders::set('jm.token', '');
        } elseif ($token !== '') {
            Orders::set('jm.token', Secret::encrypt($token));
        }
        Orders::set('jm.shop', $shop);
        return self::settings();
    }

    // ------------------------------------------------------------------ talk to Judge.me

    private static function get(string $path, array $q): array
    {
        $tok = self::token();
        if ($tok === '') {
            throw new ApiException('Paste the Judge.me Private API token and press Save first.', 422);
        }
        $url = self::API . $path . '?' . http_build_query($q + ['api_token' => $tok, 'shop_domain' => self::shop()]);
        if (is_callable(self::$http)) {
            [$code, $raw] = (self::$http)($url);
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40,
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: TM-Perfume-House-site']]);
            $raw = (string) curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($code === 0) {
                app_log('judge.me: ' . $err);
                throw new ApiException('Could not reach Judge.me. Please try again in a minute.', 502);
            }
        }
        $j = json_decode((string) $raw, true);
        if ($code === 401 || $code === 403) {
            throw new ApiException('Judge.me refused the token. Use the PRIVATE API token (not the public one) and check the shop address.', 422);
        }
        if ($code === 404) {
            throw new ApiException('Judge.me does not know this shop. The shop must be the .myshopify.com address the reviews app is installed on.', 422);
        }
        if ($code >= 400 || !is_array($j)) {
            throw new ApiException('Judge.me answered with an error (' . $code . '). Please try again in a minute.', 502);
        }
        return $j;
    }

    /** "Test connection": how many reviews Judge.me has. */
    public static function test(): array
    {
        $j = self::get('/reviews/count', []);
        return ['ok' => true, 'count' => (int) ($j['count'] ?? 0)];
    }

    /**
     * Imports a few pages per call (so the request never times out). The admin page calls again with the page it got
     * back until done = true. Params: page (1 = start).
     */
    public static function import(int $page): array
    {
        self::ensure();
        $page = max(1, $page);
        $t0 = microtime(true);
        $added = $updated = $skipped = $nomatch = 0;
        $done = false;
        // products: by Shopify id and by handle
        $byShop = $byHandle = $byTitle = [];
        foreach (Database::all('SELECT id, shopify_id, handle, title FROM products') as $p) {
            if ((int) $p['shopify_id'] > 0) {
                $byShop[(string) $p['shopify_id']] = (int) $p['id'];
            }
            $byHandle[strtolower((string) $p['handle'])] = (int) $p['id'];
            $byTitle[self::norm((string) $p['title'])] = (int) $p['id'];
        }
        // what did not match / why reviews are hidden (shown on the settings page), added up over one import run
        $diag = $page > 1 ? (json_decode(Orders::get('jm.diag', ''), true) ?: []) : [];
        $diag += ['nomatch' => [], 'hidden' => []];
        $touched = [];
        while (microtime(true) - $t0 < 20) {
            $j = self::get('/reviews', ['per_page' => self::PER_PAGE, 'page' => $page]);
            $list = is_array($j['reviews'] ?? null) ? $j['reviews'] : [];
            foreach ($list as $r) {
                $res = self::one($r, $byShop, $byHandle, $byTitle, $diag);
                if ($res[0] === 'added') { $added++; } elseif ($res[0] === 'updated') { $updated++; } elseif ($res[0] === 'nomatch') { $nomatch++; } else { $skipped++; }
                if ($res[1]) { $touched[$res[1]] = true; }
            }
            if (count($list) < self::PER_PAGE) {
                $done = true;
                break;
            }
            $page++;
            if ($page > 500) {
                $done = true;
                break;
            }
        }
        self::recount(array_keys($touched));
        arsort($diag['nomatch']);
        $diag['nomatch'] = array_slice($diag['nomatch'], 0, 40, true);
        Orders::set('jm.diag', json_encode($diag, JSON_UNESCAPED_UNICODE));
        $st = ['at' => date('Y-m-d H:i'), 'page' => $page, 'done' => $done];
        $prev = json_decode(Orders::get('jm.last', ''), true);
        if ($page > 1 && is_array($prev) && empty($prev['done'])) {       // add up the counts of one import run
            foreach (['added', 'updated', 'skipped', 'nomatch'] as $k) {
                $st[$k] = (int) ($prev[$k] ?? 0);
            }
        }
        foreach (['added' => $added, 'updated' => $updated, 'skipped' => $skipped, 'nomatch' => $nomatch] as $k => $v) {
            $st[$k] = ($st[$k] ?? 0) + $v;
        }
        Orders::set('jm.last', json_encode($st));
        return ['done' => $done, 'next' => $page + 1, 'run' => $st] + self::settings();
    }

    /** @return array{0:string,1:int} what happened + the product id */
    private static function norm(string $t): string
    {
        $t = strtolower(preg_replace('/\s*\|.*$/', '', $t) ?? $t);
        return trim(preg_replace('/[^a-z0-9]+/', ' ', $t) ?? '');
    }

    private static function one(array $r, array $byShop, array $byHandle, array $byTitle, array &$diag): array
    {
        $id = (int) ($r['id'] ?? 0);
        if ($id <= 0) {
            return ['skipped', 0];
        }
        $h = strtolower((string) ($r['product_handle'] ?? ''));
        $pid = $byShop[(string) ($r['product_external_id'] ?? '')] ?? ($byHandle[$h] ?? ($byTitle[self::norm((string) ($r['product_title'] ?? ''))] ?? 0));
        if (!$pid) {                     // a review of the whole shop, or of a product that is not on this site
            $k = mb_substr(($r['product_title'] ?? '') !== '' ? (string) $r['product_title'] : ($h !== '' ? $h : 'Shop review (no product)'), 0, 120)
                . ' [' . ($h !== '' ? $h : '-') . ' / ' . (string) ($r['product_external_id'] ?? '-') . ']';
            $diag['nomatch'][$k] = ($diag['nomatch'][$k] ?? 0) + 1;
            return ['nomatch', 0];
        }
        $why = empty($r['published']) ? 'Not published in Judge.me' : (!empty($r['hidden']) ? 'Hidden in Judge.me' : ((string) ($r['curated'] ?? 'ok') === 'spam' ? 'Marked as spam' : ''));
        if ($why !== '') {
            $why .= ' (curated: ' . (string) ($r['curated'] ?? '-') . ')';
            $diag['hidden'][$why] = ($diag['hidden'][$why] ?? 0) + 1;
        }
        $show = $why === '';
        $pics = [];
        foreach ((array) ($r['pictures'] ?? []) as $pic) {
            if (!is_array($pic) || !empty($pic['hidden'])) {
                continue;
            }
            $u = (string) ($pic['urls']['huge'] ?? $pic['urls']['original'] ?? '');
            if (preg_match('#^https://#', $u)) {
                $pics[] = mb_substr($u, 0, 600);
            }
        }
        $name = trim((string) ($r['reviewer']['name'] ?? ''));
        $at = strtotime((string) ($r['created_at'] ?? '')) ?: time();
        $row = [
            'product_id' => $pid, 'author' => mb_substr($name !== '' ? $name : 'Customer', 0, 255),
            'rating' => max(1, min(5, (int) ($r['rating'] ?? 5))),
            'title' => ($t = trim((string) ($r['title'] ?? ''))) !== '' ? mb_substr($t, 0, 500) : null,
            'body' => ($b = trim(strip_tags((string) ($r['body'] ?? '')))) !== '' ? mb_substr($b, 0, 8000) : null,
            'photos_json' => $pics ? json_encode(array_slice($pics, 0, 6), JSON_UNESCAPED_SLASHES) : null,
            'is_verified' => in_array((string) ($r['verified'] ?? ''), ['buyer', 'verified-purchase', 'email', 'yes', 'true', '1'], true) ? 1 : 0,
            'status' => $show ? 'published' : 'hidden', 'created_at' => date('Y-m-d H:i:s', $at),
        ];
        $old = Database::one('SELECT id FROM reviews WHERE jm_id = ?', [$id]);
        if ($old) {
            $set = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
            Database::execute("UPDATE reviews SET $set WHERE id = ?", array_merge(array_values($row), [(int) $old['id']]));
            return ['updated', $pid];
        }
        Database::insert('reviews', $row + ['jm_id' => $id, 'email' => null]);
        return ['added', $pid];
    }

    /** The stars and the count on the product (and in lists) follow the reviews that are shown. */
    private static function recount(array $pids): void
    {
        foreach ($pids as $pid) {
            $s = Database::one("SELECT COUNT(*) n, AVG(rating) a FROM reviews WHERE product_id = ? AND status = 'published'", [(int) $pid]);
            if ($s && (int) $s['n'] > 0) {
                Database::execute('UPDATE products SET rating = ?, rating_count = ? WHERE id = ?', [round((float) $s['a'], 2), (int) $s['n'], (int) $pid]);
            }
        }
    }
}
