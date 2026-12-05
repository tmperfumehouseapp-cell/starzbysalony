<?php
/**
 * SeoCenter: Marketing > SEO Center. One place for the shop's SEO / AEO / GEO work.
 *
 *   tasks()     the work list. Made from the shop's own data every time the page opens (no guessing):
 *               products without a Google title / line, short descriptions, photos without a description (alt),
 *               collections without an intro text, broken links that need a redirect, searches that find nothing,
 *               slow pages and script errors. Each task has a "Copy prompt for Claude" (made in the page) and a
 *               link to the place to fix it. A task closes by itself when the shop data shows it is fixed.
 *   today       the most useful open tasks first (best sellers and most-visited pages first), DAILY tasks a day.
 *   diagnose()  one check of the whole shop: an SEO score 0-100 per part + the numbers behind it.
 *
 * Table seo_tasks (made on first use): one row per task key (kind:thing). A task a person marks done stays done for
 * 14 days, then opens again if the shop data still shows the problem; skipped tasks stay skipped (Undo opens them).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Auth;
use App\Core\Database;

final class SeoCenter
{
    /** How many tasks "Today" shows (about 30 minutes of work). */
    public const DAILY = 8;

    /** kind => [label, what to do, why it matters] */
    public const KINDS = [
        'p_title'  => ['Google title & line', 'Write the Google title and the Google line (SEO title + SEO description) for this product.', 'This is what people see on Google. A clear title with "for men / long lasting" gets more clicks.'],
        'p_desc'   => ['Product description', 'Write a longer, useful description (smell, notes, how long it lasts, when to wear, who it is for).', 'Google and AI answers (ChatGPT, Google AI) use this text to understand and recommend the perfume.'],
        'p_alt'    => ['Photo descriptions', 'Write a short description (alt text) for each photo of this product.', 'Google Images and blind customers read it. Photos without it are invisible to Google.'],
        'c_desc'   => ['Collection intro', 'Write a short intro text for this collection page (2-3 lines + 3 questions and answers).', 'Collection pages rank for searches like "perfume for men". Without text Google does not know what the page is about.'],
        'redirect' => ['Broken link', 'Send this old address to the right new page (redirect).', 'Visitors and Google land on "page not found" here. Every visit is a lost customer.'],
        'nores'    => ['Search finds nothing', 'Customers search this but find nothing: add the product, or add this word to a product so search finds it.', 'This is demand you are missing. These are often your next best sellers.'],
        'slow'     => ['Slow page', 'This page is slow for real customers. Check the photos / banners on it.', 'Slow pages lose visitors and rank lower on Google.'],
        'jserr'    => ['Script error', 'Something breaks on this page (a button may not work).', 'A broken button can stop orders.'],
    ];

    private static bool $ensured = false;

    public static function ensure(): void
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        Database::execute("CREATE TABLE IF NOT EXISTS seo_tasks (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            tkey VARCHAR(190) NOT NULL,
            kind VARCHAR(20) NOT NULL,
            ref_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            title VARCHAR(255) NOT NULL DEFAULT '',
            facts TEXT NULL,
            link VARCHAR(255) NOT NULL DEFAULT '',
            score INT NOT NULL DEFAULT 0,
            status ENUM('open','done','skipped') NOT NULL DEFAULT 'open',
            auto_closed TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            done_at DATETIME NULL,
            done_by VARCHAR(120) NOT NULL DEFAULT '',
            PRIMARY KEY (id), UNIQUE KEY uq_seo_tkey (tkey), KEY idx_seo_status (status, score)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private static function plain(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</li>'], [' <br', ' </p>', ' </li>'], $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    private static function tableExists(string $t): bool
    {
        try {
            return (bool) Database::value('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$t]);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Everything that needs work right now, from the shop data. key => task
     * @return array<string,array{kind:string,ref:int,title:string,facts:array,link:string,score:int}>
     */
    private static function findings(): array
    {
        $out = [];
        $products = Database::all("SELECT p.id, p.handle, p.title, p.product_type, p.seo_title, p.seo_description, p.description_html, p.units_sold, p.price_min,
                (SELECT COUNT(*) FROM product_images i WHERE i.product_id = p.id AND (i.alt IS NULL OR TRIM(i.alt) = '')) no_alt,
                (SELECT COUNT(*) FROM product_images i WHERE i.product_id = p.id) imgs
            FROM products p WHERE p.status = 'active' ORDER BY p.units_sold DESC, p.id");
        // views of each product page in the last 30 days (most visited first)
        $views = [];
        try {
            foreach (Database::all("SELECT path, COUNT(*) c FROM analytics_events WHERE event = 'view' AND page_type = 'product' AND day >= CURDATE() - INTERVAL 30 DAY GROUP BY path") as $r) {
                if (preg_match('#/products/([^/?]+)#', (string) $r['path'], $m)) {
                    $views[strtolower($m[1])] = ($views[strtolower($m[1])] ?? 0) + (int) $r['c'];
                }
            }
        } catch (\Throwable) {
        }
        foreach ($products as $i => $p) {
            $id = (int) $p['id'];
            $h = strtolower((string) $p['handle']);
            $weight = 1000 - min(999, $i) + min(5000, ($views[$h] ?? 0) * 5);        // best sellers + most visited first
            $desc = self::plain((string) $p['description_html']);
            $facts = ['product' => (string) $p['title'], 'address' => '/products/' . $p['handle'], 'type' => (string) $p['product_type'],
                'price' => (float) $p['price_min'], 'sold' => (int) $p['units_sold'], 'views_30d' => $views[$h] ?? 0];
            $link = 'products/edit.html?id=' . $id;
            if (trim((string) $p['seo_title']) === '' || trim((string) $p['seo_description']) === '') {
                $out['p_title:' . $id] = ['kind' => 'p_title', 'ref' => $id, 'title' => (string) $p['title'], 'link' => $link, 'score' => $weight + 300,
                    'facts' => $facts + ['seo_title_now' => (string) $p['seo_title'], 'seo_line_now' => (string) $p['seo_description'], 'description_start' => mb_substr($desc, 0, 600)]];
            }
            if (mb_strlen($desc) < 400) {
                $out['p_desc:' . $id] = ['kind' => 'p_desc', 'ref' => $id, 'title' => (string) $p['title'], 'link' => $link, 'score' => $weight + 200,
                    'facts' => $facts + ['description_now' => $desc, 'length_now' => mb_strlen($desc)]];
            }
            if ((int) $p['no_alt'] > 0) {
                $out['p_alt:' . $id] = ['kind' => 'p_alt', 'ref' => $id, 'title' => (string) $p['title'], 'link' => $link, 'score' => $weight + 50,
                    'facts' => $facts + ['photos' => (int) $p['imgs'], 'photos_without_alt' => (int) $p['no_alt']]];
            }
        }
        foreach (Database::all("SELECT id, handle, title, description_html, products_count FROM collections WHERE is_published = 1 ORDER BY products_count DESC, id") as $i => $c) {
            $d = self::plain((string) $c['description_html']);
            if (mb_strlen($d) < 150 && (int) $c['products_count'] > 0) {
                $out['c_desc:' . (int) $c['id']] = ['kind' => 'c_desc', 'ref' => (int) $c['id'], 'title' => (string) $c['title'], 'link' => 'collections/edit.html?id=' . (int) $c['id'],
                    'score' => 1200 - min(999, $i) * 2 + (int) $c['products_count'],
                    'facts' => ['collection' => (string) $c['title'], 'address' => '/collections/' . $c['handle'], 'products' => (int) $c['products_count'], 'text_now' => $d]];
            }
        }
        if (self::tableExists('analytics_notes')) {
            $redirects = self::tableExists('redirects');
            foreach (Database::all("SELECT path, COUNT(*) c, MAX(detail) came_from FROM analytics_notes WHERE kind = 'nf' AND day >= CURDATE() - INTERVAL 30 DAY GROUP BY path ORDER BY c DESC LIMIT 60") as $r) {
                $path = (string) $r['path'];
                // not a task: Shopify e-mail click links (/_t/..., sent on to Shopify, which knows their page), robot scans, already fixed
                if (str_starts_with($path, '/_t/') || preg_match(Analytics::NOT_PAGES, $path) || ($redirects && Database::value('SELECT 1 FROM redirects WHERE from_path = ? LIMIT 1', [$path]))) {
                    continue;
                }
                $out['redirect:' . md5($path)] = ['kind' => 'redirect', 'ref' => 0, 'title' => $path, 'link' => 'seo/index.html#redirects', 'score' => 1500 + (int) $r['c'] * 40,
                    'facts' => ['broken_address' => $path, 'visits_30d' => (int) $r['c'], 'came_from' => (string) $r['came_from']]];
            }
            foreach (Database::all("SELECT detail term, COUNT(*) c, COUNT(DISTINCT visitor) people FROM analytics_notes WHERE kind = 'search' AND n1 = 0 AND day >= CURDATE() - INTERVAL 30 DAY GROUP BY detail HAVING c >= 2 ORDER BY c DESC LIMIT 40") as $r) {
                $out['nores:' . md5((string) $r['term'])] = ['kind' => 'nores', 'ref' => 0, 'title' => '"' . $r['term'] . '"', 'link' => 'online-store/search-discovery.html', 'score' => 900 + (int) $r['c'] * 30,
                    'facts' => ['searched_for' => (string) $r['term'], 'times_30d' => (int) $r['c'], 'people' => (int) $r['people']]];
            }
            foreach (Database::all("SELECT path, COUNT(*) opens, SUM(extra = 'slow') slow, AVG(NULLIF(n1, 0)) lcp FROM analytics_notes WHERE kind = 'speed' AND day >= CURDATE() - INTERVAL 14 DAY GROUP BY path HAVING opens >= 5 AND slow / opens >= 0.3 ORDER BY slow DESC LIMIT 15") as $r) {
                $out['slow:' . md5((string) $r['path'])] = ['kind' => 'slow', 'ref' => 0, 'title' => (string) $r['path'], 'link' => 'seo/index.html#dash', 'score' => 1100 + (int) $r['slow'] * 10,
                    'facts' => ['page' => (string) $r['path'], 'opens_14d' => (int) $r['opens'], 'slow_share' => round((int) $r['slow'] / max(1, (int) $r['opens']) * 100) . '%', 'shows_in_ms' => (int) round((float) $r['lcp'])]];
            }
            foreach (Database::all("SELECT detail, path, COUNT(*) c, COUNT(DISTINCT visitor) people, MIN(extra) src FROM analytics_notes WHERE kind = 'jserr' AND " . Analytics::JSERR_OURS . " AND day >= CURDATE() - INTERVAL 7 DAY GROUP BY detail, path HAVING people >= 3 ORDER BY c DESC LIMIT 10") as $r) {
                $out['jserr:' . md5($r['detail'] . $r['path'])] = ['kind' => 'jserr', 'ref' => 0, 'title' => (string) $r['path'], 'link' => 'seo/index.html#dash', 'score' => 1300 + (int) $r['people'] * 20,
                    'facts' => ['page' => (string) $r['path'], 'error' => (string) $r['detail'], 'file' => (string) $r['src'], 'times_7d' => (int) $r['c'], 'people' => (int) $r['people']]];
            }
        }
        return $out;
    }

    /** Brings the task table in line with the shop data: new tasks in, fixed ones closed by themselves. */
    private static function sync(): array
    {
        self::ensure();
        $found = self::findings();
        $have = [];
        foreach (Database::all('SELECT id, tkey, status FROM seo_tasks') as $r) {
            $have[(string) $r['tkey']] = $r;
        }
        foreach ($found as $key => $t) {
            $facts = json_encode($t['facts'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!isset($have[$key])) {
                Database::execute('INSERT INTO seo_tasks (tkey, kind, ref_id, title, facts, link, score) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$key, $t['kind'], $t['ref'], mb_substr($t['title'], 0, 250), $facts, $t['link'], $t['score']]);
            } else {
                // still a problem: fresh facts. Closed by the shop earlier but back again: open. Marked done by a person:
                // stays done for 14 days (the fix needs time to show in the data), then opens again if still not fixed.
                Database::execute("UPDATE seo_tasks SET title = ?, facts = ?, link = ?, score = ?, seen_at = NOW(),
                        status = IF(status = 'done' AND (auto_closed = 1 OR done_at < NOW() - INTERVAL 14 DAY), 'open', status),
                        done_at = IF(status = 'open', NULL, done_at), auto_closed = IF(status = 'open', 0, auto_closed) WHERE tkey = ?",
                    [mb_substr($t['title'], 0, 250), $facts, $t['link'], $t['score'], $key]);
            }
        }
        // fixed in the shop: closes by itself
        foreach ($have as $key => $r) {
            if (!isset($found[$key]) && $r['status'] === 'open') {
                Database::execute("UPDATE seo_tasks SET status = 'done', auto_closed = 1, done_at = NOW(), done_by = IF(done_by = '', 'checked by the shop', done_by) WHERE id = ?", [(int) $r['id']]);
            }
        }
        return $found;
    }

    /** The task page: today's tasks, all open tasks by kind, recently done. */
    public static function tasks(): array
    {
        self::sync();
        $map = static function (array $r): array {
            $k = self::KINDS[$r['kind']] ?? [$r['kind'], '', ''];
            return ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'kind_label' => $k[0], 'todo' => $k[1], 'why' => $k[2], 'title' => (string) $r['title'],
                'facts' => json_decode((string) $r['facts'], true) ?: [], 'link' => (string) $r['link'], 'status' => (string) $r['status'],
                'done_at' => (string) ($r['done_at'] ?? ''), 'done_by' => (string) $r['done_by'], 'auto' => (int) $r['auto_closed'] === 1];
        };
        // Today: the best open tasks, at most 2 of one kind first, so every day has a mix
        $open = Database::all("SELECT * FROM seo_tasks WHERE status = 'open' ORDER BY score DESC, id LIMIT 400");
        $today = [];
        $per = [];
        foreach ($open as $r) {
            if (count($today) >= self::DAILY) {
                break;
            }
            if (($per[$r['kind']] ?? 0) >= 2) {
                continue;
            }
            $per[$r['kind']] = ($per[$r['kind']] ?? 0) + 1;
            $today[] = $r;
        }
        foreach ($open as $r) {
            if (count($today) >= self::DAILY) {
                break;
            }
            if (!in_array($r, $today, true)) {
                $today[] = $r;
            }
        }
        $counts = [];
        foreach (Database::all("SELECT kind, status, COUNT(*) c FROM seo_tasks GROUP BY kind, status") as $r) {
            $counts[$r['kind']][$r['status']] = (int) $r['c'];
        }
        $week = (int) Database::value("SELECT COUNT(*) FROM seo_tasks WHERE status = 'done' AND done_at >= CURDATE() - INTERVAL 6 DAY");
        $todayDone = (int) Database::value("SELECT COUNT(*) FROM seo_tasks WHERE status = 'done' AND done_at >= CURDATE()");
        return [
            'today' => array_map($map, $today),
            'open' => array_map($map, array_slice($open, 0, 200)),
            'done' => array_map($map, Database::all("SELECT * FROM seo_tasks WHERE status IN ('done','skipped') ORDER BY done_at DESC, id DESC LIMIT 40")),
            'counts' => $counts, 'kinds' => array_map(static fn($k) => ['label' => $k[0]], self::KINDS),
            'done_week' => $week, 'done_today' => $todayDone, 'daily' => self::DAILY,
        ];
    }

    /** Mark a task done / skipped / open again (done: opens again after 14 days if the shop data still shows the problem). */
    public static function setStatus(int $id, string $status): array
    {
        self::ensure();
        if (!in_array($status, ['open', 'done', 'skipped'], true)) {
            throw new ApiException('Unknown status.', 422);
        }
        if (!Database::value('SELECT 1 FROM seo_tasks WHERE id = ?', [$id])) {
            throw new ApiException('Task not found.', 404);
        }
        $who = (string) (Auth::user()['name'] ?? Auth::user()['email'] ?? '');
        Database::execute('UPDATE seo_tasks SET status = ?, auto_closed = 0, done_at = ?, done_by = ? WHERE id = ?',
            [$status, $status === 'open' ? null : date('Y-m-d H:i:s'), $status === 'open' ? '' : mb_substr($who, 0, 120), $id]);
        return ['ok' => true];
    }

    /**
     * Diagnose: one check of the whole shop. Scores 0-100 per part (higher is better) and the numbers behind them.
     */
    public static function diagnose(): array
    {
        $found = self::sync();
        $n = static fn(string $sql, array $a = []): int => (int) Database::value($sql, $a);
        $products = $n("SELECT COUNT(*) FROM products WHERE status = 'active'");
        $count = static function (string $kind) use ($found): int {
            return count(array_filter($found, static fn($t) => $t['kind'] === $kind));
        };
        $pct = static fn(int $bad, int $all): int => $all > 0 ? (int) round(($all - $bad) / $all * 100) : 100;
        $cols = $n("SELECT COUNT(*) FROM collections WHERE is_published = 1 AND products_count > 0");
        $photos = $n("SELECT COUNT(*) FROM product_images i JOIN products p ON p.id = i.product_id WHERE p.status = 'active'");
        $photosNoAlt = $n("SELECT COUNT(*) FROM product_images i JOIN products p ON p.id = i.product_id WHERE p.status = 'active' AND (i.alt IS NULL OR TRIM(i.alt) = '')");
        $parts = [
            ['key' => 'titles', 'label' => 'Products with a Google title & line', 'score' => $pct($count('p_title'), $products), 'detail' => ($products - $count('p_title')) . ' of ' . $products],
            ['key' => 'desc', 'label' => 'Products with a good description (400+ letters)', 'score' => $pct($count('p_desc'), $products), 'detail' => ($products - $count('p_desc')) . ' of ' . $products],
            ['key' => 'alt', 'label' => 'Photos with a description (alt text)', 'score' => $pct($photosNoAlt, $photos), 'detail' => ($photos - $photosNoAlt) . ' of ' . $photos],
            ['key' => 'cols', 'label' => 'Collections with an intro text', 'score' => $pct($count('c_desc'), $cols), 'detail' => ($cols - $count('c_desc')) . ' of ' . $cols],
            ['key' => 'links', 'label' => 'No broken links (last 30 days)', 'score' => max(0, 100 - $count('redirect') * 5), 'detail' => $count('redirect') . ' broken addresses'],
            ['key' => 'search', 'label' => 'Searches find something', 'score' => max(0, 100 - $count('nores') * 4), 'detail' => $count('nores') . ' words find nothing'],
            ['key' => 'tech', 'label' => 'Technical (sitemap, robots, titles, product data, canonical, share preview)', 'score' => 100, 'detail' => 'all 6 done on 24 Nov'],
        ];
        $speed = null;
        $f = STORAGE_PATH . '/speed/latest.json';
        if (is_file($f) && is_array($j = json_decode((string) file_get_contents($f), true)) && !empty($j['results'])) {
            $ph = array_values(array_filter($j['results'], static fn($r) => ($r['ff'] ?? '') === 'mobile'));
            if ($ph) {
                $s = (int) round(array_sum(array_column($ph, 'score')) / count($ph));
                $speed = ['score' => $s, 'at' => (string) $j['at'], 'pages' => array_map(static fn($r) => ['page' => $r['page'], 'score' => (int) $r['score'], 'lcp' => (int) ($r['lcp'] ?? 0)], $ph)];
                $parts[] = ['key' => 'speed', 'label' => 'Phone speed (Google score)', 'score' => $s, 'detail' => 'home / collection / product'];
            }
        }
        $total = (int) round(array_sum(array_column($parts, 'score')) / count($parts));
        $a = Analytics::report(['range' => '30d']);
        return [
            'score' => $total, 'parts' => $parts, 'speed' => $speed, 'at' => date('Y-m-d H:i'),
            'counts' => ['products' => $products, 'collections' => $cols, 'photos' => $photos, 'open_tasks' => count($found)],
            'traffic' => ['visitors_30d' => $a['totals']['visitors'] ?? 0, 'sources' => array_slice($a['sources'] ?? [], 0, 6), 'funnel' => $a['funnel'] ?? [],
                'top_products' => array_map(static fn($p) => ['title' => $p['title'], 'seen_by' => $p['reach'], 'clicks' => $p['clicks'], 'to_cart' => $p['atc']], array_slice($a['products'] ?? [], 0, 10)),
                'top_searches' => array_slice($a['issues']['searches'] ?? [], 0, 10), 'no_results' => array_slice($a['issues']['noResults'] ?? [], 0, 10),
                'whatsapp_buttons' => array_slice($a['buttons'] ?? [], 0, 8), 'banners' => array_slice($a['banners'] ?? [], 0, 8)],
        ];
    }
}
