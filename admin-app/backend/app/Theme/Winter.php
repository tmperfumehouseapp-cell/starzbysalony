<?php
/**
 * Light winter look (owner, 4 Dec 2026): snowflakes and a snowman around the logo, soft snow falling in the header,
 * a snow drift on the offer buttons and on Add to Cart, icy rings round the category circles, and a "winter scent" line
 * on products whose scent profile says WINTER (css/winter.css, js/winter.js).
 * MODE 'staff': only on phones that opened the sales team link (html.tm-staff), so the owner checks it first.
 * 'all': everyone. 'off': nothing is added.
 */

declare(strict_types=1);

namespace App\Theme;

final class Winter
{
    public const MODE = 'all';      // owner, 4 Dec 2026: published for every customer
    private const V = '20261299';

    /** The tags for the <head> of a store page (empty when off). */
    public static function tag(): string
    {
        if (self::MODE === 'off') {
            return '';
        }
        return '<link rel="stylesheet" href="/store/css/winter.css?v=' . self::V . '">'
            . '<script src="/store/js/winter.js?v=' . self::V . '" data-mode="' . self::MODE . '" defer></script>';
    }
}
