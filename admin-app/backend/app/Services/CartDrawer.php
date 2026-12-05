<?php
/**
 * CartDrawer: the settings of your own cart drawer (Online Store > Cart Builder).
 *
 * One saved record (site_settings "cart.drawer") holds: on/off, a version number and the whole design + texts.
 * The website reads it once per change: the drawer script (/tm-cart/drawer?v=<version>) carries the settings inside it.
 * Everything coming from the admin is checked here: colors, numbers, texts and links are cleaned, nothing is trusted.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class CartDrawer
{
    private const KEY = 'cart.drawer';

    public const FONTS = [
        'theme'              => 'inherit',
        'Poppins'            => "'Poppins',sans-serif",
        'Montserrat'         => "'Montserrat',sans-serif",
        'Inter'              => "'Inter',sans-serif",
        'DM Sans'            => "'DM Sans',sans-serif",
        'Playfair Display'   => "'Playfair Display',serif",
        'Cormorant Garamond' => "'Cormorant Garamond',serif",
        'Lora'               => "'Lora',serif",
    ];

    private static ?array $row = null;

    // ------------------------------------------------------------------
    // Reading and writing the record
    // ------------------------------------------------------------------

    /** @return array{enabled:bool,version:int,config:array} */
    public static function load(): array
    {
        if (self::$row !== null) {
            return self::$row;
        }
        $raw = Database::value('SELECT svalue FROM site_settings WHERE skey = ?', [self::KEY]);
        $j = is_string($raw) ? json_decode($raw, true) : null;
        $j = is_array($j) ? $j : [];
        self::$row = [
            'enabled' => !empty($j['enabled']),
            'version' => max(1, (int) ($j['version'] ?? 1)),
            'config'  => self::clean(is_array($j['config'] ?? null) ? $j['config'] : [], false),
        ];
        if ($raw !== null && $raw !== false) {
            self::minimalOnce();
            self::brandOnce();
            self::shopLinkOnce();
        }
        return self::$row;
    }

    /**
     * Once (Nov 2026, owner's request): the cleaner cart. The order note box and the trust row
     * ("7-day delivery / COD available / 30-day returns") are switched off, the payment logos stay on.
     * Both can be switched on again in Online Store > Cart drawer.
     */
    private static function minimalOnce(): void
    {
        $flag = 'cart.drawer.minimal1';
        if (Database::value('SELECT 1 FROM site_settings WHERE skey = ?', [$flag])) {
            return;
        }
        Database::execute('INSERT IGNORE INTO site_settings (skey, svalue) VALUES (?, ?)', [$flag, date('Y-m-d H:i:s')]);
        $row = self::$row;
        $c = $row['config'];
        $c['items']['note'] = false;
        $c['bottom']['trust'] = [];
        $c['bottom']['pay_on'] = true;
        self::save($row['enabled'], $c);
    }

    /**
     * Once (Nov 2026, owner's request): the empty cart's "Continue shopping" button opens the full perfume collection
     * instead of /collections/all. Only when it still has that old default; a link the owner chose is kept.
     */
    private static function shopLinkOnce(): void
    {
        $flag = 'cart.drawer.shoplink1';
        if (Database::value('SELECT 1 FROM site_settings WHERE skey = ?', [$flag])) {
            return;
        }
        Database::execute('INSERT IGNORE INTO site_settings (skey, svalue) VALUES (?, ?)', [$flag, date('Y-m-d H:i:s')]);
        $row = self::$row;
        $c = $row['config'];
        if (in_array((string) ($c['empty']['link'] ?? ''), ['', '/collections/all'], true)) {
            $c['empty']['link'] = self::SHOP_LINK;
            self::save($row['enabled'], $c);
        }
    }

    /** All perfumes ("Full Fragrance Collection" in the footer). */
    private const SHOP_LINK = '/collections/tmperfumehouse-full-collection';

    /** The old grey/black colours (what every store started with). */
    private const OLD_LOOK = ['bg' => '#f3f4f8', 'card' => '#ffffff', 'text' => '#1a1a1a', 'muted' => '#6b7280', 'line' => '#e5e7eb',
        'head_bg' => '#ffffff', 'head_text' => '#111111', 'bar' => '#111111', 'bar_track' => '#e5e5e5', 'btn_bg' => '#000000',
        'btn_text' => '#ffffff', 'add_bg' => '#111111', 'add_text' => '#ffffff', 'chip_bg' => '#e6f7ee', 'chip_text' => '#157347'];

    /**
     * Once (Nov 2026, owner's request "make the cart more attractive"): stores still on the old grey/black colours get the
     * TM orange look, the same as the new checkout. Colours the owner changed himself are left alone. All can be changed
     * again in Online Store > Cart drawer.
     */
    private static function brandOnce(): void
    {
        $flag = 'cart.drawer.brand1';
        if (Database::value('SELECT 1 FROM site_settings WHERE skey = ?', [$flag])) {
            return;
        }
        Database::execute('INSERT IGNORE INTO site_settings (skey, svalue) VALUES (?, ?)', [$flag, date('Y-m-d H:i:s')]);
        $row = self::$row;
        $c = $row['config'];
        foreach (self::OLD_LOOK as $k => $v) {
            if (strtolower((string) ($c['design'][$k] ?? '')) !== $v) {
                return;
            }
        }
        $new = self::defaults()['design'];
        foreach (array_keys(self::OLD_LOOK) as $k) {
            $c['design'][$k] = $new[$k];
        }
        $c['design']['radius'] = $new['radius'];
        $c['design']['btn_radius'] = $new['btn_radius'];
        if (strtolower((string) $c['strip']['bg']) === '#22c55e') {
            $c['strip']['bg'] = '#2b2622';
            $c['strip']['color'] = '#ffe3cc';
        }
        self::save($row['enabled'], $c);
    }

    public static function enabled(): bool
    {
        try {
            return self::load()['enabled'];
        } catch (\Throwable) {
            return false;                       // the website never breaks because of the cart settings
        }
    }

    public static function save(bool $enabled, array $config): array
    {
        $cur = self::load();
        $row = ['enabled' => $enabled, 'version' => $cur['version'] + 1, 'config' => $config];
        Database::execute(
            'INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)',
            [self::KEY, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
        self::$row = null;
        return self::load();
    }

    // ------------------------------------------------------------------
    // Defaults
    // ------------------------------------------------------------------

    public static function defaults(): array
    {
        return [
            'header' => ['title' => 'Your Cart ({count} items)', 'title_one' => 'Your Cart (1 item)', 'title_empty' => 'Your Cart'],
            'strip' => ['on' => true, 'text' => 'Want a customized discount on your cart? WhatsApp us now!', 'link' => '', 'bg' => '#2b2622', 'color' => '#ffe3cc'],
            'progress' => [
                'on' => true, 'confetti' => true,
                'tiers' => [['amount' => 1499, 'label' => 'FREE delivery', 'icon' => 'truck',
                    'before' => 'Add {left} more for FREE delivery', 'after' => "Yay! You've unlocked FREE delivery"]],
            ],
            'items' => ['show_variant' => true, 'show_props' => true, 'image' => 72, 'qty_style' => 'pill', 'remove' => 'icon', 'note' => false, 'note_label' => 'Add a note to your order'],
            'upsell' => ['on' => true, 'source' => 'auto', 'collection' => '', 'product_ids' => [], 'title' => 'You may also like', 'add' => 'ADD', 'limit' => 8, 'quick_add' => true, 'meta' => true],
            'combo' => ['on' => true, 'push' => 'Add {missing} more {noun} and unlock {title}', 'button' => '+ Add {noun}', 'unlocked' => 'Combo unlocked! {title}',
                'ups_title' => 'Complete your combo', 'deals_on' => true, 'deals_title' => 'Combo offers', 'deals_sub' => 'Mix any perfumes, the price drops by itself'],
            'coupon' => ['on' => true, 'mode' => 'store', 'title' => 'Enter coupon code', 'placeholder' => 'Enter coupon code', 'apply' => 'Apply', 'applied' => 'Coupon {code} applied'],
            'offers' => ['on' => true, 'title' => 'View all offers', 'sub' => 'EMI', 'list' => [
                ['title' => 'Extra savings on prepaid orders', 'text' => 'Pay online at checkout and save more.', 'code' => ''],
            ]],
            'bottom' => [
                'total_label' => 'Estimated Total',
                'chips' => [
                    ['type' => 'free_shipping', 'text' => 'FREE shipping included', 'pct' => 0],
                    ['type' => 'custom', 'text' => 'Pay just 30% now, rest on delivery', 'pct' => 0],
                ],
                'checkout_text' => 'Buy Now', 'checkout_mode' => 'gokwik', 'checkout_url' => '/checkout',
                'pay_on' => true, 'pay_badges' => ['UPI', 'Cards', 'NetBanking'],
                'foot' => '',
                'saving_on' => true, 'saving' => 'You are saving {amount} on this order',
                'trust' => [],
            ],
            'empty' => ['text' => 'Your cart is empty', 'sub' => 'Add something you love and it will show up here.', 'button' => 'Continue shopping', 'link' => self::SHOP_LINK, 'show_products' => true, 'collection' => ''],
            'design' => [
                'width' => 'normal', 'position' => 'right', 'radius' => 16, 'btn_radius' => 14, 'font' => 'theme', 'overlay' => 50,
                'bg' => '#fff8f1', 'card' => '#ffffff', 'text' => '#2b2622', 'muted' => '#7a6e64', 'line' => '#f0e4d8',
                'head_bg' => '#ffffff', 'head_text' => '#2b2622',
                'bar' => '#ff7a2f', 'bar_track' => '#f3e6da',
                'btn_bg' => '#e8590c', 'btn_text' => '#ffffff',
                'add_bg' => '#ff7a2f', 'add_text' => '#ffffff',
                'chip_bg' => '#e5f7ec', 'chip_text' => '#0e8a4a',
            ],
            'custom_css' => '',
        ];
    }

    // ------------------------------------------------------------------
    // Checking what the admin sends
    // ------------------------------------------------------------------

    /** Full, safe config. $strict = true while saving (wrong input stops with a message); false when reading old data. */
    public static function clean(array $in, bool $strict = true): array
    {
        $d = self::defaults();
        $o = [];

        $text = static function (mixed $v, string $def, int $max, string $what) use ($strict): string {
            $v = trim(str_replace(['<', '>'], '', (string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) $v)));
            if (mb_strlen($v) > $max) {
                if ($strict) {
                    throw new ApiException($what . ' is too long (' . $max . ' characters at most).', 422);
                }
                $v = mb_substr($v, 0, $max);
            }
            return $v === '' ? $def : $v;
        };
        // a text that may be empty on purpose
        $opt = static function (mixed $v, int $max, string $what) use ($strict): string {
            $v = trim(str_replace(['<', '>'], '', (string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) $v)));
            if (mb_strlen($v) > $max) {
                if ($strict) {
                    throw new ApiException($what . ' is too long (' . $max . ' characters at most).', 422);
                }
                $v = mb_substr($v, 0, $max);
            }
            return $v;
        };
        $link = static function (mixed $v, string $def, string $what) use ($strict): string {
            $v = trim((string) $v);
            if ($v === '') {
                return $def;
            }
            if (preg_match('~^(/(?!/)[^\s<>"\']{0,300}|https://[^\s<>"\']{1,300}|tel:\+?[0-9]{5,15})$~i', $v)) {
                return $v;
            }
            if ($strict) {
                throw new ApiException($what . ' must start with / (a page of your site) or https://.', 422);
            }
            return $def;
        };
        $color = static function (mixed $v, string $def, string $what) use ($strict): string {
            $v = trim((string) $v);
            if (self::isColor($v)) {
                return strtolower($v);
            }
            if ($strict && $v !== '') {
                throw new ApiException('"' . $v . '" (' . $what . ') is not a color. Use a code like #22c55e.', 422);
            }
            return $def;
        };
        $bool = static fn(array $a, string $k, bool $def): bool => array_key_exists($k, $a) ? !empty($a[$k]) : $def;
        $pick = static fn(mixed $v, array $ok, mixed $def): mixed => in_array($v, $ok, true) ? $v : $def;
        $num = static fn(mixed $v, int $min, int $max, int $def): int => is_numeric($v) ? max($min, min($max, (int) round((float) $v))) : $def;

        // header
        $h = (array) ($in['header'] ?? []);
        $o['header'] = [
            'title'     => $text($h['title'] ?? '', $d['header']['title'], 60, 'The cart title'),
            'title_one' => $text($h['title_one'] ?? '', $d['header']['title_one'], 60, 'The cart title for one item'),
            'title_empty' => $text($h['title_empty'] ?? '', $d['header']['title_empty'], 60, 'The cart title when empty'),
        ];

        // strip
        $s = (array) ($in['strip'] ?? []);
        $o['strip'] = [
            'on'    => $bool($s, 'on', $d['strip']['on']),
            'text'  => $opt($s['text'] ?? $d['strip']['text'], 120, 'The top strip text'),
            'link'  => $link($s['link'] ?? '', '', 'The top strip link'),
            'bg'    => $color($s['bg'] ?? '', $d['strip']['bg'], 'strip background'),
            'color' => $color($s['color'] ?? '', $d['strip']['color'], 'strip text'),
        ];

        // progress bar: up to 3 steps, smallest amount first
        $p = (array) ($in['progress'] ?? []);
        $tiers = [];
        foreach (array_slice(array_values((array) ($p['tiers'] ?? $d['progress']['tiers'])), 0, 3) as $t) {
            if (!is_array($t)) {
                continue;
            }
            $amt = $num($t['amount'] ?? 0, 0, 1000000, 0);
            if ($amt <= 0) {
                if ($strict) {
                    throw new ApiException('Each progress step needs an amount above 0.', 422);
                }
                continue;
            }
            $tiers[] = [
                'amount' => $amt,
                'label'  => $text($t['label'] ?? '', 'Reward', 30, 'A step name'),
                'icon'   => $pick($t['icon'] ?? '', ['truck', 'gift', 'star', 'tag'], 'truck'),
                'before' => $text($t['before'] ?? '', 'Add {left} more to unlock ' . ($t['label'] ?? 'this reward'), 100, 'A step message'),
                'after'  => $text($t['after'] ?? '', 'Unlocked!', 100, 'A step message'),
            ];
        }
        usort($tiers, static fn($a, $b) => $a['amount'] <=> $b['amount']);
        $amts = array_column($tiers, 'amount');
        if ($strict && count($amts) !== count(array_unique($amts))) {
            throw new ApiException('Two progress steps have the same amount.', 422);
        }
        $o['progress'] = ['on' => $bool($p, 'on', true) && $tiers !== [], 'confetti' => $bool($p, 'confetti', true), 'tiers' => $tiers];
        if (!$tiers) {
            $o['progress']['tiers'] = $d['progress']['tiers'];
            $o['progress']['on'] = false;
        }

        // lines
        $i = (array) ($in['items'] ?? []);
        $o['items'] = [
            'show_variant' => $bool($i, 'show_variant', true),
            'show_props'   => $bool($i, 'show_props', true),
            'image'        => $num($i['image'] ?? 72, 48, 120, 72),
            'qty_style'    => $pick($i['qty_style'] ?? '', ['pill', 'box'], 'pill'),
            'remove'       => $pick($i['remove'] ?? '', ['icon', 'text'], 'icon'),
            'note'         => $bool($i, 'note', false),
            'note_label'   => $text($i['note_label'] ?? '', $d['items']['note_label'], 60, 'The note label'),
        ];

        // upsell
        $u = (array) ($in['upsell'] ?? []);
        $ids = [];
        foreach ((array) ($u['product_ids'] ?? []) as $pid) {
            if ((int) $pid > 0) {
                $ids[(int) $pid] = (int) $pid;
            }
            if (count($ids) >= 24) {
                break;
            }
        }
        $o['upsell'] = [
            'on'          => $bool($u, 'on', true),
            'source'      => $pick($u['source'] ?? '', ['auto', 'collection', 'products'], 'auto'),
            'collection'  => self::handle($u['collection'] ?? '', $strict),
            'product_ids' => array_values($ids),
            'title'       => $text($u['title'] ?? '', $d['upsell']['title'], 40, 'The upsell title'),
            'add'         => $text($u['add'] ?? '', $d['upsell']['add'], 20, 'The upsell button text'),
            'limit'       => $num($u['limit'] ?? 8, 1, 12, 8),
            'quick_add'   => $bool($u, 'quick_add', true),
            'meta'        => $bool($u, 'meta', true),
        ];

        // combo push (bundle deals from Discounts > Bundle deals)
        $m = (array) ($in['combo'] ?? []);
        $dm = $d['combo'];
        $o['combo'] = [
            'on'          => $bool($m, 'on', true),
            'push'        => $text($m['push'] ?? '', $dm['push'], 100, 'The combo message'),
            'button'      => $opt($m['button'] ?? $dm['button'], 30, 'The combo button'),
            'unlocked'    => $text($m['unlocked'] ?? '', $dm['unlocked'], 80, 'The combo unlocked text'),
            'ups_title'   => $text($m['ups_title'] ?? '', $dm['ups_title'], 40, 'The combo products title'),
            'deals_on'    => $bool($m, 'deals_on', true),
            'deals_title' => $text($m['deals_title'] ?? '', $dm['deals_title'], 40, 'The combo offers title'),
            'deals_sub'   => $opt($m['deals_sub'] ?? $dm['deals_sub'], 80, 'The combo offers text'),
        ];
        if ($strict && $o['upsell']['on']) {
            if ($o['upsell']['source'] === 'collection' && $o['upsell']['collection'] === '') {
                throw new ApiException('Upsell: choose the collection to show, or pick another source.', 422);
            }
            if ($o['upsell']['source'] === 'products' && !$o['upsell']['product_ids']) {
                throw new ApiException('Upsell: pick at least one product, or choose another source.', 422);
            }
        }

        // coupon
        $c = (array) ($in['coupon'] ?? []);
        $o['coupon'] = [
            'on'          => $bool($c, 'on', true),
            'mode'        => $pick($c['mode'] ?? '', ['store', 'checkout'], 'store'),
            'title'       => $text($c['title'] ?? '', $d['coupon']['title'], 40, 'The coupon title'),
            'placeholder' => $text($c['placeholder'] ?? '', $d['coupon']['placeholder'], 40, 'The coupon placeholder'),
            'apply'       => $text($c['apply'] ?? '', $d['coupon']['apply'], 20, 'The apply button text'),
            'applied'     => $text($c['applied'] ?? '', $d['coupon']['applied'], 60, 'The coupon applied text'),
        ];

        // offers (written by hand here; up to 12)
        $f = (array) ($in['offers'] ?? []);
        $list = [];
        foreach (array_slice(array_values((array) ($f['list'] ?? [])), 0, 12) as $x) {
            if (!is_array($x)) {
                continue;
            }
            $t = $opt($x['title'] ?? '', 60, 'An offer title');
            if ($t === '') {
                continue;
            }
            $code = strtoupper(trim((string) ($x['code'] ?? '')));
            if ($code !== '' && !preg_match('/^[A-Z0-9_-]{2,40}$/', $code)) {
                if ($strict) {
                    throw new ApiException('Offer code "' . $code . '": letters, numbers, - and _ only.', 422);
                }
                $code = '';
            }
            $list[] = ['title' => $t, 'text' => $opt($x['text'] ?? '', 140, 'An offer text'), 'code' => $code];
        }
        $o['offers'] = [
            'on'    => $bool($f, 'on', true) && $list !== [],
            'title' => $text($f['title'] ?? '', $d['offers']['title'], 40, 'The offers title'),
            'sub'   => $opt($f['sub'] ?? $d['offers']['sub'], 30, 'The offers sub text'),
            'list'  => $list,
        ];

        // bottom
        $b = (array) ($in['bottom'] ?? []);
        $chips = [];
        foreach (array_slice(array_values((array) ($b['chips'] ?? $d['bottom']['chips'])), 0, 3) as $x) {
            if (!is_array($x)) {
                continue;
            }
            $type = $pick($x['type'] ?? '', ['free_shipping', 'prepaid', 'custom'], 'custom');
            $t = $opt($x['text'] ?? '', 60, 'A chip text');
            if ($t === '') {
                continue;
            }
            $chips[] = ['type' => $type, 'text' => $t, 'pct' => $type === 'prepaid' ? $num($x['pct'] ?? 2, 1, 50, 2) : 0];
        }
        $badges = [];
        foreach (array_slice((array) ($b['pay_badges'] ?? $d['bottom']['pay_badges']), 0, 6) as $x) {
            $x = $opt($x, 14, 'A payment label');
            if ($x !== '') {
                $badges[] = $x;
            }
        }
        $o['bottom'] = [
            'total_label'   => $text($b['total_label'] ?? '', $d['bottom']['total_label'], 30, 'The total label'),
            'chips'         => $chips,
            'checkout_text' => $text($b['checkout_text'] ?? '', $d['bottom']['checkout_text'], 24, 'The checkout button text'),
            'checkout_mode' => $pick($b['checkout_mode'] ?? '', ['gokwik', 'link'], 'gokwik'),
            'checkout_url'  => $link($b['checkout_url'] ?? '', '/checkout', 'The checkout link'),
            'pay_on'        => $bool($b, 'pay_on', true) && $badges !== [],
            'pay_badges'    => $badges ?: $d['bottom']['pay_badges'],
            'foot'          => $opt($b['foot'] ?? '', 120, 'The small text under the button'),
            'saving_on'     => $bool($b, 'saving_on', true),
            'saving'        => $text($b['saving'] ?? '', $d['bottom']['saving'], 80, 'The saving text'),
            'trust'         => array_values(array_filter(array_map(static fn($x) => $opt($x, 30, 'A trust text'), array_slice((array) ($b['trust'] ?? $d['bottom']['trust']), 0, 4)), static fn($x) => $x !== '')),
        ];

        // empty cart
        $e = (array) ($in['empty'] ?? []);
        $o['empty'] = [
            'text'          => $text($e['text'] ?? '', $d['empty']['text'], 60, 'The empty cart title'),
            'sub'           => $opt($e['sub'] ?? $d['empty']['sub'], 120, 'The empty cart text'),
            'button'        => $text($e['button'] ?? '', $d['empty']['button'], 30, 'The empty cart button'),
            'link'          => $link($e['link'] ?? '', '/collections/all', 'The empty cart button link'),
            'show_products' => $bool($e, 'show_products', true),
            'collection'    => self::handle($e['collection'] ?? '', $strict),
        ];

        // design
        $g = (array) ($in['design'] ?? []);
        $dd = $d['design'];
        $o['design'] = [
            'width'      => $pick($g['width'] ?? '', ['slim', 'normal', 'wide'], 'normal'),
            'position'   => $pick($g['position'] ?? '', ['right', 'left'], 'right'),
            'radius'     => $num($g['radius'] ?? 12, 0, 28, 12),
            'btn_radius' => $num($g['btn_radius'] ?? 8, 0, 40, 8),
            'font'       => $pick($g['font'] ?? '', array_keys(self::FONTS), 'theme'),
            'overlay'    => $num($g['overlay'] ?? 50, 0, 90, 50),
        ];
        foreach (['bg', 'card', 'text', 'muted', 'line', 'head_bg', 'head_text', 'bar', 'bar_track', 'btn_bg', 'btn_text', 'add_bg', 'add_text', 'chip_bg', 'chip_text'] as $k) {
            $o['design'][$k] = $color($g[$k] ?? '', $dd[$k], $k);
        }

        $o['custom_css'] = self::cleanCss((string) ($in['custom_css'] ?? ''), $strict);
        return $o;
    }

    /** Your own CSS (advanced). It can only restyle the cart. Anything that could load or run other code is refused. */
    private static function cleanCss(string $css, bool $strict): string
    {
        $css = trim(str_replace("\r", '', $css));
        if ($css === '') {
            return '';
        }
        $bad = '~<|@import|@charset|javascript:|expression\s*\(|-moz-binding|behavior\s*:|url\s*\(\s*[\'"]?\s*(?!https://|/|data:image/(?:png|jpeg|webp|gif|svg\+xml))~i';
        if (mb_strlen($css) > 6000 || preg_match($bad, $css) || substr_count($css, '{') !== substr_count($css, '}')) {
            if ($strict) {
                throw new ApiException('The extra CSS is too long (6000 characters), has a { or } missing, or uses something not allowed (@import, javascript:, a link that is not https). Fix it and try again.', 422);
            }
            return '';
        }
        return $css;
    }

    private static function handle(mixed $v, bool $strict): string
    {
        $v = strtolower(trim((string) $v));
        if ($v !== '' && !preg_match('/^[a-z0-9][a-z0-9_-]{0,254}$/', $v)) {
            if ($strict) {
                throw new ApiException('Choose the collection from the list.', 422);
            }
            return '';
        }
        return $v;
    }

    private static function isColor(string $v): bool
    {
        return (bool) preg_match('/^(#[0-9a-f]{3,8}|transparent|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(0|1|0?\.\d+)\s*)?\))$/i', $v);
    }

    /** What the drawer script needs: the settings plus the font stack and the Google fonts link. */
    public static function forScript(array $config, int $version): array
    {
        $f = $config['design']['font'];
        // "Save x% on prepaid" chips follow the real prepaid discount (Settings > Order numbers & staff). 0 = chip is hidden.
        $pp = \App\Services\Orders::settings()['prepaid_pct'];
        foreach ($config['bottom']['chips'] as $i => $chip) {
            if (($chip['type'] ?? '') === 'prepaid') {
                $config['bottom']['chips'][$i]['pct'] = $pp;
            }
        }
        // the shipping rule of the checkout (Payments & checkout: shipping charge; Facts & numbers: free shipping above):
        // the "FREE delivery" step of the bar is always at that amount, and below it the drawer shows the shipping charge
        $cs = \App\Services\Checkout::settings();
        $ship = ['fee' => (int) $cs['ship_fee'], 'from' => (int) $cs['ship_from']];
        if ($ship['fee'] > 0 && $ship['from'] > 0) {
            $tiers = array_values(array_filter((array) ($config['progress']['tiers'] ?? []), static fn($t) => ($t['icon'] ?? '') !== 'truck'));
            $tiers[] = ['amount' => $ship['from'], 'label' => 'FREE delivery', 'icon' => 'truck',
                'before' => 'Add {left} more for FREE delivery', 'after' => "Yay! You've unlocked FREE delivery"];
            usort($tiers, static fn($a, $b) => (int) $a['amount'] <=> (int) $b['amount']);
            $config['progress']['tiers'] = $tiers;
            $config['progress']['on'] = true;
        }
        return $config + [
            'ship'     => $ship,
            'v'        => $version,
            'fontCss'  => self::FONTS[$f] ?? 'inherit',
            'fontUrl'  => $f !== 'theme' ? 'https://fonts.googleapis.com/css2?family=' . str_replace(' ', '+', $f) . ':wght@400;500;600;700&display=swap' : '',
        ];
    }
}