<?php
/**
 * Offers: the combo offer cards shown all over the website ("Any 6 x 20ml for Rs 1799", "4 x 50ml for Rs 2350" ...).
 * They come from Admin > Discounts > Bundle deals: every deal with "Show as an offer card on the website" (automatic,
 * fixed price, one bottle size). The offer name for WhatsApp and the offer under "Add to cart" are set on that page too.
 * Until a deal is marked, the old list (saved before, or the default numbers) is shown, so the website never loses its offers. The store pages get the list inside the page (window.TM_OFFERS) and
 * store/js/offers.js writes the numbers into every place that shows an offer (cards, strip, popups, gift box,
 * home rocket buttons, collection buttons, WhatsApp messages). Change a price once, the whole website follows.
 *
 * One offer: size (ml), count (bottles), price (Rs for the whole combo), normal (Rs per bottle without the offer,
 * optional, gives the struck-through price), on (shown or not). Prices are whole rupees.
 * These cards only SHOW offers (customers claim them on WhatsApp); cart prices come from Discounts > Bundle deals.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;

final class Offers
{
    private const KEY = 'offers.cards';
    private const MSG_KEY = 'offers.wa_msg';
    private const MSGS_KEY = 'offers.wa_msgs';      // one message per bottle size: {"20": "...", "50": "...", "100": "..."} (empty = the message above)
    /** The WhatsApp message of every offer button; {offer} {count} {size} {price} {each} are filled in for each offer. */
    public const DEFAULT_MSG = 'Hey TMPerfumehouse, I need the {offer}: {count} x {size}ml for ₹{price}';

    /** What the website showed before this page existed (same numbers as tmperfumehouse.com). */
    private const DEFAULT = [
        'title' => 'Diwali special offer',
        'featured' => 50,
        'items' => [
            ['size' => 20, 'count' => 6, 'price' => 1799, 'normal' => 499, 'on' => true],
            ['size' => 50, 'count' => 4, 'price' => 2350, 'normal' => 1199, 'on' => true],
            ['size' => 100, 'count' => 3, 'price' => 3200, 'normal' => 1810, 'on' => true],
        ],
    ];

    /** @return array{title:string,featured:int,items:list<array{size:int,count:int,price:int,normal:int,on:bool}>} */
    public static function get(): array
    {
        $raw = Orders::get(self::KEY, '');
        $d = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($d) || !isset($d['items']) || !is_array($d['items'])) {
            return self::DEFAULT;
        }
        return self::clean($d, false);
    }

    /** Checks and saves what the admin page sends. */
    public static function save(array $in): array
    {
        $d = self::clean($in, true);
        Orders::set(self::KEY, (string) json_encode($d, JSON_UNESCAPED_UNICODE));
        return $d;
    }

    /** Bundle deals page: the offer name used in WhatsApp messages + which offer shows under "Add to cart". */
    public static function settings(): array
    {
        $d = self::get();
        $items = [];
        try {
            $items = array_map(static fn(array $o): array => ['size' => $o['size'], 'count' => $o['count'], 'price' => $o['price'], 'each' => $o['each']], self::forPage()['items']);
        } catch (\Throwable $e) {
            app_log('offers settings items: ' . $e->getMessage());
        }
        return ['title' => $d['title'], 'featured' => $d['featured'], 'msg' => self::msg(), 'msgs' => (object) self::msgs(), 'default_msg' => self::DEFAULT_MSG, 'items' => $items];
    }

    /** @return array<string,string> size => its own WhatsApp message */
    public static function msgs(): array
    {
        $d = json_decode(Orders::get(self::MSGS_KEY, ''), true);
        $out = [];
        foreach (is_array($d) ? $d : [] as $size => $m) {
            if ((int) $size > 0 && is_string($m) && trim($m) !== '') {
                $out[(string) (int) $size] = $m;
            }
        }
        return $out;
    }

    public static function msg(): string
    {
        $m = Orders::get(self::MSG_KEY, '');
        return $m !== '' ? $m : self::DEFAULT_MSG;
    }

    public static function saveSettings(string $title, int $featured, ?string $msg = null, ?array $msgs = null): array
    {
        if ($msgs !== null) {
            $clean = [];
            foreach ($msgs as $size => $m) {
                $m = trim(str_replace(["\r\n", "\r"], "\n", (string) $m));
                if ((int) $size <= 0 || $m === '') {
                    continue;
                }
                if (mb_strlen($m) > 500) {
                    throw new ApiException('The ' . (int) $size . 'ml WhatsApp message can be up to 500 letters.', 422);
                }
                $clean[(string) (int) $size] = $m;
            }
            Orders::set(self::MSGS_KEY, (string) json_encode((object) $clean, JSON_UNESCAPED_UNICODE));
        }
        if ($msg !== null) {
            $msg = trim(str_replace(["\r\n", "\r"], "\n", $msg));
            if (mb_strlen($msg) > 500) {
                throw new ApiException('The WhatsApp message can be up to 500 letters.', 422);
            }
            if ($msg !== '' && (!str_contains($msg, '{count}') || !str_contains($msg, '{size}'))) {
                throw new ApiException('Keep {count} and {size} in the WhatsApp message, so each button says which combo (like 6 x 20ml).', 422);
            }
            Orders::set(self::MSG_KEY, $msg);
        }
        $d = self::get();
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        $d['title'] = $title !== '' ? mb_substr($title, 0, 60) : 'Special offer';
        $d['featured'] = max(0, $featured);
        Orders::set(self::KEY, (string) json_encode($d, JSON_UNESCAPED_UNICODE));
        return self::settings();
    }

    /** Offer cards from the bundle deals marked "show as offer card" (one per bottle size: the first one wins). */
    private static function fromDeals(): array
    {
        $items = [];
        foreach (Bundles::active() as $deal) {
            if (empty($deal['show_card'])) {
                continue;
            }
            $box = OfferPages::box($deal);
            if ($box === null) {
                continue;
            }
            $size = (int) $box['size'];
            if ($size < 1 || isset($items[$size])) {
                continue;
            }
            $was = (int) ($deal['compare_price'] ?? 0);
            if ($was <= $box['price']) {
                $was = $box['qty'] * OfferPages::usualPrice($box['size']);
            }
            $items[$size] = ['size' => $size, 'count' => $box['qty'], 'price' => $box['price'], 'each' => (int) round($box['price'] / $box['qty']),
                'was' => $was > $box['price'] ? $was : 0];
        }
        return array_values($items);
    }

    /** For the store pages: only the offers that are on, smallest bottle first, with the price per bottle and the "was" price. */
    public static function forPage(): array
    {
        $d = self::get();
        try {
            $deals = self::fromDeals();
        } catch (\Throwable $e) {
            app_log('offers from deals: ' . $e->getMessage());
            $deals = [];
        }
        if ($deals) {
            usort($deals, static fn($a, $b) => $a['size'] <=> $b['size']);
            $featured = in_array($d['featured'], array_column($deals, 'size'), true) ? $d['featured'] : $deals[0]['size'];
            return ['title' => self::plainTitle($d['title']), 'featured' => $featured, 'items' => $deals, 'msg' => self::msg(), 'msgs' => (object) self::matched(self::msgs(), $deals)];
        }
        $items = [];
        foreach ($d['items'] as $o) {
            if (!$o['on']) {
                continue;
            }
            $items[] = ['size' => $o['size'], 'count' => $o['count'], 'price' => $o['price'], 'each' => (int) round($o['price'] / $o['count']),
                'was' => $o['normal'] > 0 && $o['normal'] * $o['count'] > $o['price'] ? $o['normal'] * $o['count'] : 0];
        }
        usort($items, static fn($a, $b) => $a['size'] <=> $b['size']);
        $featured = $d['featured'];
        if (!in_array($featured, array_column($items, 'size'), true)) {
            $featured = $items[0]['size'] ?? 0;
        }
        return ['title' => self::plainTitle($d['title']), 'featured' => $featured, 'items' => $items, 'msg' => self::msg(), 'msgs' => (object) self::matched(self::msgs(), $items)];
    }

    /**
     * The offer name without box sizes or prices ("8 × 20ml Post-Diwali perfume combo for ₹1999/-" -> "Post-Diwali perfume
     * combo"): the name is shown above every offer and put inside messages, so an old number in it would show everywhere.
     */
    public static function plainTitle(string $t): string
    {
        $t = preg_replace('/\b\d+\s*[x×X]\s*\d+\s*ml\b/u', '', $t) ?? $t;
        $t = preg_replace('/\b(for|at|@)?\s*(₹|rs\.?|inr)\s*\d[\d,]*(\s*\/-)?/iu', '', $t) ?? $t;
        $t = preg_replace('/\bfor\s*\d[\d,]*\s*\/-/iu', '', $t) ?? $t;
        $t = trim(preg_replace('/\s+/u', ' ', $t) ?? $t, " \t-:·|,");
        return $t !== '' ? $t : 'Special offer';
    }

    /**
     * The WhatsApp message of each bottle size, always matching that size's deal: a box ("6 x 20ml", "8 × 20ml") or a price
     * ("₹1999", "for 2170/-") that differs from the deal is replaced with the deal's own numbers. So a message typed for an
     * old offer (or under the wrong size) can never send the customer an old price.
     * @param array<string,string> $msgs  size => message
     * @param list<array{size:int,count:int,price:int}> $deals
     */
    public static function matched(array $msgs, array $deals): array
    {
        $by = [];
        foreach ($deals as $o) {
            $by[(string) (int) $o['size']] = $o;
        }
        $out = [];
        foreach ($msgs as $size => $m) {
            $o = $by[(string) $size] ?? null;
            if ($o === null) {
                continue;                                   // no deal for this size: the common message is used
            }
            $box = (int) $o['count'] . ' × ' . (int) $o['size'] . 'ml';
            $m = preg_replace('/\b\d+\s*[x×X]\s*\d+\s*ml\b/u', $box, $m) ?? $m;
            $m = preg_replace('/(₹|rs\.?\s*|inr\s*)\d[\d,]*/iu', '₹' . (int) $o['price'], $m) ?? $m;
            $m = preg_replace('/\bfor\s+\d[\d,]*(\s*\/-)/iu', 'for ₹' . (int) $o['price'] . '$1', $m) ?? $m;
            $out[(string) $size] = $m;
        }
        return $out;
    }

    /** The script tag the server puts inside every store page. */
    public static function tag(): string
    {
        try {
            $json = json_encode(self::sale(self::forPage()), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        } catch (\Throwable $e) {
            app_log('offers: ' . $e->getMessage());
            return '';
        }
        return $json === false ? '' : '<script>window.TM_OFFERS=' . $json . ';</script>';
    }

    /**
     * While the sale words are on (Theme\\BfHero::words) the offer is named "Christmas perfume combo" on the website (owner,
     * 4 Dec 2026: the Christmas offer in place of Black Friday / Winter): the labels and every WhatsApp message that names the offer. The saved name
     * in Admin > Offer cards does not change, so the normal name is back by itself after the sale.
     */
    private static function sale(array $d): array
    {
        if (!\App\Theme\BfHero::words()) {
            return $d;
        }
        $old = (string) ($d['title'] ?? '');
        $new = 'Christmas perfume combo';
        $swap = static function ($m) use ($old, $new) {
            if (!is_string($m)) {
                return $m;
            }
            $m = $old !== '' ? str_ireplace($old, $new, $m) : $m;
            return (string) preg_replace('/\\b(black[- ]?friday|winter|post[- ]?diwali|diwali|navratri|dussehra)\\b/i', 'Christmas', $m);      // a message typed with another name
        };
        $d['title'] = $new;
        if (isset($d['msg'])) {
            $d['msg'] = $swap($d['msg']);
        }
        if (isset($d['msgs'])) {
            $d['msgs'] = (object) array_map($swap, (array) $d['msgs']);
        }
        return $d;
    }

    private static function clean(array $d, bool $strict): array
    {
        $bad = static function (string $why) use ($strict): void {
            if ($strict) {
                throw new ApiException($why, 422);
            }
        };
        $title = trim(preg_replace('/\s+/u', ' ', (string) ($d['title'] ?? '')) ?? '');
        if ($title === '') {
            $title = 'Special offer';
        }
        $title = mb_substr($title, 0, 60);
        $items = [];
        $seen = [];
        foreach (array_slice((array) ($d['items'] ?? []), 0, 12) as $i => $o) {
            if (!is_array($o)) {
                continue;
            }
            $size = (int) ($o['size'] ?? 0);
            $count = (int) ($o['count'] ?? 0);
            $price = (int) round((float) ($o['price'] ?? 0));
            $normal = (int) round((float) ($o['normal'] ?? 0));
            $n = 'Offer ' . ($i + 1) . ': ';
            if ($size < 1 || $size > 1000) {
                $bad($n . 'the bottle size must be 1 to 1000 ml.');
                continue;
            }
            if ($count < 2 || $count > 50) {
                $bad($n . 'the number of bottles must be 2 to 50.');
                continue;
            }
            if ($price < 1 || $price > 500000) {
                $bad($n . 'type the offer price in rupees.');
                continue;
            }
            if ($normal < 0 || $normal > 100000) {
                $bad($n . 'the normal price per bottle is not valid.');
                continue;
            }
            if (isset($seen[$size])) {
                $bad('There are two offers for ' . $size . 'ml. Keep one offer per bottle size.');
                continue;
            }
            $seen[$size] = true;
            $items[] = ['size' => $size, 'count' => $count, 'price' => $price, 'normal' => $normal, 'on' => !empty($o['on'])];
        }
        if ($strict && !$items) {
            throw new ApiException('Add at least one offer.', 422);
        }
        $featured = (int) ($d['featured'] ?? 0);
        return ['title' => $title, 'featured' => $featured, 'items' => $items];
    }
}
