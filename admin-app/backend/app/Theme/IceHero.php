<?php
/**
 * "Break the ice" hero (owner, 4 Dec 2026): on the home page, three ice blocks hide the 20 / 50 / 100 ml offers
 * (Admin > Discounts > Offer cards). Tap a block: it cracks, shatters into pieces and the offer pops out with a ready
 * WhatsApp message (ice-hero.html, css/ice-hero.css, js/ice-hero.js).
 * MODE 'staff': only on phones that opened the sales team link (StaffView, html.tm-staff), so the owner checks it first;
 * everyone else keeps the current banner. 'all': everyone sees it. 'off': not on the page.
 */

declare(strict_types=1);

namespace App\Theme;

final class IceHero
{
    public const MODE = 'all';      // owner, 4 Dec 2026: published for every customer

    /** The home page with the banner put before the Black Friday banner (or the rocket). */
    public static function apply(string $html): string
    {
        if (self::MODE === 'off') {
            return $html;
        }
        $p = strpos($html, '<section class="bfh"');
        if ($p === false) {
            $p = strpos($html, '<section class="tmrk"');
        }
        $part = $p === false ? false : @file_get_contents(__DIR__ . '/ice-hero.html');
        if ($part === false) {
            return $html;
        }
        $part = str_replace('data-mode="staff"', 'data-mode="' . self::MODE . '"', $part);
        $part = self::photos($part);
        return substr($html, 0, $p) . $part . "\n" . substr($html, $p);
    }

    /** The owner's own bottle photos (Admin > Online Store > Hero bottles) in place of the drawn bottles. */
    private static function photos(string $part): string
    {
        try {
            $imgs = \App\Services\IceImages::all();
        } catch (\Throwable $e) {
            return $part;
        }
        if ($imgs === []) {
            return $part;
        }
        return (string) preg_replace_callback(
            '#(<div class="ivh__slot ivh__slot--(\d+)".*?)(?=<div class="ivh__slot |<div class="ivh__deal")#s',
            static function (array $m) use ($imgs): string {
                $i = $imgs[$m[2]] ?? null;
                if ($i === null) {
                    return $m[0];
                }
                $src = htmlspecialchars($i['url'] . '?v=' . $i['v'], ENT_QUOTES);
                $b = (string) preg_replace('#<svg class="ivh__ghost".*?</svg>#s', '<img class="ivh__ghost ivh__ghost--img" src="' . $src . '" alt="" decoding="async">', $m[0], 1);
                return (string) preg_replace('#<svg class="ivh__btl".*?</svg>#s', '<img class="ivh__btl ivh__btl--img" src="' . $src . '" alt="' . $m[2] . ' ml perfume" decoding="async">', $b, 1);
            },
            $part
        );
    }
}
