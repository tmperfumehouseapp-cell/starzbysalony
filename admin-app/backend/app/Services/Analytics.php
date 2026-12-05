<?php
/**
 * Shop analytics (like Shopify's): visits, where visitors arrive from, landing pages, WhatsApp taps by page,
 * reach and clicks of product cards and banners (analytics_items), add to cart, and the steps from visit to order.
 * Filled by backend/t.php (store/js/track.js). No personal data: a random visitor id per browser, no IP kept.
 * Kept 13 months.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class Analytics
{
    /** Addresses that robots and hacker scans try (not customers): never counted as broken links. */
    public const NOT_PAGES = '#(\\.(php\\d?|env|git|sql|bak|zip|xml|txt|ico|png|jpe?g|gif|webp|svg|js|css|map|json|asp|aspx|cgi|lock|sum|ya?ml|toml|log|ini|conf|sh|py|rb)$)|/wp-|/\\.|cgi-bin|phpmyadmin|-check-missing-page$|^/(vendor|node_modules|lib|storage|telescope|_ignition|health|actuator|debug|admin\\.|server-status|www\\.git|\\.git|_t)(/|$)|reconx|__[a-z0-9_]*__#i';

    private const PAGES = ['home', 'collection', 'product', 'offer', 'about', 'help', 'account', 'checkout', 'thanks', 'other'];
    private const EVENTS = ['view', 'wa', 'atc'];
    private const BOTS = '/bot|crawl|spider|slurp|facebookexternalhit|preview|lighthouse|pagespeed|headlesschrome|curl|wget|python|monitor|uptime/i';
    private static bool $ensured = false;

    public static function ensure(): void
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        Database::execute("CREATE TABLE IF NOT EXISTS analytics_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            day DATE NOT NULL,
            event ENUM('view','wa','atc') NOT NULL,
            page_type VARCHAR(20) NOT NULL DEFAULT 'other',
            path VARCHAR(255) NOT NULL DEFAULT '',
            visitor CHAR(16) NOT NULL,
            session CHAR(16) NOT NULL,
            new_session TINYINT(1) NOT NULL DEFAULT 0,
            source VARCHAR(40) NOT NULL DEFAULT '',
            device VARCHAR(10) NOT NULL DEFAULT '',
            button VARCHAR(80) NOT NULL DEFAULT '',
            wa_number VARCHAR(16) NOT NULL DEFAULT '',
            PRIMARY KEY (id), KEY idx_an_day (day, event), KEY idx_an_session (session), KEY idx_an_visitor (visitor, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // older tables only knew 'view' and 'wa'
        $type = (string) (Database::one("SHOW COLUMNS FROM analytics_events LIKE 'event'")['Type'] ?? '');
        if ($type !== '' && !str_contains($type, "'atc'")) {
            Database::execute("ALTER TABLE analytics_events MODIFY event ENUM('view','wa','atc') NOT NULL");
        }
        // reach and clicks: one row per day, item and visitor (kind p = product card, b = banner / picture link)
        Database::execute("CREATE TABLE IF NOT EXISTS analytics_items (
            day DATE NOT NULL,
            kind CHAR(1) NOT NULL,
            item VARCHAR(120) NOT NULL,
            visitor CHAR(16) NOT NULL,
            page_type VARCHAR(20) NOT NULL DEFAULT 'other',
            imps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            clicks SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (day, kind, item, visitor), KEY idx_ai_item (kind, item, day), KEY idx_ai_visitor (visitor, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // problems and extra notes: broken links (nf), failed payments (payfail), checkout problems (ckerr), script errors (jserr),
        // page speed (speed: n1 = LCP ms, n2 = slowest tap ms, n3 = page jumps x1000) and searches (search: n1 = results)
        Database::execute("CREATE TABLE IF NOT EXISTS analytics_notes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            day DATE NOT NULL,
            kind ENUM('nf','payfail','ckerr','jserr','speed','search') NOT NULL,
            page_type VARCHAR(20) NOT NULL DEFAULT 'other',
            path VARCHAR(255) NOT NULL DEFAULT '',
            detail VARCHAR(200) NOT NULL DEFAULT '',
            extra VARCHAR(120) NOT NULL DEFAULT '',
            n1 INT NOT NULL DEFAULT 0,
            n2 INT NOT NULL DEFAULT 0,
            n3 INT NOT NULL DEFAULT 0,
            visitor CHAR(16) NOT NULL DEFAULT '',
            PRIMARY KEY (id), KEY idx_nt_day (kind, day), KEY idx_nt_visitor (visitor, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    // ------------------------------------------------------------------ record

    public static function record(array $in, string $ua): void
    {
        if ($ua === '' || preg_match(self::BOTS, $ua)) {
            return;
        }
        // only from our own pages
        $ref = (string) ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($ref !== '' && strtolower((string) parse_url($ref, PHP_URL_HOST)) !== preg_replace('/:\d+$/', '', $host)) {
            return;
        }
        $e = (string) ($in['e'] ?? '');
        $v = (string) ($in['v'] ?? '');
        $s = (string) ($in['s'] ?? '');
        if (in_array($e, ['imp', 'clk'], true) && preg_match('/^[a-f0-9]{16}$/', $v)) {
            self::ensure();
            self::items($e, $in, $v);
            return;
        }
        if ($e === 'gack' && preg_match('/^[a-f0-9]{16}$/', $v)) {
            self::gack($in, $v, $ua);
            return;
        }
        if ($e === 'note' && preg_match('/^[a-f0-9]{16}$/', $v)) {
            self::ensure();
            self::note($in, $v);
            return;
        }
        if (!in_array($e, self::EVENTS, true) || !preg_match('/^[a-f0-9]{16}$/', $v) || !preg_match('/^[a-f0-9]{16}$/', $s)) {
            return;
        }
        self::ensure();
        // one browser cannot fill the table: at most 500 notes a day
        if ((int) Database::value('SELECT COUNT(*) FROM analytics_events WHERE visitor = ? AND day = CURDATE()', [$v]) >= 500) {
            return;
        }
        $page = in_array($in['p'] ?? '', self::PAGES, true) ? (string) $in['p'] : 'other';
        $path = mb_substr(preg_replace('/[^\x20-\x7e]/', '', (string) ($in['u'] ?? '')) ?? '', 0, 250);
        $w = (int) ($in['w'] ?? 0);
        $device = $w > 0 && $w < 768 ? 'mobile' : ($w >= 768 && $w < 1100 && preg_match('/iPad|Tablet|Android(?!.*Mobile)/i', $ua) ? 'tablet' : ($w > 0 ? 'desktop' : (preg_match('/Mobile|Android|iPhone/i', $ua) ? 'mobile' : 'desktop')));
        $new = !empty($in['n']) && $e === 'view' ? 1 : 0;
        Database::insert('analytics_events', [
            'day' => date('Y-m-d'), 'event' => $e, 'page_type' => $page, 'path' => $path === '' ? '/' : $path,
            'visitor' => $v, 'session' => $s, 'new_session' => $new,
            'source' => $new ? self::source((string) ($in['r'] ?? ''), (string) ($in['us'] ?? ''), $host) : '',
            'device' => $device,
            'button' => $e === 'wa' ? mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($in['b'] ?? '')) ?? ''), 0, 80)
                : ($e === 'atc' ? self::item((string) ($in['h'] ?? '')) : ''),     // add to cart: the product handle
            'wa_number' => $e === 'wa' ? substr(preg_replace('/[^0-9a-z]/', '', (string) ($in['wn'] ?? '')) ?? '', 0, 16) : '',
        ]);
        if (random_int(1, 1000) === 1) {
            Database::execute('DELETE FROM analytics_events WHERE day < CURDATE() - INTERVAL 13 MONTH');
            Database::execute('DELETE FROM analytics_items WHERE day < CURDATE() - INTERVAL 13 MONTH');
            Database::execute('DELETE FROM analytics_notes WHERE day < CURDATE() - INTERVAL 13 MONTH');
        }
    }

    /**
     * Google Analytics check, one row per page (track.js "gack"): which app / phone, was the page on screen,
     * did Google's script load (ms), did a Google hit leave the phone, how long the visitor stayed (ms).
     * Kept 30 days. Read by .github/tools/visits-window.php.
     */
    private static function gack(array $in, string $visitor, string $ua): void
    {
        Database::execute("CREATE TABLE IF NOT EXISTS analytics_gack (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            visitor CHAR(16) NOT NULL,
            app VARCHAR(12) NOT NULL DEFAULT '',
            os VARCHAR(8) NOT NULL DEFAULT '',
            page_type VARCHAR(20) NOT NULL DEFAULT 'other',
            vis0 VARCHAR(10) NOT NULL DEFAULT '',
            seen TINYINT(1) NOT NULL DEFAULT 0,
            tag TINYINT(1) NOT NULL DEFAULT 0,
            gload TINYINT(1) NOT NULL DEFAULT 0,
            gms INT UNSIGNED NOT NULL DEFAULT 0,
            ghit TINYINT(1) NOT NULL DEFAULT 0,
            stay INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id), KEY idx_gk_at (at), KEY idx_gk_visitor (visitor, at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if ((int) Database::value('SELECT COUNT(*) FROM analytics_gack WHERE visitor = ? AND at > NOW() - INTERVAL 1 DAY', [$visitor]) >= 200) {
            return;
        }
        $app = preg_match('/Instagram/i', $ua) ? 'instagram' : (preg_match('/FBAN|FBAV|FB_IAB|FBIOS|FB4A/i', $ua) ? 'facebook'
            : (preg_match('/WhatsApp/i', $ua) ? 'whatsapp' : (preg_match('/; wv\)|Version\/[\d.]+ Chrome\/[\d.]+ Mobile/i', $ua) ? 'webview'
            : (preg_match('/SamsungBrowser/i', $ua) ? 'samsung' : (preg_match('/CriOS|Chrome/i', $ua) ? 'chrome' : (preg_match('/Safari/i', $ua) ? 'safari' : 'other'))))));
        $os = preg_match('/iPhone|iPad|iPod/i', $ua) ? 'ios' : (preg_match('/Android/i', $ua) ? 'android' : 'other');
        $vis = (string) ($in['v0'] ?? '');
        Database::insert('analytics_gack', [
            'visitor' => $visitor, 'app' => $app, 'os' => $os,
            'page_type' => in_array($in['p'] ?? '', self::PAGES, true) ? (string) $in['p'] : 'other',
            'vis0' => in_array($vis, ['visible', 'hidden', 'prerender'], true) ? $vis : 'unknown',
            'seen' => empty($in['sn']) ? 0 : 1, 'tag' => empty($in['tg']) ? 0 : 1, 'gload' => empty($in['gl']) ? 0 : 1,
            'gms' => max(0, min(600000, (int) ($in['gm'] ?? 0))), 'ghit' => empty($in['gh']) ? 0 : 1,
            'stay' => max(0, min(3600000, (int) ($in['st'] ?? 0))),
        ]);
        if (random_int(1, 500) === 1) {
            Database::execute('DELETE FROM analytics_gack WHERE at < NOW() - INTERVAL 30 DAY');
        }
    }

    /** A product handle or a page path, cleaned (letters, digits, - _ /). */
    private static function item(string $x): string
    {
        return substr(strtolower(preg_replace('#[^a-zA-Z0-9_\-/]#', '', $x) ?? ''), 0, 120);
    }

    /**
     * Reach and clicks. imp: { i: [[kind, item], ...] } = cards that were at least half on screen (once per page view).
     * clk: { i: [[kind, item]] } = a tap on that card. Counted per visitor and day, so "seen by" = people (reach).
     */
    private static function items(string $e, array $in, string $visitor): void
    {
        $list = is_array($in['i'] ?? null) ? array_slice($in['i'], 0, $e === 'clk' ? 1 : 60) : [];
        // one browser cannot fill the table
        if (!$list || (int) Database::value('SELECT COUNT(*) FROM analytics_items WHERE visitor = ? AND day = CURDATE()', [$visitor]) >= 1500) {
            return;
        }
        $page = in_array($in['p'] ?? '', self::PAGES, true) ? (string) $in['p'] : 'other';
        $seen = [];
        foreach ($list as $x) {
            if (!is_array($x) || count($x) !== 2 || !in_array($x[0], ['p', 'b'], true)) {
                continue;
            }
            $it = self::item((string) $x[1]);
            if ($it === '' || isset($seen[$x[0] . $it])) {
                continue;
            }
            $seen[$x[0] . $it] = true;
            $imp = $e === 'imp' ? 1 : 0;
            Database::execute('INSERT INTO analytics_items (day, kind, item, visitor, page_type, imps, clicks) VALUES (CURDATE(), ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE imps = LEAST(imps + VALUES(imps), 60000), clicks = LEAST(clicks + VALUES(clicks), 60000)',
                [$x[0], $it, $visitor, $page, $imp, 1 - $imp]);
        }
    }

    private static function txt(mixed $x, int $max): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1f\x7f]/', '', (string) $x) ?? '') ?? ''), 0, $max);
    }

    /** SQL: script errors that are not from our pages (in-app browser of Facebook / Instagram, browser add-ons). */
    public const JSERR_OURS = "COALESCE(extra, '') NOT LIKE 'iabjs:%' AND COALESCE(extra, '') NOT LIKE '%-extension:%' AND COALESCE(detail, '') NOT LIKE '%Java object is gone%' AND COALESCE(detail, '') NOT LIKE '%Error invoking postMessage%' AND COALESCE(detail, '') NOT LIKE '%ViewTransition%' AND COALESCE(detail, '') NOT LIKE '%Transition was aborted%' AND COALESCE(detail, '') NOT LIKE '%Transition was skipped%' AND COALESCE(detail, '') NOT LIKE '%webkit.messageHandlers%' AND COALESCE(detail, '') NOT LIKE '%reading ''messageHandlers''%' AND COALESCE(detail, '') NOT LIKE '%window.ethereum%' AND COALESCE(detail, '') NOT LIKE '%''selectedAddress''%' AND COALESCE(detail, '') NOT LIKE '%IABInnerFrame%' AND COALESCE(detail, '') NOT LIKE '%window._META%'";   // last one: the Facebook app browser on iPhone (2 Dec 2026)

    /** True for a script error that comes from the visitor's app, browser add-on or the browser itself (page-change animation), not from our website code. */
    public static function notOurs(string $msg, string $src): bool
    {
        return (bool) preg_match('#^(?!https?:)[a-z][a-z0-9+.-]*://#i', $src)
            || (bool) preg_match('/Java object is gone|Error invoking postMessage|__gCrWeb|instantSearchSDKJSBridge|zaloJSV2|Transition was aborted|ViewTransition/i', $msg);
    }

    /**
     * A note from the website (track.js): { k: payfail|ckerr|jserr|speed|search, ... }.
     *   payfail { m: online|cod, a: amount in rupees }      ckerr { d: message, m }
     *   jserr   { d: message, x: file:line }                 speed { r: fast|average|slow, l: LCP ms, i: tap ms, c: jumps x1000 }
     *   search  { d: what was typed, c: number of results }
     */
    private static function note(array $in, string $visitor): void
    {
        $k = (string) ($in['k'] ?? '');
        if (!in_array($k, ['payfail', 'ckerr', 'jserr', 'speed', 'search'], true)) {
            return;
        }
        // one browser cannot fill the table
        if ((int) Database::value('SELECT COUNT(*) FROM analytics_notes WHERE visitor = ? AND day = CURDATE()', [$visitor]) >= 300) {
            return;
        }
        $page = in_array($in['p'] ?? '', self::PAGES, true) ? (string) $in['p'] : 'other';
        $path = mb_substr(preg_replace('/[^\x20-\x7e]/', '', (string) ($in['u'] ?? '')) ?? '', 0, 250);
        $num = static fn($x, int $max): int => max(0, min($max, (int) round((float) $x)));
        $row = ['day' => date('Y-m-d'), 'kind' => $k, 'page_type' => $page, 'path' => $path === '' ? '/' : $path, 'visitor' => $visitor];
        if ($k === 'payfail') {
            $row += ['extra' => ($in['m'] ?? '') === 'cod' ? 'cod' : 'online', 'n1' => $num($in['a'] ?? 0, 10000000)];
        } elseif ($k === 'ckerr') {
            $row += ['detail' => self::txt($in['d'] ?? '', 200) ?: 'unknown', 'extra' => ($in['m'] ?? '') === 'cod' ? 'cod' : 'online'];
        } elseif ($k === 'jserr') {
            $row += ['detail' => self::txt($in['d'] ?? '', 200), 'extra' => self::txt($in['x'] ?? '', 120)];
            if ($row['detail'] === '' || self::notOurs($row['detail'], $row['extra'])) {
                return;
            }
        } elseif ($k === 'speed') {
            $r = (string) ($in['r'] ?? '');
            if (!in_array($r, ['fast', 'average', 'slow'], true)) {
                return;
            }
            $row += ['extra' => $r, 'n1' => $num($in['l'] ?? 0, 600000), 'n2' => $num($in['i'] ?? 0, 600000), 'n3' => $num($in['c'] ?? 0, 100000)];
        } else {
            $q = mb_strtolower(self::txt($in['d'] ?? '', 100));
            if (mb_strlen($q) < 2) {
                return;
            }
            $row += ['detail' => $q, 'n1' => $num($in['c'] ?? 0, 100000)];
        }
        Database::insert('analytics_notes', $row);
    }

    /**
     * A broken link: a visitor opened a page of the shop that does not exist (404). Recorded by the server, so it also
     * works for pages without track.js. Only real page opens by a browser (not bots, not pictures / scripts, not staff).
     */
    public static function notFound(string $path): void
    {
        try {
            $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
            if ($ua === '' || preg_match(self::BOTS, $ua) || ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '') !== 'navigate' || ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document') !== 'document'
                || preg_match(self::NOT_PAGES, $path)) {
                return;
            }
            self::ensure();
            if ((int) Database::value("SELECT COUNT(*) FROM analytics_notes WHERE kind = 'nf' AND day = CURDATE()") >= 5000) {
                return;
            }
            $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
            $host = strtolower((string) parse_url($ref, PHP_URL_HOST));
            $mine = preg_replace('/^www\./', '', preg_replace('/:\d+$/', '', strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''))) ?? '');
            $from = $ref === '' ? '' : (preg_replace('/^www\./', '', $host) === $mine ? (string) (parse_url($ref, PHP_URL_PATH) ?: '/') : $host);
            Database::insert('analytics_notes', ['day' => date('Y-m-d'), 'kind' => 'nf', 'page_type' => 'other',
                'path' => mb_substr(preg_replace('/[^\x20-\x7e]/', '', $path) ?? '', 0, 250), 'detail' => self::txt($from, 200)]);
        } catch (\Throwable $e) {
            app_log('analytics 404 note: ' . $e->getMessage());
        }
    }

    /** Where the visitor came from: Google, Instagram, Facebook, WhatsApp, YouTube, Direct, or the other website's name. */
    public static function source(string $referrer, string $utm, string $myHost): string
    {
        $u = strtolower(trim($utm));
        $map = ['ig' => 'Instagram', 'instagram' => 'Instagram', 'fb' => 'Facebook', 'facebook' => 'Facebook', 'whatsapp' => 'WhatsApp', 'wa' => 'WhatsApp',
            'google' => 'Google', 'youtube' => 'YouTube', 'yt' => 'YouTube', 'email' => 'Email', 'sms' => 'SMS'];
        if ($u !== '') {
            return $map[$u] ?? mb_substr(ucfirst($u), 0, 40);
        }
        $h = strtolower((string) parse_url($referrer, PHP_URL_HOST));
        if ($h === '') {
            return 'Direct';
        }
        $h = preg_replace('/^www\./', '', $h) ?? $h;
        if ($h === preg_replace('/^www\./', '', preg_replace('/:\d+$/', '', $myHost) ?? '')) {
            return 'Direct';
        }
        foreach (['google.' => 'Google', 'instagram.com' => 'Instagram', 'facebook.com' => 'Facebook', 'fb.com' => 'Facebook', 'whatsapp' => 'WhatsApp',
            'wa.me' => 'WhatsApp', 'youtube.com' => 'YouTube', 'youtu.be' => 'YouTube', 'bing.com' => 'Bing', 'yahoo.' => 'Yahoo', 't.co' => 'X (Twitter)',
            'twitter.com' => 'X (Twitter)', 'pinterest.' => 'Pinterest', 'chatgpt.com' => 'ChatGPT', 'shopify' => 'Shopify'] as $k => $name) {
            if (str_contains($h, $k)) {
                return $name;
            }
        }
        return mb_substr($h, 0, 40);
    }

    // ------------------------------------------------------------------ report

    /** Params: range (today|yesterday|7d|30d|90d), or from/to (YYYY-MM-DD). */
    public static function report(array $in): array
    {
        self::ensure();
        [$from, $to, $label] = self::range($in);
        $w = 'day BETWEEN ? AND ?';
        $a = [$from, $to];
        $t = Database::one("SELECT COUNT(DISTINCT visitor) visitors, SUM(new_session) sessions, SUM(event = 'view') views, SUM(event = 'wa') wa,
                COUNT(DISTINCT CASE WHEN event = 'wa' THEN visitor END) wa_visitors FROM analytics_events WHERE $w", $a) ?? [];
        $visitors = (int) ($t['visitors'] ?? 0);
        $byPage = Database::all("SELECT page_type, SUM(event = 'view') views, SUM(event = 'wa') wa, COUNT(DISTINCT CASE WHEN event = 'view' THEN visitor END) visitors,
                COUNT(DISTINCT CASE WHEN event = 'wa' THEN visitor END) wa_visitors
            FROM analytics_events WHERE $w GROUP BY page_type ORDER BY wa DESC, views DESC", $a);
        $sources = Database::all("SELECT s.source, COUNT(DISTINCT s.session) sessions, COUNT(x.id) wa
            FROM analytics_events s LEFT JOIN analytics_events x ON x.session = s.session AND x.event = 'wa'
            WHERE s.day BETWEEN ? AND ? AND s.new_session = 1 GROUP BY s.source ORDER BY sessions DESC LIMIT 15", $a);
        return [
            'label' => $label, 'from' => $from, 'to' => $to,
            'totals' => [
                'visitors' => $visitors, 'sessions' => (int) ($t['sessions'] ?? 0), 'views' => (int) ($t['views'] ?? 0),
                'wa' => (int) ($t['wa'] ?? 0), 'waVisitors' => (int) ($t['wa_visitors'] ?? 0),
                'waRate' => $visitors ? round((int) ($t['wa_visitors'] ?? 0) / $visitors * 100, 1) : 0,
            ],
            'pages' => array_map(static fn($r) => ['type' => (string) $r['page_type'], 'views' => (int) $r['views'], 'wa' => (int) $r['wa'],
                'rate' => (int) $r['visitors'] ? round((int) $r['wa_visitors'] / (int) $r['visitors'] * 100, 1) : 0], $byPage),
            'buttons' => array_map(static fn($r) => ['button' => (string) $r['button'], 'page' => (string) $r['page_type'], 'clicks' => (int) $r['c']],
                Database::all("SELECT button, page_type, COUNT(*) c FROM analytics_events WHERE $w AND event = 'wa' GROUP BY button, page_type ORDER BY c DESC LIMIT 15", $a)),
            'waPaths' => array_map(static fn($r) => ['path' => (string) $r['path'], 'page' => (string) $r['page_type'], 'clicks' => (int) $r['c']],
                Database::all("SELECT path, page_type, COUNT(*) c FROM analytics_events WHERE $w AND event = 'wa' GROUP BY path, page_type ORDER BY c DESC LIMIT 15", $a)),
            'numbers' => array_map(static fn($r) => ['number' => (string) $r['wa_number'], 'clicks' => (int) $r['c']],
                Database::all("SELECT wa_number, COUNT(*) c FROM analytics_events WHERE $w AND event = 'wa' GROUP BY wa_number ORDER BY c DESC LIMIT 10", $a)),
            'sources' => array_map(static fn($r) => ['source' => (string) $r['source'], 'sessions' => (int) $r['sessions'], 'wa' => (int) $r['wa']], $sources),
            'landing' => array_map(static fn($r) => ['path' => (string) $r['path'], 'page' => (string) $r['page_type'], 'sessions' => (int) $r['c']],
                Database::all("SELECT path, page_type, COUNT(*) c FROM analytics_events WHERE $w AND new_session = 1 GROUP BY path, page_type ORDER BY c DESC LIMIT 15", $a)),
            'topPages' => array_map(static fn($r) => ['path' => (string) $r['path'], 'page' => (string) $r['page_type'], 'views' => (int) $r['c']],
                Database::all("SELECT path, page_type, COUNT(*) c FROM analytics_events WHERE $w AND event = 'view' GROUP BY path, page_type ORDER BY c DESC LIMIT 15", $a)),
            'devices' => array_map(static fn($r) => ['device' => (string) $r['device'], 'visitors' => (int) $r['c']],
                Database::all("SELECT device, COUNT(DISTINCT visitor) c FROM analytics_events WHERE $w GROUP BY device ORDER BY c DESC", $a)),
            'daily' => self::daily($from, $to),
            'reach' => self::reachTotals($from, $to),
            'funnel' => self::funnel($from, $to),
            'engagement' => self::engagement($from, $to),
            'products' => self::products($from, $to),
            'top30' => AllTop30::status(),
            'banners' => self::banners($from, $to),
            'issues' => self::issues($from, $to),
            'lab' => self::labSpeed(),
            // the same numbers for the period just before (for "▲ 12%")
            'prev' => self::prevTotals($from, $to),
        ];
    }

    /** Every day of the period (empty days too): visitors, WhatsApp taps, product reach and clicks. */
    private static function daily(string $from, string $to): array
    {
        $ev = [];
        foreach (Database::all("SELECT day, COUNT(DISTINCT visitor) visitors, SUM(event = 'wa') wa, SUM(event = 'atc') atc,
                COUNT(DISTINCT CASE WHEN event = 'view' AND page_type = 'thanks' THEN session END) ordered FROM analytics_events WHERE day BETWEEN ? AND ? GROUP BY day", [$from, $to]) as $r) {
            $ev[(string) $r['day']] = $r;
        }
        $it = [];
        foreach (Database::all("SELECT day, COUNT(DISTINCT CASE WHEN imps > 0 THEN visitor END) reach, SUM(imps) imps, SUM(clicks) clicks FROM analytics_items WHERE day BETWEEN ? AND ? AND kind = 'p' GROUP BY day", [$from, $to]) as $r) {
            $it[(string) $r['day']] = $r;
        }
        $out = [];
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $out[] = ['day' => $d, 'visitors' => (int) ($ev[$d]['visitors'] ?? 0), 'wa' => (int) ($ev[$d]['wa'] ?? 0), 'atc' => (int) ($ev[$d]['atc'] ?? 0), 'ordered' => (int) ($ev[$d]['ordered'] ?? 0),
                'reach' => (int) ($it[$d]['reach'] ?? 0), 'imps' => (int) ($it[$d]['imps'] ?? 0), 'clicks' => (int) ($it[$d]['clicks'] ?? 0)];
        }
        return $out;
    }

    /** Product cards: people who saw at least one (reach), times shown, taps, tap rate. */
    private static function reachTotals(string $from, string $to): array
    {
        $r = Database::one("SELECT COUNT(DISTINCT CASE WHEN imps > 0 THEN visitor END) reach, COALESCE(SUM(imps), 0) imps, COALESCE(SUM(clicks), 0) clicks,
                COUNT(DISTINCT CASE WHEN clicks > 0 THEN visitor END) clickers FROM analytics_items WHERE day BETWEEN ? AND ? AND kind = 'p'", [$from, $to]) ?? [];
        $imps = (int) ($r['imps'] ?? 0);
        $clicks = (int) ($r['clicks'] ?? 0);
        return ['reach' => (int) ($r['reach'] ?? 0), 'imps' => $imps, 'clicks' => $clicks, 'clickers' => (int) ($r['clickers'] ?? 0),
            'ctr' => $imps ? round($clicks / $imps * 100, 1) : 0];
    }

    /** Visits that got to each step: visit → product page → added to cart → checkout → order placed. */
    private static function funnel(string $from, string $to): array
    {
        $r = Database::one("SELECT COUNT(DISTINCT session) visits,
                COUNT(DISTINCT CASE WHEN event = 'view' AND page_type = 'product' THEN session END) product,
                COUNT(DISTINCT CASE WHEN event = 'atc' THEN session END) cart,
                COUNT(DISTINCT CASE WHEN event = 'view' AND page_type = 'checkout' THEN session END) checkout,
                COUNT(DISTINCT CASE WHEN event = 'view' AND page_type = 'thanks' THEN session END) ordered
            FROM analytics_events WHERE day BETWEEN ? AND ?", [$from, $to]) ?? [];
        return array_map('intval', ['visits' => $r['visits'] ?? 0, 'product' => $r['product'] ?? 0, 'cart' => $r['cart'] ?? 0, 'checkout' => $r['checkout'] ?? 0, 'ordered' => $r['ordered'] ?? 0]);
    }

    /** Pages per visit, visits that left after one page, average time of visits with 2+ pages (seconds). */
    private static function engagement(string $from, string $to): array
    {
        $r = Database::one("SELECT COUNT(*) visits, SUM(v = 1) single, AVG(v) pages, AVG(CASE WHEN v > 1 THEN LEAST(secs, 3600) END) secs
            FROM (SELECT session, SUM(event = 'view') v, TIMESTAMPDIFF(SECOND, MIN(at), MAX(at)) secs FROM analytics_events
                  WHERE day BETWEEN ? AND ? GROUP BY session HAVING v > 0) x", [$from, $to]) ?? [];
        $visits = (int) ($r['visits'] ?? 0);
        return ['visits' => $visits, 'pages' => round((float) ($r['pages'] ?? 0), 1),
            'bounce' => $visits ? round((int) ($r['single'] ?? 0) / $visits * 100, 1) : 0, 'secs' => (int) round((float) ($r['secs'] ?? 0))];
    }

    /** The product addresses of the "Products: reach and clicks" list (most times shown first), for AllTop30. @return string[] */
    public static function topProductHandles(string $from, string $to, int $max = 30): array
    {
        self::ensure();
        return array_map(static fn($r) => (string) $r['item'], Database::all("SELECT item, SUM(imps) imps FROM analytics_items
            WHERE day BETWEEN ? AND ? AND kind = 'p' GROUP BY item ORDER BY imps DESC LIMIT " . max(1, min(100, $max)), [$from, $to]));
    }

    /** The dates of a report request (range or from + to), for the "put the top 30 first" button. @return array{0:string,1:string,2:string} */
    public static function rangeOf(array $in): array
    {
        return self::range($in);
    }

    /** The products: seen by, times shown, taps, tap rate, added to cart; with name and photo. */
    private static function products(string $from, string $to): array
    {
        $rows = Database::all("SELECT item, COUNT(DISTINCT CASE WHEN imps > 0 THEN visitor END) reach, SUM(imps) imps, SUM(clicks) clicks
            FROM analytics_items WHERE day BETWEEN ? AND ? AND kind = 'p' GROUP BY item ORDER BY imps DESC LIMIT 30", [$from, $to]);
        $atc = [];
        foreach (Database::all("SELECT button h, COUNT(*) n FROM analytics_events WHERE day BETWEEN ? AND ? AND event = 'atc' AND button <> '' GROUP BY button", [$from, $to]) as $r) {
            $atc[(string) $r['h']] = (int) $r['n'];
        }
        $info = [];
        if ($rows) {
            $hs = array_map(static fn($r) => (string) $r['item'], $rows);
            $in = implode(',', array_fill(0, count($hs), '?'));
            foreach (Database::all("SELECT p.id, p.handle, p.title, (SELECT COALESCE(NULLIF(pi.src_local, ''), pi.src_original) FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.position, pi.id LIMIT 1) img
                    FROM products p WHERE p.handle IN ($in)", $hs) as $p) {
                $info[strtolower((string) $p['handle'])] = $p;
            }
        }
        return array_map(static function ($r) use ($atc, $info) {
            $h = (string) $r['item'];
            $imps = (int) $r['imps'];
            $p = $info[$h] ?? null;
            return ['handle' => $h, 'id' => $p ? (int) $p['id'] : 0, 'title' => $p ? (string) $p['title'] : $h, 'img' => $p ? (string) ($p['img'] ?? '') : '',
                'reach' => (int) $r['reach'], 'imps' => $imps, 'clicks' => (int) $r['clicks'], 'ctr' => $imps ? round((int) $r['clicks'] / $imps * 100, 1) : 0, 'atc' => $atc[$h] ?? 0];
        }, $rows);
    }

    /** Banners, circles and other picture links: where they go, seen by, taps. */
    private static function banners(string $from, string $to): array
    {
        return array_map(static fn($r) => ['path' => (string) $r['item'], 'page' => (string) $r['pt'], 'reach' => (int) $r['reach'], 'imps' => (int) $r['imps'], 'clicks' => (int) $r['clicks'],
            'ctr' => (int) $r['imps'] ? round((int) $r['clicks'] / (int) $r['imps'] * 100, 1) : 0],
            Database::all("SELECT item, MIN(page_type) pt, COUNT(DISTINCT CASE WHEN imps > 0 THEN visitor END) reach, SUM(imps) imps, SUM(clicks) clicks
                FROM analytics_items WHERE day BETWEEN ? AND ? AND kind = 'b' GROUP BY item ORDER BY clicks DESC, imps DESC LIMIT 15", [$from, $to]));
    }

    /**
     * The Google speed score (Lighthouse, phone + computer) of home / collection / product, tested every day by
     * GitHub (.github/workflows/speed-check.yml) and saved in storage/speed/. Latest test + the phone score per day.
     */
    private static function labSpeed(): array
    {
        $dir = STORAGE_PATH . '/speed';
        $latest = is_file($dir . '/latest.json') ? json_decode((string) file_get_contents($dir . '/latest.json'), true) : null;
        $days = [];
        if (is_file($dir . '/history.jsonl')) {
            foreach (array_slice(file($dir . '/history.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -60) as $line) {
                $j = json_decode($line, true);
                if (!is_array($j) || empty($j['results'])) {
                    continue;
                }
                $d = substr((string) ($j['at'] ?? ''), 0, 10);
                $ph = array_values(array_filter($j['results'], static fn($r) => ($r['ff'] ?? '') === 'mobile'));
                $pc = array_values(array_filter($j['results'], static fn($r) => ($r['ff'] ?? '') === 'desktop'));
                $avg = static fn(array $x): ?int => $x ? (int) round(array_sum(array_column($x, 'score')) / count($x)) : null;
                $days[$d] = ['day' => $d, 'phone' => $avg($ph), 'computer' => $avg($pc)];
            }
        }
        return ['latest' => is_array($latest) ? $latest : null, 'days' => array_values(array_slice($days, -30))];
    }

    /** Broken links, failed payments, checkout problems, script errors, page speed and searches. */
    private static function issues(string $from, string $to): array
    {
        $a = [$from, $to];
        $w = 'day BETWEEN ? AND ?';
        // broken links: each address, how many times, and the page / website visitors came from
        $nf = [];
        foreach (Database::all("SELECT path, detail, COUNT(*) c, MAX(at) last FROM analytics_notes WHERE kind = 'nf' AND $w GROUP BY path, detail ORDER BY c DESC LIMIT 300", $a) as $r) {
            $p = (string) $r['path'];
            if (!isset($nf[$p])) {
                $nf[$p] = ['path' => $p, 'times' => 0, 'last' => '', 'from' => []];
            }
            $nf[$p]['times'] += (int) $r['c'];
            $nf[$p]['last'] = max($nf[$p]['last'], (string) $r['last']);
            if (count($nf[$p]['from']) < 3) {
                $nf[$p]['from'][] = ['from' => (string) $r['detail'], 'times' => (int) $r['c']];
            }
        }
        // status of each one today: fixed (a redirect sends visitors on), Shopify link (sent to Shopify), or still broken.
        // Robot / hacker scans are not customers: left out.
        $hasRedirects = (bool) Database::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'redirects'");
        foreach ($nf as $k => $b) {
            if (str_starts_with($b['path'], '/_t/')) {
                $nf[$k]['status'] = 'shopify';
                $nf[$k]['to'] = '';
                continue;
            }
            if (preg_match(self::NOT_PAGES, $b['path'])) {
                unset($nf[$k]);
                continue;
            }
            $red = $hasRedirects ? Database::one('SELECT to_path, code FROM redirects WHERE from_path = ? LIMIT 1', [$b['path']]) : null;
            $nf[$k]['status'] = $red ? 'fixed' : 'broken';
            $nf[$k]['to'] = $red ? (string) $red['to_path'] : '';
        }
        // still broken first, then most visits
        usort($nf, static fn($x, $y) => [($x['status'] === 'broken' ? 0 : 1), -$x['times']] <=> [($y['status'] === 'broken' ? 0 : 1), -$y['times']]);
        $pay = Database::one("SELECT COUNT(*) c, COALESCE(SUM(n1), 0) amt, SUM(extra = 'cod') cod FROM analytics_notes WHERE kind = 'payfail' AND $w", $a) ?? [];
        $speed = Database::one("SELECT COUNT(*) c, SUM(extra = 'fast') fast, SUM(extra = 'average') avg, SUM(extra = 'slow') slow, AVG(NULLIF(n1, 0)) lcp
            FROM analytics_notes WHERE kind = 'speed' AND $w", $a) ?? [];
        $int = static fn(array $rows, array $keys): array => array_map(static function ($r) use ($keys) {
            foreach ($keys as $k) {
                $r[$k] = (int) round((float) $r[$k]);
            }
            return $r;
        }, $rows);
        return [
            'broken' => array_slice($nf, 0, 40),
            'brokenOpen' => count(array_filter($nf, static fn($b) => $b['status'] === 'broken')),
            'brokenTotal' => (int) Database::value("SELECT COUNT(*) FROM analytics_notes WHERE kind = 'nf' AND $w", $a),
            'payFail' => ['count' => (int) ($pay['c'] ?? 0), 'amount' => (int) ($pay['amt'] ?? 0), 'cod' => (int) ($pay['cod'] ?? 0)],
            'payList' => $int(Database::all("SELECT at, extra method, n1 amount, page_type page FROM analytics_notes WHERE kind = 'payfail' AND $w ORDER BY id DESC LIMIT 15", $a), ['amount']),
            'ckErrors' => $int(Database::all("SELECT detail error, COUNT(*) times, MAX(at) last FROM analytics_notes WHERE kind = 'ckerr' AND $w GROUP BY detail ORDER BY times DESC LIMIT 15", $a), ['times']),
            'ckTotal' => (int) Database::value("SELECT COUNT(*) FROM analytics_notes WHERE kind = 'ckerr' AND $w", $a),
            'jsErrors' => $int(Database::all("SELECT detail error, path, MIN(extra) src, COUNT(*) times, COUNT(DISTINCT visitor) people, MAX(at) last FROM analytics_notes
                WHERE kind = 'jserr' AND " . self::JSERR_OURS . " AND $w GROUP BY detail, path ORDER BY times DESC LIMIT 20", $a), ['times', 'people']),
            'speed' => ['pages' => (int) ($speed['c'] ?? 0), 'fast' => (int) ($speed['fast'] ?? 0), 'average' => (int) ($speed['avg'] ?? 0), 'slow' => (int) ($speed['slow'] ?? 0),
                'lcp' => (int) round((float) ($speed['lcp'] ?? 0))],
            'speedPages' => $int(Database::all("SELECT path, MIN(page_type) page, COUNT(*) opens, AVG(NULLIF(n1, 0)) lcp, SUM(extra = 'slow') slow, SUM(extra = 'fast') fast
                FROM analytics_notes WHERE kind = 'speed' AND $w GROUP BY path ORDER BY SUM(extra = 'slow') DESC, AVG(NULLIF(n1, 0)) DESC LIMIT 20", $a), ['opens', 'lcp', 'slow', 'fast']),
            'searches' => $int(Database::all("SELECT detail term, COUNT(*) times, COUNT(DISTINCT visitor) people, MAX(n1) results FROM analytics_notes
                WHERE kind = 'search' AND $w GROUP BY detail ORDER BY times DESC LIMIT 25", $a), ['times', 'people', 'results']),
            'noResults' => $int(Database::all("SELECT detail term, COUNT(*) times, COUNT(DISTINCT visitor) people FROM analytics_notes
                WHERE kind = 'search' AND n1 = 0 AND $w GROUP BY detail ORDER BY times DESC LIMIT 25", $a), ['times', 'people']),
            'searchTotal' => (int) Database::value("SELECT COUNT(*) FROM analytics_notes WHERE kind = 'search' AND $w", $a),
        ];
    }

    private static function prevTotals(string $from, string $to): array
    {
        $len = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
        $pf = date('Y-m-d', strtotime($from . " -$len days"));
        $pt = date('Y-m-d', strtotime($from . ' -1 day'));
        $t = Database::one("SELECT COUNT(DISTINCT visitor) visitors, SUM(event = 'wa') wa FROM analytics_events WHERE day BETWEEN ? AND ?", [$pf, $pt]) ?? [];
        return ['visitors' => (int) ($t['visitors'] ?? 0), 'wa' => (int) ($t['wa'] ?? 0)] + self::reachTotals($pf, $pt) + ['funnel' => self::funnel($pf, $pt)];
    }

    /** @return array{0:string,1:string,2:string} */
    private static function range(array $in): array
    {
        $ok = static fn($s) => is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false;
        if ($ok($in['from'] ?? null) && $ok($in['to'] ?? null)) {
            $a = min($in['from'], $in['to']);
            $b = max($in['from'], $in['to']);
            return [$a, $b, $a . ' → ' . $b];
        }
        $today = date('Y-m-d');
        return match ((string) ($in['range'] ?? '7d')) {
            'today' => [$today, $today, 'Today'],
            'yesterday' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day')), 'Yesterday'],
            '30d' => [date('Y-m-d', strtotime('-29 days')), $today, 'Last 30 days'],
            '90d' => [date('Y-m-d', strtotime('-89 days')), $today, 'Last 90 days'],
            default => [date('Y-m-d', strtotime('-6 days')), $today, 'Last 7 days'],
        };
    }
}
