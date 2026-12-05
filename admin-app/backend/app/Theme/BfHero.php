<?php
/**
 * Black Friday hero (owner, 27 Nov 2026): on the home page, from 27 Nov 2026 (India time, no end date since 1 Dec), the banner in
 * bf-hero.html takes the place of the rocket offer. Before and after those days nothing changes. The setting
 * "bf.hero" = "off" switches it off early. The page script checks the date again, so an old cached page is fine too.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Services\Orders;

final class BfHero
{
    public const FROM = '2026-11-27';
    public const TO = '9999-12-31';        // owner, 1 Dec 2026: no end date. Black Friday stays as it is until the owner brings a new offer.

    public static function on(?string $day = null): bool
    {
        $day ??= date('Y-m-d');
        return $day >= self::FROM && $day <= self::TO && Orders::get('bf.hero', 'on') !== 'off';
    }

    /**
     * Owner, 1 Dec 2026: the Black Friday WORDS stay after the sale days: the offer name ("Black Friday perfume combo"),
     * "Black Friday offer" in the popups and the Black Friday WhatsApp messages, until WORDS_TO (or setting "bf.words" = "off").
     * The banner, the gift box look and the perfume wall stay on the sale days only (on()).
     */
    public const WORDS_TO = '9999-12-31';

    public static function words(?string $day = null): bool
    {
        $day ??= date('Y-m-d');
        return self::on($day) || ($day >= self::FROM && $day <= self::WORDS_TO && Orders::get('bf.words', 'on') !== 'off');
    }

    /** The home page with the banner put just before the rocket (whose CSS then hides it). */
    public static function apply(string $html, ?string $day = null): string
    {
        if (!self::on($day) || ($p = strpos($html, '<section class="tmrk"')) === false) {
            return $html;
        }
        $part = @file_get_contents(__DIR__ . '/bf-hero.html');
        if ($part === false) {
            return $html;
        }
        $html = substr($html, 0, $p) . $part . "\n" . substr($html, $p);
        $e = strripos($html, '</body>');      // Black Friday words in the home popups too
        return $e === false ? $html : substr($html, 0, $e) . '<script src="/store/js/bf-pop.js?v=20261292" defer></script>' . "\n" . substr($html, $e);
    }

    /** The "Build your gift box" card in its Black Friday "packing line" look (store/js/bf-box.js), same dates. */
    public static function box(string $html, ?string $day = null): string
    {
        if (!self::on($day) || !str_contains($html, 'class="ntc"') || ($p = strripos($html, '</body>')) === false) {
            return $html;
        }
        $tags = '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Archivo+Black&display=swap" media="print" onload="this.media=\'all\'">'
            . '<link rel="stylesheet" href="/store/css/bf-box.css?v=20261231"><script src="/store/js/bf-box.js?v=20261292" defer></script>';
        return substr($html, 0, $p) . $tags . "\n" . substr($html, $p);
    }

    /** The bundle (offer) pages in their Black Friday "perfume wall" look (store/js/bf-wall.js), same dates. */
    public static function wall(string $html, ?string $day = null): string
    {
        if (!self::on($day) || !str_contains($html, 'id="nvc"') || ($p = strripos($html, '</body>')) === false) {
            return $html;
        }
        $tags = '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Archivo+Black&display=swap" media="print" onload="this.media=\'all\'">'
            . '<link rel="stylesheet" href="/store/css/bf-wall.css?v=20261238"><script src="/store/js/bf-wall.js?v=20261292" defer></script><script src="/store/js/bf-pop.js?v=20261292" defer></script>';
        return substr($html, 0, $p) . $tags . "\n" . substr($html, $p);
    }

    /** Collection pages: only the Black Friday words in the popups (store/js/bf-pop.js), same dates. */
    public static function pop(string $html, ?string $day = null): string
    {
        if (!self::words($day) || str_contains($html, '/store/js/bf-pop.js') || ($p = strripos($html, '</body>')) === false) {
            return $html;
        }
        return substr($html, 0, $p) . '<script src="/store/js/bf-pop.js?v=20261292" defer></script>' . "\n" . substr($html, $p);
    }
}
