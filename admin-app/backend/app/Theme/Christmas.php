<?php
/**
 * Christmas look (owner, 4 Dec 2026): the orange design stays, with Christmas red, green and gold on top of the winter
 * snow: a string of lights under the header, holly on the cards, candy-cane rings on the category circles, red ribbons on
 * the ice blocks, Santa hats on the snowmen, and the offer named "Christmas" (css/christmas.css, js/christmas.js).
 * MODE 'staff': only on phones that opened the sales team link (html.tm-staff), so the owner checks it first.
 * 'all': everyone. 'off': nothing is added.
 */

declare(strict_types=1);

namespace App\Theme;

final class Christmas
{
    public const MODE = 'all';      // owner, 4 Dec 2026: checked on the staff link, now live for every customer
    private const V = '20261318';

    /** The tags for the <head> of a store page (empty when off). Must come after Winter::tag(). */
    public static function tag(): string
    {
        if (self::MODE === 'off') {
            return '';
        }
        return '<link rel="stylesheet" href="/store/css/christmas.css?v=' . self::V . '">'
            . '<script src="/store/js/christmas.js?v=' . self::V . '" data-mode="' . self::MODE . '" defer></script>';
    }
}
