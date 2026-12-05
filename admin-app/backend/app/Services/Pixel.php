<?php
/**
 * Pixel: the Meta (Facebook) Pixel settings of the website.
 *
 * The owner types the Pixel ID in the admin (Marketing > Meta Pixel). The website then sends the standard Meta events from
 * every page (PageView, ViewContent, AddToCart, InitiateCheckout, AddPaymentInfo, Search, Purchase). Nothing secret is stored here: a Pixel ID is
 * public (it is visible in the page source of every website that uses it).
 *
 * Stored as one JSON text in site_settings (skey "pixel.config").
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class Pixel
{
    /** event key => name Meta shows */
    public const EVENTS = [
        'view_content'      => 'ViewContent',
        'add_to_cart'       => 'AddToCart',
        'initiate_checkout' => 'InitiateCheckout',
        'add_payment_info'  => 'AddPaymentInfo',
        'search'            => 'Search',
        'purchase'          => 'Purchase',
        'whatsapp_click'    => 'WhatsAppClick',
    ];

    private const KEY = 'pixel.config';

    /** @var array<string,mixed>|null */
    private static ?array $cfg = null;

    /** @return array{id:string,on:bool,events:array<string,bool>,idfmt:string,country:string,custom:string,version:string} */
    public static function get(): array
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }
        $saved = [];
        try {
            $raw = Database::value('SELECT svalue FROM site_settings WHERE skey = ?', [self::KEY]);
            $j = is_string($raw) ? json_decode($raw, true) : null;
            $saved = is_array($j) ? $j : [];
        } catch (\Throwable) {
            $saved = [];
        }
        $events = [];
        foreach (array_keys(self::EVENTS) as $k) {
            $events[$k] = !isset($saved['events'][$k]) || !empty($saved['events'][$k]);       // every event is on until switched off
        }
        $id = preg_replace('/\D/', '', (string) ($saved['id'] ?? '')) ?? '';
        $cfg = [
            'id'      => $id,
            'on'      => !empty($saved['on']) && $id !== '',
            'events'  => $events,
            'idfmt'   => in_array($saved['idfmt'] ?? '', ['simple', 'variant'], true) ? (string) $saved['idfmt'] : 'shopify',
            'country' => preg_match('/^[A-Z]{2}$/', (string) ($saved['country'] ?? '')) ? (string) $saved['country'] : 'IN',
            'custom'  => is_string($saved['custom'] ?? null) ? (string) $saved['custom'] : '',
        ];
        $cfg['version'] = substr(md5(json_encode($cfg) ?: ''), 0, 8);
        return self::$cfg = $cfg;
    }

    /** Is the pixel switched on and does it have an ID? */
    public static function active(): bool
    {
        return self::get()['on'];
    }

    /**
     * @param array<string,mixed> $in id, on, events{key:bool}, idfmt (shopify|variant|simple), country
     * @return array<string,mixed> the saved settings
     */
    public static function save(array $in): array
    {
        $id = preg_replace('/\s+/', '', (string) ($in['id'] ?? '')) ?? '';
        if ($id !== '' && !preg_match('/^\d{8,20}$/', $id)) {
            throw new ApiException('A Pixel ID is only numbers (usually 15 or 16 digits). Copy it from Meta Events Manager.', 422);
        }
        $on = !empty($in['on']);
        if ($on && $id === '') {
            throw new ApiException('Type the Pixel ID first, then switch it on.', 422);
        }
        $events = [];
        $had = self::get()['events'];                                         // events not sent keep their old setting
        foreach (array_keys(self::EVENTS) as $k) {
            $events[$k] = isset($in['events']) && is_array($in['events']) ? (!empty($in['events'][$k]) ? 1 : 0) : (!empty($had[$k]) ? 1 : 0);
        }
        $country = strtoupper(trim((string) ($in['country'] ?? 'IN')));
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            throw new ApiException('The country code is two letters, like IN.', 422);
        }
        // Own script / code (owner only): kept as typed. Plain JavaScript without <script> tags is wrapped for you.
        $custom = array_key_exists('custom', $in) ? trim((string) $in['custom']) : self::get()['custom'];
        if (strlen($custom) > 20000) {
            throw new ApiException('The script box is too long (20,000 characters at most).', 422);
        }
        if ($custom !== '' && !str_contains($custom, '<')) {
            $custom = "<script>\n" . $custom . "\n</script>";
        }
        $cfg = ['id' => $id, 'on' => $on ? 1 : 0, 'events' => $events, 'idfmt' => in_array($in['idfmt'] ?? '', ['simple', 'variant'], true) ? (string) $in['idfmt'] : 'shopify', 'country' => $country, 'custom' => $custom];
        Database::execute('INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', [self::KEY, json_encode($cfg)]);
        self::$cfg = null;
        return self::get();
    }

    /**
     * The product ID Meta should see for each variant (so the events match the product catalog).
     * "shopify": shopify_IN_<product id>_<variant id>. "variant": the variant number (= the catalog made by the Shopify
     * Facebook app and the website product list /tm-feed/facebook.csv). "simple": the product id.
     * Products and variants that came from Shopify keep their Shopify numbers; new ones use their own.
     * @param int[] $variantIds
     * @return array<string,string> variant id => content id
     */
    public static function contentIds(array $variantIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $variantIds), static fn($x) => $x > 0)));
        $ids = array_slice($ids, 0, 60);
        if (!$ids) {
            return [];
        }
        $cfg = self::get();
        $in = implode(',', $ids);                                         // integers only
        $out = [];
        foreach (Database::all("SELECT v.id AS vid, v.shopify_id AS vsid, p.id AS pid, p.shopify_id AS psid FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id IN ($in)") as $r) {
            $p = (string) ((int) $r['psid'] > 0 ? (int) $r['psid'] : (int) $r['pid']);
            $v = (string) ((int) $r['vsid'] > 0 ? (int) $r['vsid'] : (int) $r['vid']);
            // "variant": the plain variant number, the same id as the product list for the catalog (Theme/MetaFeed.php: tm<id> for new ones)
            $out[(string) (int) $r['vid']] = match ($cfg['idfmt']) {
                'shopify' => 'shopify_' . $cfg['country'] . '_' . $p . '_' . $v,
                'variant' => (int) $r['vsid'] > 0 ? (string) (int) $r['vsid'] : 'tm' . (int) $r['vid'],
                default => $p,
            };
        }
        return $out;
    }
}