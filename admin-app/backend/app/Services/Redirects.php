<?php
/**
 * Redirects: old addresses -> the right new page (Marketing > SEO Center > Redirects, and the automatic fix).
 *
 *   all() / save() / delete()  the redirects table (from_path -> to_path, 301 or 302)
 *   suggest($path)             the best live page for a broken address: same product / collection by its words
 *                              (old Shopify handles like "...-inspired-perfume-tmperfumehouse-copy" match the live one),
 *                              else the closest collection, else the home page
 *   broken()                   the broken addresses visitors really opened (Analytics > Broken links) without a
 *                              redirect yet, each with its suggestion
 *   autoFix($apply)            saves the suggestions that are a confident match (or a safe fallback)
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class Redirects
{
    /** Words that do not tell products apart. */
    private const STOP = ['inspired', 'perfume', 'perfumes', 'parfum', 'tmperfumehouse', 'tmph', 'tm', 'perfumehouse', 'house', 'the', 'by', 'of', 'and', 'for',
        'copy', 'edp', 'edt', 'long', 'lasting', 'original', 'new', 'ml', 'attar', 'at', 'luxury', 'niche', 'hour', 'pure', 'oil', 'dg', 'lg', 'wh', 'html', 'collections', 'products', 'all'];

    /**
     * Words that say what KIND of product it is, or are in many names. A product is matched by its own name only,
     * so "red-tobacco-shower-gel" is not sent to another shower gel; these words still find the right collection.
     */
    private const KIND = ['shower', 'gel', 'gell', 'solid', 'beard', 'balm', 'car', 'fragrance', 'box', 'combo', 'set', 'gift', 'pour', 'homme', 'femme',
        'men', 'man', 'women', 'woman', 'him', 'her', 'intense', 'extreme', 'elixir', 'love', 'king', 'queen', 'oud', 'black', 'white', 'blue', 'red', 'gold',
        'rose', 'night', 'sport', 'chain', 'bracelet', 'oembed', 'build', 'your', 'own', 'picks', 'sample', 'tester', 'mini'];

    /** @return string[] meaningful words of an address or a name ($name = only the words that name the product) */
    public static function words(string $s, bool $name = false): array
    {
        $s = strtolower(rawurldecode($s));
        $out = [];
        foreach (preg_split('/[^a-z0-9]+/', $s) ?: [] as $w) {
            if ($w === '' || in_array($w, self::STOP, true) || ctype_digit($w) || strlen($w) < 2 || ($name && (in_array($w, self::KIND, true) || strlen($w) < 3))) {
                continue;
            }
            $out[$w] = true;
        }
        return array_keys($out);
    }

    /**
     * Best match among [path, name, rank, type, id] candidates.
     *   collections ($byName false): share of the broken address's words found in the collection's address + title.
     *   products ($byName true): STRICT. Only the product's own name counts (the part before " - " / " | ", without a
     *   short brand code in front like "Dr", "Guchhi", "Viktoria" when the old address does not have it).
     *   EVERY word of that name must be in the old address, and at least 60% of the old address's words must be
     *   in the name. Two different products that both fit = not sure = null (never a guess).
     */
    private static function best(array $want, array $cands, bool $byName = false): ?array
    {
        if (!$want) {
            return null;
        }
        $wantSet = array_flip($want);
        $best = null;
        $tie = false;
        foreach ($cands as $c) {
            if ($byName) {
                $name = preg_split('/\s+[-|–]\s+|\s*\|\s*/u', (string) $c[1])[0] ?? (string) $c[1];
                $nw = self::words($name, true);
                if (count($nw) >= 2 && !isset($wantSet[$nw[0]])) {
                    array_shift($nw);                                 // brand code in front ("Guchhi Esha & Flora")
                }
                if (!$nw) {
                    continue;
                }
                $hit = count(array_filter($nw, static fn($w) => isset($wantSet[$w])));
                if ($hit < count($nw) || $hit / count($want) < 0.6) {
                    continue;
                }
                $score = round($hit / count($want), 3);
            } else {
                $have = array_flip(self::words($c[0] . ' ' . $c[1]));
                // men's links never go to women's pages and the other way round
                $g = static function (array $set): string {
                    $f = isset($set['women']) || isset($set['woman']) || isset($set['her']) || isset($set['female']) || isset($set['ladies']);
                    $m = isset($set['men']) || isset($set['man']) || isset($set['him']) || isset($set['male']) || isset($set['gents']);
                    return $f && !$m ? 'f' : ($m && !$f ? 'm' : '');
                };
                $gw = $g($wantSet);
                $gc = $g($have);
                if ($gw !== '' && $gc !== '' && $gw !== $gc) {
                    continue;
                }
                // only words of 3+ letters can make a match ("sh-en" is not "j-en-paul")
                $hit = count(array_filter($want, static fn($w) => strlen($w) >= 3 && isset($have[$w])));
                if ($hit === 0) {
                    continue;
                }
                // closest first: share of the old address found, then how little else the collection has, then size
                $score = round($hit / count($want) + 0.001 * round(100 * $hit / max(1, count($have))), 5);
            }
            if ($best === null || $score > $best['score'] || ($score === $best['score'] && !$byName && $c[2] > $best['rank'])) {
                $tie = false;
                $best = ['to' => $c[0], 'name' => $c[1], 'score' => $score, 'rank' => $c[2], 'id' => (int) ($c[4] ?? 0)];
            } elseif ($byName && $score === $best['score'] && $c[0] !== $best['to']) {
                $tie = true;                                          // two products fit equally: not sure
            }
        }
        return $byName && $tie ? null : $best;
    }

    private static function products(): array
    {
        static $p = null;
        return $p ??= array_map(static fn($r) => ['/products/' . $r['handle'], (string) $r['title'], (int) $r['units_sold'], strtolower((string) $r['product_type']), (int) $r['id']],
            Database::all("SELECT id, handle, title, units_sold, product_type FROM products WHERE status = 'active'"));
    }

    /** What kind of product an address / name is: attar, solid perfume, shower gel, beard balm, car fragrance, chain, combo, or perfume. */
    private static function kindOf(string $s): string
    {
        return match (true) {
            (bool) preg_match('/shower-?gell?/', $s) => 'shower gel',
            (bool) preg_match('/beard/', $s) => 'beard balm',
            (bool) preg_match('/(^|-)car-(fragrance|perfume|freshener)/', $s) => 'car fragrance',
            (bool) preg_match('/solid/', $s) => 'solid perfume',
            (bool) preg_match('/(^|-)(at|attar|ittar)(-|$|\.)/', $s) => 'attar',
            (bool) preg_match('/(^|-)(chain|bracelet|necklace)(-|$)/', $s) => 'chain',
            (bool) preg_match('/build-your-own|combo|(^|-)box(-|$)/', $s) => 'combo',
            default => 'perfume',
        };
    }

    /** The variant of a product whose size is $ml ml (0 when there is none). */
    private static function sizeVariant(int $productId, int $ml): int
    {
        if ($productId <= 0) {
            return 0;
        }
        foreach (Database::all('SELECT id, title, option1, option2 FROM product_variants WHERE product_id = ? ORDER BY position, id', [$productId]) as $v) {
            if (preg_match('/(^|\D)' . $ml . '\s*ml\b/i', $v['title'] . ' ' . $v['option1'] . ' ' . $v['option2'])) {
                return (int) $v['id'];
            }
        }
        return 0;
    }

    private static function collections(): array
    {
        static $c = null;
        return $c ??= array_map(static fn($r) => ['/collections/' . $r['handle'], (string) $r['title'], (int) $r['products_count']],
            Database::all("SELECT handle, title, products_count FROM collections WHERE is_published = 1 AND products_count > 0 AND handle NOT REGEXP '-copy(-[0-9]+)?$'"));   // not the duplicate '-copy' collections
    }

    /** True when the address is a live product or a published collection (also the "-copy" ones). */
    private static function isLive(string $path): bool
    {
        if ($path === '/' || $path === '/collections/all' || preg_match('#^/(o/[a-z0-9]{6,20}|r/[A-Za-z0-9]{8}|pages/(about_us|help_desk))/?$#', $path)) {
            return true;                        // the home page, all perfumes, our short order / review links, our pages
        }
        if (preg_match('#^/(?:collections/[^/]+/)?products/([a-z0-9][a-z0-9_-]*)$#i', $path, $m)) {
            return (bool) Database::value("SELECT 1 FROM products WHERE handle = ? AND status = 'active' LIMIT 1", [strtolower($m[1])]);
        }
        if (preg_match('#^/collections/([a-z0-9][a-z0-9_-]*)$#i', $path, $m)) {
            return (bool) Database::value('SELECT 1 FROM collections WHERE handle = ? AND is_published = 1 LIMIT 1', [strtolower($m[1])]);
        }
        return false;
    }

    /**
     * The best live page for a broken address.
     * @return array{to:string,code:int,why:string,sure:bool}
     */
    public static function suggest(string $path): array
    {
        // the address pasted twice in an ad or post: "/collections/xhttps://tmperfumehouse.com/collections/x" -> the inner address
        if (preg_match('#https?://[^/]+(/[^\s]*)$#i', substr($path, 1), $dbl)) {
            $inner = '/' . ltrim(parse_url($dbl[1], PHP_URL_PATH) ?: '/', '/');
            if (self::isLive($inner)) {
                return ['to' => $inner, 'code' => 301, 'why' => 'address pasted twice: the same page', 'sure' => true];
            }
            return self::suggest($inner);
        }
        $path = '/' . ltrim(parse_url($path, PHP_URL_PATH) ?: '/', '/');
        // short addresses people type or other shops use
        if (preg_match('#^/(shop|store|offers?|sale|perfumes?|catalog(ue)?|products?|collections?)/?$#i', $path)) {
            return ['to' => '/collections/all', 'code' => 301, 'why' => 'shop / offers: all perfumes', 'sure' => true];
        }
        if (preg_match('#^/(about|about-us|aboutus|our-story|team|careers?|jobs?)(/.*)?$#i', $path)) {
            return ['to' => '/pages/about_us', 'code' => 301, 'why' => 'about us', 'sure' => true];
        }
        if (preg_match('#^/(refund|return|returns|cancellation|shipping|privacy|terms|disclaimer)(-[a-z-]+)?/?$#i', $path)) {
            return ['to' => '/pages/help_desk', 'code' => 301, 'why' => 'help / policy page', 'sure' => true];
        }
        if (preg_match('#^/customer_authentication(/|$)#i', $path)) {
            return ['to' => '/account', 'code' => 301, 'why' => 'old Shopify login: My account', 'sure' => true];
        }
        if (preg_match('#^/apps/#i', $path)) {
            return ['to' => '/collections/all', 'code' => 301, 'why' => 'old Shopify app page: all perfumes', 'sure' => true];
        }
        if (preg_match('#(^|/|-)(contact|contact-us|help|faq|faqs)(/|-|$)#i', $path)) {
            return ['to' => '/pages/help_desk', 'code' => 301, 'why' => 'help / contact page', 'sure' => true];
        }
        if (preg_match('#^/(blogs?|category/blog|news)(/|$)#i', $path)) {
            return ['to' => '/', 'code' => 302, 'why' => 'blog not moved yet: home (temporary, until the blog is back)', 'sure' => true];
        }
        if (preg_match('#^/(?:collections/[^/]+/)?products?/([^/]+)#i', $path, $m)) {
            // the same address with a copy number / ".oembed" / "-copy" left out: that product
            $base = strtolower((string) preg_replace('/(\.oembed|\.js(on)?)$|(-copy)+(-\d+)?$|-\d+$/i', '', rawurldecode($m[1])));
            foreach (self::products() as $p) {
                if ($p[0] === '/products/' . $base) {
                    return ['to' => $p[0], 'code' => 301, 'why' => 'same product: ' . $p[1], 'sure' => true];
                }
            }
            // the same KIND only: a perfume link goes to a perfume (never the attar / solid / shower gel of that scent),
            // an attar to an attar, a shower gel to a shower gel ...
            $kind = self::kindOf(strtolower(str_replace('_', '-', rawurldecode($m[1]))));
            $cands = array_values(array_filter(self::products(), static fn($p) => self::kindOf(strtolower(str_replace([' ', '_'], '-', $p[1] . ' ' . $p[0] . ' ' . $p[3]))) === $kind));
            $b = self::best(self::words($m[1], true), $cands, true);
            if ($b) {
                // "...-20-ml..." in the old address: open the page with that size picked
                $to = $b['to'];
                if (preg_match('/(?:^|-)(\d{1,3})-?ml(?:-|$)/', strtolower($m[1]), $ml)) {
                    $vid = self::sizeVariant($b['id'], (int) $ml[1]);
                    if ($vid > 0) {
                        $to .= '?variant=' . $vid;
                    }
                }
                return ['to' => $to, 'code' => 301, 'why' => 'same ' . $kind . ': ' . $b['name'] . ($to !== $b['to'] ? ' (' . $ml[1] . ' ml picked)' : ''), 'sure' => true];
            }
            $c = self::best(self::words($m[1]), self::collections());
            if ($c && $c['score'] >= 0.5) {
                return ['to' => $c['to'], 'code' => 301, 'why' => 'closest collection: ' . $c['name'], 'sure' => true];
            }
            return ['to' => '/collections/all', 'code' => 301, 'why' => 'product not sold any more: all perfumes', 'sure' => true];
        }
        if (preg_match('#^/collections/([^/]+)#i', $path, $m)) {
            $c = self::best(self::words($m[1]), self::collections());
            if ($c && $c['score'] >= 0.6) {
                return ['to' => $c['to'], 'code' => 301, 'why' => 'same collection: ' . $c['name'], 'sure' => true];
            }
            return ['to' => '/collections/all', 'code' => 301, 'why' => 'collection gone: all perfumes', 'sure' => true];
        }
        if (preg_match('#^/pages/([^/]+)#i', $path, $m)) {
            $w = self::words($m[1]);
            if (array_intersect($w, ['contact', 'help', 'faq', 'faqs', 'shipping', 'return', 'returns', 'refund', 'track', 'tracking', 'policy', 'privacy', 'terms'])) {
                return ['to' => '/pages/help_desk', 'code' => 301, 'why' => 'help / policy page', 'sure' => true];
            }
            if (array_intersect($w, ['about', 'story', 'us'])) {
                return ['to' => '/pages/about_us', 'code' => 301, 'why' => 'about us', 'sure' => true];
            }
            $c = self::best($w, self::collections());
            if ($c && $c['score'] >= 0.6) {
                return ['to' => $c['to'], 'code' => 301, 'why' => 'closest collection: ' . $c['name'], 'sure' => true];
            }
        }
        return ['to' => '/', 'code' => 302, 'why' => 'no matching page: home (temporary)', 'sure' => false];
    }

    /** Broken addresses visitors opened in the last $days days without a redirect yet, most visits first. */
    public static function broken(int $days = 30): array
    {
        $out = [];
        try {
            $rows = Database::all("SELECT path, COUNT(*) c, MAX(detail) came_from, MAX(at) last FROM analytics_notes WHERE kind = 'nf' AND day >= CURDATE() - INTERVAL ? DAY
                GROUP BY path ORDER BY c DESC LIMIT 300", [$days]);
        } catch (\Throwable) {
            return [];
        }
        foreach ($rows as $r) {
            $p = (string) $r['path'];
            if (preg_match(Analytics::NOT_PAGES, $p) || Database::value('SELECT 1 FROM redirects WHERE from_path = ? LIMIT 1', [$p])) {
                continue;                                               // robots / scans / our own checks / Shopify links, or fixed already
            }
            $out[] = ['from' => $p, 'visits' => (int) $r['c'], 'came_from' => (string) $r['came_from'], 'last' => (string) $r['last']] + self::suggest($p);
        }
        return $out;
    }

    /** @return array{done:array,skipped:array} saves the confident suggestions when $apply */
    public static function autoFix(bool $apply): array
    {
        $done = $skipped = [];
        foreach (self::broken(60) as $b) {
            if (!$b['sure']) {
                $skipped[] = $b;
                continue;
            }
            if ($apply) {
                self::save(['from' => $b['from'], 'to' => $b['to'], 'code' => $b['code']]);
            }
            $done[] = $b;
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    // ------------------------------------------------------------------ the table

    public static function all(string $q = ''): array
    {
        $q = trim($q);
        $rows = $q === ''
            ? Database::all('SELECT id, from_path, to_path, code FROM redirects ORDER BY id DESC LIMIT 500')
            : Database::all('SELECT id, from_path, to_path, code FROM redirects WHERE from_path LIKE ? OR to_path LIKE ? ORDER BY id DESC LIMIT 500', ['%' . $q . '%', '%' . $q . '%']);
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'from' => (string) $r['from_path'], 'to' => (string) $r['to_path'], 'code' => (int) $r['code']], $rows);
    }

    private static function clean(string $p, bool $isTarget): string
    {
        $p = trim($p);
        if (preg_match('#^https?://(www\.)?tmperfumehouse\.com(/.*)?$#i', $p, $m)) {
            $p = $m[2] ?? '/';
        }
        if ($p === '' || $p[0] !== '/' || str_starts_with($p, '//') || preg_match('/[\x00-\x1f\s]/', $p)) {
            throw new ApiException(($isTarget ? 'The new page' : 'The old address') . ' must start with / (for example /products/rasa-love or /collections/men).', 422);
        }
        if (!$isTarget) {
            $p = rawurldecode((string) (parse_url($p, PHP_URL_PATH) ?: '/'));
            if ($p !== '/' && str_ends_with($p, '/')) {
                $p = rtrim($p, '/');
            }
        }
        return mb_substr($p, 0, $isTarget ? 1000 : 500);
    }

    /** Params: from, to, code (301 permanent | 302 temporary) */
    public static function save(array $in): array
    {
        $from = self::clean((string) ($in['from'] ?? ''), false);
        $to = self::clean((string) ($in['to'] ?? ''), true);
        if ($from === '/' || strtok($to, '?') === $from) {
            throw new ApiException('The old address and the new page must be different (and the home page cannot be sent away).', 422);
        }
        $code = (int) ($in['code'] ?? 301) === 302 ? 302 : 301;
        Database::execute('INSERT INTO redirects (from_path, to_path, code) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE to_path = VALUES(to_path), code = VALUES(code)', [$from, $to, $code]);
        return ['from' => $from, 'to' => $to, 'code' => $code];
    }

    public static function delete(int $id): void
    {
        Database::execute('DELETE FROM redirects WHERE id = ?', [$id]);
    }
}
