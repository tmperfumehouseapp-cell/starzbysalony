<?php
/**
 * StoreFacts: the numbers and short texts used all over the website (oil %, boxes' prices, rating, care hours ...).
 * Templates read them as {{ facts.oil_percent }}. Some are filled automatically from our own data.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Cache;
use App\Core\Database;

final class StoreFacts
{
    /** Automatic facts: source name => [label, how to count] */
    public const SOURCES = [
        'products_active'  => 'Number of active products',
        'units_sold_total' => 'Total bottles sold (all products)',
        'collections_live' => 'Number of collections',
        'fragrances_full'  => 'Fragrances in the full collection (as the website shows)',
        'units_shop'       => 'Units sold (the number the website shows)',
        'fragrances_bundle' => 'Perfumes in the "Bundle" collection',
    ];

    private static bool $ready = false;

    /** Values that a new store starts with (copied from your current website, please check them). Fourth column = version they were added in. */
    private const STARTER = [
        ['oil_percent',        'Oil concentration',            'text',   '30%',               null],
        ['fragrance_count',    'Number of fragrances',         'number', null,                'products_active'],
        ['units_sold',         'Bottles sold (last 30 days)',  'number', null,                'units_sold_total'],
        ['google_rating',      'Google rating',                'text',   '4.6',               null],
        ['google_reviews',     'Google reviews',               'text',   '7,400+',            null],
        ['instagram_followers', 'Instagram followers',         'text',   '197K',              null],
        ['youtube_subscribers', 'YouTube subscribers',         'text',   '15.2K',             null],
        ['box_6x20',           '6 x 20 ml box price',          'money',  '2170',              null],
        ['box_4x50',           '4 x 50 ml box price',          'money',  '2350',              null],
        ['box_3x100',          '3 x 100 ml box price',         'money',  '3200',              null],
        ['starting_price',     'Starting price',               'money',  '499',               null],
        ['free_shipping_above', 'Free shipping above',         'money',  '999',               null],
        ['return_days',        'Return window (days)',         'number', '30',                null],
        ['care_phone',         'Customer care phone',          'text',   '1800 889 1071',       null],
        ['care_hours',         'Customer care hours',          'text',   '9 AM - 2 AM (Mon-Sat), 9 AM - 7 PM (Sun)', null],
        // ---- added with the website pages (version 2)
        ['whatsapp_number',    'WhatsApp number (with 91)',    'text',   '919316322236',      null, 2],
        ['single_20ml',        '20 ml single bottle price',    'money',  '499',               null, 2],
        ['single_50ml',        '50 ml single bottle price',    'money',  '1199',              null, 2],
        ['single_100ml',       '100 ml single bottle price',   'money',  '1810',              null, 2],
        ['box_20ml_count',     'Bottles in the 20 ml box',     'number', '6',                 null, 2],
        ['box_50ml_count',     'Bottles in the 50 ml box',     'number', '4',                 null, 2],
        ['box_100ml_count',    'Bottles in the 100 ml box',    'number', '3',                 null, 2],
        ['box_free_gift',      'Free gift with every box',     'text',   'extra 10ml free',   null, 2],
        ['price_100ml_start',  '100 ml starting price (3+)',   'money',  '799',               null, 2],
        ['brands_count',       'Brands recreated',             'text',   '92+',               null, 2],
        ['perfumes_goal',      'Fragrance goal for this year', 'text',   '700+',              null, 2],
        ['whatsapp_community', 'WhatsApp community members',   'text',   '90K+',              null, 2],
        ['whatsapp_channel',   'WhatsApp channel followers',   'text',   '14K+',              null, 2],
        ['return_pickup_fee',  'Return pickup fee',            'money',  '149',               null, 2],
        ['delivery_days',      'Delivery time (days)',         'text',   '7',                 null, 2],
        ['bottles_all_time',   'Bottles sold (all time)',      'text',   '15 lakh',          null, 2],
        ['site_title',         'Homepage title (browser tab)', 'text',   'TM Perfume House | Long Lasting Recreated Perfumes', null, 2],
        // ---- shower gel deals, shown on the shower gel collection pages (version 4)
        ['gel_deal_count',     'Shower gels in the gel deal',  'number', '3',                 null, 4],
        ['gel_deal_price',     'Shower gel deal price',        'money',  '999',               null, 4],
        ['gel_combo_price',    'Shower gel + perfume combo price', 'money', '2099',           null, 4],
    ];
    private const SEED_VERSION = 5;

    public static function ensureTable(): void
    {
        if (self::$ready) {
            return;
        }
        Database::execute("CREATE TABLE IF NOT EXISTS store_facts (
          skey VARCHAR(64) NOT NULL, label VARCHAR(150) NOT NULL, kind ENUM('text','number','money') NOT NULL DEFAULT 'text',
          value VARCHAR(500) NULL, source VARCHAR(40) NULL, position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
          updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (skey)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Starter facts are added once per version, so a fact you delete does not come back.
        $done = (int) Database::value("SELECT svalue FROM site_settings WHERE skey = 'facts.seeded'");
        if ($done < self::SEED_VERSION) {
            $i = (int) Database::value('SELECT COALESCE(MAX(position), 0) FROM store_facts');
            foreach (self::STARTER as $row) {
                if (($row[5] ?? 1) <= $done) {
                    continue;
                }
                Database::execute('INSERT IGNORE INTO store_facts (skey, label, kind, value, source, position) VALUES (?,?,?,?,?,?)', [$row[0], $row[1], $row[2], $row[3], $row[4], ++$i]);
            }
            Database::execute("UPDATE store_facts SET label = 'Bottles sold (last 30 days)' WHERE skey = 'units_sold' AND label = 'Bottles sold (all time)'");
            if ($done < 5) {     // version 5 (owner, 27 Nov 2026): the number of fragrances = the Bundle collection (470+)
                Database::execute("UPDATE store_facts SET source = 'fragrances_bundle' WHERE skey = 'fragrance_count' AND source IN ('fragrances_full', 'products_active')");
            }
            if ($done < 3) {     // version 3: the automatic numbers count the same way the website does
                Database::execute("UPDATE store_facts SET source = 'fragrances_full' WHERE skey = 'fragrance_count' AND source = 'products_active'");
                Database::execute("UPDATE store_facts SET source = 'units_shop' WHERE skey = 'units_sold' AND source = 'units_sold_total'");
            }
            Database::execute("INSERT INTO site_settings (skey, svalue) VALUES ('facts.seeded', ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)", [(string) self::SEED_VERSION]);
        }
        self::$ready = true;
    }

    /** @return array<int,array<string,mixed>> every fact with its current value */
    public static function rows(): array
    {
        self::ensureTable();
        $auto = [];
        $out = [];
        foreach (Database::all('SELECT skey, label, kind, value, source FROM store_facts ORDER BY position, skey') as $r) {
            $v = $r['value'];
            if ($r['source'] !== null) {
                $auto[$r['source']] ??= self::compute((string) $r['source']);
                $v = $auto[$r['source']];
            }
            $out[] = ['key' => $r['skey'], 'label' => $r['label'], 'kind' => $r['kind'], 'value' => $v, 'auto' => $r['source'] !== null, 'source' => $r['source']];
        }
        return $out;
    }

    /** key => typed value (numbers as numbers), ready for the templates. Cached. */
    public static function map(): array
    {
        return Cache::remember('facts', 300, static function (): array {
            $m = [];
            foreach (self::rows() as $r) {
                $v = $r['value'];
                if ($r['kind'] !== 'text' && $v !== null && $v !== '' && is_numeric($v)) {
                    $v = $v + 0;
                }
                $m[$r['key']] = $v ?? '';
            }
            return $m;
        });
    }

    /** The script tag every store page gets: the facts (filled into [data-fact]) and the WhatsApp number switching. */
    public static function tag(): string
    {
        try {
            $facts = [];
            foreach (self::map() as $k => $v) {
                $facts[$k] = is_int($v) || is_float($v) ? number_format((float) $v, 0, '.', ',') : (string) $v;
            }
            $json = json_encode(['facts' => $facts, 'wa' => self::waRotation()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        } catch (\Throwable $e) {
            app_log('facts tag: ' . $e->getMessage());
            return '';
        }
        return $json === false ? '' : '<script>window.TM_SITE=' . $json . ';</script>';
    }

    // ------------------------------------------------------------------ WhatsApp numbers (switch by the minute, like the Shopify site)

    /** What was set on the Shopify site: minutes 1-30 -> 919712359275, 31-41 -> 919909301875, the other minutes -> 919909360671. */
    private const WA_DEFAULT = [
        'on' => false,
        'replace' => ['919712359275', '918347768982'],
        'slots' => [['from' => 1, 'to' => 30, 'number' => '919712359275'], ['from' => 31, 'to' => 41, 'number' => '919909301875']],
        'other' => '919909360671',
    ];

    public static function waRotation(): array
    {
        $raw = (string) Database::value("SELECT svalue FROM site_settings WHERE skey = 'wa.rotation'");
        $d = $raw !== '' ? json_decode($raw, true) : null;
        return is_array($d) ? self::waClean($d, false) : self::WA_DEFAULT;
    }

    public static function waSave(array $in): array
    {
        $d = self::waClean($in, true);
        Database::execute("INSERT INTO site_settings (skey, svalue) VALUES ('wa.rotation', ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)", [json_encode($d)]);
        Cache::flush('pages');
        return $d;
    }

    private static function waClean(array $d, bool $strict): array
    {
        $num = static function (mixed $v): string {
            $n = preg_replace('/\D/', '', (string) $v) ?? '';
            if (strlen($n) === 10) {
                $n = '91' . $n;
            }
            return preg_match('/^\d{11,15}$/', $n) ? $n : '';
        };
        $bad = static function (string $why) use ($strict): void {
            if ($strict) {
                throw new \InvalidArgumentException($why);
            }
        };
        $replace = [];
        foreach ((array) ($d['replace'] ?? []) as $r) {
            $n = $num($r);
            if ($n !== '' && !in_array($n, $replace, true)) {
                $replace[] = $n;
            }
        }
        $slots = [];
        foreach (array_slice((array) ($d['slots'] ?? []), 0, 12) as $i => $sl) {
            if (!is_array($sl)) {
                continue;
            }
            $from = (int) ($sl['from'] ?? -1);
            $to = (int) ($sl['to'] ?? -1);
            $n = $num($sl['number'] ?? '');
            if ($n === '' && trim((string) ($sl['number'] ?? '')) === '') {
                continue;
            }
            // "to" smaller than "from" goes over the hour: 58 -> 00 = minutes 58, 59 and 0
            if ($n === '' || $from < 0 || $from > 59 || $to < 0 || $to > 59) {
                $bad('Time ' . ($i + 1) . ': minutes go from 0 to 59 and the number needs 10 digits.');
                continue;
            }
            $slots[] = ['from' => $from, 'to' => $to, 'number' => $n];
        }
        $other = $num($d['other'] ?? '');
        $on = !empty($d['on']);
        if ($strict && $on && (!$replace || ($other === '' && !$slots))) {
            throw new \InvalidArgumentException('Add the number written in your website links, and at least one number to switch to.');
        }
        return ['on' => $on, 'replace' => $replace, 'slots' => $slots, 'other' => $other];
    }

    public static function compute(string $source): string
    {
        return match ($source) {
            'products_active'  => (string) (int) Database::value("SELECT COUNT(*) FROM products WHERE status = 'active'"),
            'units_sold_total' => (string) (int) Database::value('SELECT COALESCE(SUM(units_sold), 0) FROM products'),
            'collections_live' => (string) (int) Database::value('SELECT COUNT(*) FROM collections'),
            'fragrances_full'  => (string) (int) (Database::value(
                "SELECT COUNT(*) FROM collection_products cp JOIN collections c ON c.id = cp.collection_id JOIN products p ON p.id = cp.product_id
                 WHERE c.handle = 'tmperfumehouse-full-collection' AND p.status = 'active'"
            ) ?: Database::value("SELECT COUNT(*) FROM products WHERE status = 'active'")),
            'fragrances_bundle' => (string) (int) (Database::value(
                "SELECT COUNT(DISTINCT cp.product_id) n FROM collections c JOIN collection_products cp ON cp.collection_id = c.id JOIN products p ON p.id = cp.product_id
                 WHERE (c.title LIKE '%bundle%' OR c.handle LIKE '%bundle%') AND p.status = 'active' GROUP BY c.id ORDER BY n DESC LIMIT 1"
            ) ?: self::compute('fragrances_full')),
            'units_shop'       => (string) (int) (\App\Theme\Data::shopMetafield('custom', 'total_units_sold')?->value ?? 0),
            default            => '',
        };
    }

    /** Check a value for its kind. Returns the text to store (null = empty). */
    public static function clean(string $kind, mixed $v, string $label): ?string
    {
        $s = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) ($v ?? '')) ?? '');
        if ($s === '') {
            return null;
        }
        if (mb_strlen($s) > 500) {
            throw new \InvalidArgumentException($label . ': too long (up to 500 characters).');
        }
        if ($kind === 'number' || $kind === 'money') {
            $n = str_replace([',', ' ', '₹'], '', $s);
            if (!preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', $n)) {
                throw new \InvalidArgumentException($label . ': enter a number (for example 2170).');
            }
            return $n;
        }
        return $s;
    }

    /** Key from a label: "Free shipping above" -> free_shipping_above */
    public static function keyFrom(string $label): string
    {
        $k = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_');
        if ($k === '' || ctype_digit($k[0])) {
            $k = 'fact_' . $k;
        }
        return substr($k, 0, 64);
    }
}