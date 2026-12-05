<?php
/**
 * GoogleAnalytics: the Google Analytics 4 settings of the website.
 *
 * The owner types the Measurement ID (G-XXXXXXXXXX) in the admin (Marketing > Google Analytics). The website then sends
 * visits, speed, product views, add to cart, checkout, purchases, searches, WhatsApp taps, banner clicks, errors,
 * failed payments and broken links (see Theme/ga.js). A Measurement ID is public (it is in the page source of every
 * website that uses it), so nothing secret is stored here.
 *
 * Google tag ID (GT-XXXXXXX, optional): when the stream belongs to a combined "Google tag" (made for example by the
 * Shopify Google & YouTube app), Google only serves the script for the GT- ID and answers 404 for the G- ID. The
 * website then loads gtm.js with the GT- ID, like Google's own snippet (the container forwards to the G- stream).
 * Saving checks with Google that the ID really has a script, so a wrong ID cannot silently stop all tracking.
 *
 * Stored as one JSON text in site_settings (skey "ga.config"). Until the owner saves the page, the shop's own ID is used.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class GoogleAnalytics
{
    /** The shop's GA4 property (given by the owner, Nov 2026). Used until something else is saved in the admin. */
    public const DEFAULT_ID = 'G-JDL89QGFN5';

    private const KEY = 'ga.config';

    /** @var array{id:string,tag:string,on:bool,version:string}|null */
    private static ?array $cfg = null;

    /** @return array{id:string,tag:string,on:bool,version:string} */
    public static function get(): array
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }
        $saved = null;
        try {
            $raw = Database::value('SELECT svalue FROM site_settings WHERE skey = ?', [self::KEY]);
            $j = is_string($raw) ? json_decode($raw, true) : null;
            $saved = is_array($j) ? $j : null;
        } catch (\Throwable) {
            $saved = null;
        }
        $id = $saved === null ? self::DEFAULT_ID : strtoupper((string) ($saved['id'] ?? ''));
        if (!self::valid($id)) {
            $id = '';
        }
        $tag = strtoupper((string) ($saved['tag'] ?? ''));
        if (!self::validTag($tag)) {
            $tag = '';
        }
        $on = $saved === null ? true : !empty($saved['on']);
        $cfg = ['id' => $id, 'tag' => $tag, 'on' => $on && $id !== ''];
        $cfg['version'] = substr(md5(json_encode($cfg) ?: ''), 0, 8);
        return self::$cfg = $cfg;
    }

    /** Is Google Analytics switched on and does it have an ID? */
    public static function active(): bool
    {
        return self::get()['on'];
    }

    public static function valid(string $id): bool
    {
        return (bool) preg_match('/^G-[A-Z0-9]{4,16}$/', $id);
    }

    public static function validTag(string $tag): bool
    {
        return (bool) preg_match('/^(GT|G)-[A-Z0-9]{4,16}$/', $tag);
    }

    /** The ID the website loads the Google script with: the Google tag ID when there is one, else the Measurement ID. */
    public static function loadId(): string
    {
        $c = self::get();
        return $c['tag'] !== '' ? $c['tag'] : $c['id'];
    }

    /**
     * Asks Google whether it has a script for this ID: true = yes, false = Google says 404 (unknown ID),
     * null = could not ask (no internet from the server); then the save is allowed.
     */
    public static function googleKnows(string $id): ?bool
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init('https://www.googletagmanager.com/' . (str_starts_with($id, 'GT-') ? 'gtm.js' : 'gtag/js') . '?id=' . rawurlencode($id));
        curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code === 200 ? true : ($code === 404 ? false : null);
    }

    /**
     * @param array<string,mixed> $in id, tag, on
     * @return array{id:string,tag:string,on:bool,version:string}
     */
    public static function save(array $in): array
    {
        $id = strtoupper(preg_replace('/\s+/', '', (string) ($in['id'] ?? '')) ?? '');
        if ($id !== '' && !self::valid($id)) {
            throw new ApiException('A Measurement ID looks like G-XXXXXXXXXX. Copy it from Google Analytics > Admin > Data streams.', 422);
        }
        $tag = strtoupper(preg_replace('/\s+/', '', (string) ($in['tag'] ?? '')) ?? '');
        if ($tag !== '' && !self::validTag($tag)) {
            throw new ApiException('A Google tag ID looks like GT-XXXXXXX. Copy it from Google Analytics > Admin > Data streams > your website > Configure tag settings.', 422);
        }
        $on = !empty($in['on']);
        if ($on && $id === '') {
            throw new ApiException('Type the Measurement ID first, then switch it on.', 422);
        }
        if ($on) {
            $load = $tag !== '' ? $tag : $id;
            if (self::googleKnows($load) === false) {
                throw new ApiException($tag !== ''
                    ? "Google does not know the Google tag ID $tag (Google answers 404). Copy it again from Configure tag settings."
                    : "Google does not serve a script for $id (Google answers 404), so nothing would be counted. This stream uses a Google tag: open Google Analytics > Admin > Data streams > your website > Configure tag settings, copy the Google tag ID (GT-...) and paste it in the Google tag ID box.", 422);
            }
        }
        Database::execute('INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)',
            [self::KEY, json_encode(['id' => $id, 'tag' => $tag, 'on' => $on ? 1 : 0])]);
        self::$cfg = null;
        return self::get();
    }
}
