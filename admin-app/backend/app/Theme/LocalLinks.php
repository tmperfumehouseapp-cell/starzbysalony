<?php

declare(strict_types=1);

namespace App\Theme;

/**
 * Links that stay on this site.
 *
 * Theme code written for the live shop (menu drawer, story circles, search chips) and menus imported from Shopify spell out
 * the full address of the shop. Left alone, a click would leave this site and open the live shop. They are turned into
 * local links ("/collections/x") when the page is sent. The canonical link, og tags and structured data keep the full address.
 */
final class LocalLinks
{
    private const HOST = '(?:www\.)?(?:tmperfumehouse\.com|[a-z0-9-]+\.myshopify\.com)';

    public static function apply(string $html): string
    {
        if (stripos($html, 'tmperfumehouse.com') === false && stripos($html, 'myshopify.com') === false) {
            return $html;
        }
        $keep = [];
        $html = preg_replace_callback(
            '#<link\b[^>]*\brel=["\']canonical["\'][^>]*>|<meta\b[^>]*\b(?:property|name)=["\'](?:og:[a-z:_]+|twitter:[a-z:_]+)["\'][^>]*>|<script\b[^>]*application/ld\+json[^>]*>.*?</script>#is',
            function (array $m) use (&$keep): string {
                $keep[] = $m[0];
                return "\x01K" . (count($keep) - 1) . "\x02";
            },
            $html
        ) ?? $html;
        // the shop address (also as it appears inside JSON strings: https:\/\/host\/path), up to the next character that cannot be part of a host name
        $html = preg_replace_callback(
            '~https?:(?:\\\\?/){2}' . self::HOST . '(?=(\\\\?/)|[?"\'\s<)#`]|$)~i',
            fn(array $m): string => ($m[1] ?? '') !== '' ? '' : '/',
            $html
        ) ?? $html;
        return preg_replace_callback('#\x01K(\d+)\x02#', fn(array $m): string => $keep[(int) $m[1]], $html) ?? $html;
    }
}