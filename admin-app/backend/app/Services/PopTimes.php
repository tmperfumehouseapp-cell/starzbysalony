<?php
/**
 * Popup timing (Admin > Online Store > Popup timing): for each page type, how many seconds after the visitor arrives the
 * first popup opens, and how many seconds after a popup is closed the next one opens. Empty = the theme's own timing.
 * The popups live in the theme (home-popcode, collection-popcode, the combo page block) and in store/product.html;
 * their timing numbers are changed in the page as it is sent (Front::htmlStore), so the theme itself is never edited.
 */

declare(strict_types=1);

namespace App\Services;

final class PopTimes
{
    /** page => [label, first (s), again (s)] as the theme has them today */
    public const PAGES = [
        'home'       => ['Home page', 10, 10],
        'product'    => ['Product pages', 8, 10],
        'collection' => ['Collection pages', 10, 10],
        'combo'      => ['Combo (gift box) page', 10, 15],
    ];
    private const MIN = 1;
    private const MAX = 600;

    /** @return array<string,array{first:?int,again:?int}> saved values (null = theme default) */
    public static function get(): array
    {
        $raw = json_decode(Orders::get('pop.times', ''), true);
        $out = [];
        foreach (array_keys(self::PAGES) as $p) {
            $out[$p] = ['first' => self::sec($raw[$p]['first'] ?? null), 'again' => self::sec($raw[$p]['again'] ?? null)];
        }
        return $out;
    }

    /** @param array $in [page => [first, again]] seconds, '' = default */
    public static function save(array $in): array
    {
        $out = [];
        foreach (array_keys(self::PAGES) as $p) {
            foreach (['first', 'again'] as $k) {
                $v = $in[$p][$k] ?? null;
                if ($v === null || $v === '') {
                    $out[$p][$k] = null;
                    continue;
                }
                if (!is_numeric($v) || (int) $v != $v || (int) $v < self::MIN || (int) $v > self::MAX) {
                    throw new \App\Api\ApiException(self::PAGES[$p][0] . ': use whole seconds from ' . self::MIN . ' to ' . self::MAX . ', or leave it empty.', 422);
                }
                $out[$p][$k] = (int) $v;
            }
        }
        Orders::set('pop.times', json_encode($out));
        \App\Core\Cache::flush('pages');                // pages already built keep the old numbers otherwise
        Varnish::purge();
        return self::get();
    }

    /** Puts the saved timing into a page about to be sent. $page: home | product | collection | combo */
    public static function apply(string $html, string $page): string
    {
        $t = self::get()[$page] ?? null;
        if ($t === null || ($t['first'] === null && $t['again'] === null)) {
            return $html;
        }
        $set = static function (string $html, string $re, ?int $sec): string {
            return $sec === null ? $html : (preg_replace($re, '${1}' . ($sec * 1000), $html) ?? $html);
        };
        $first = ['home' => ['/(setTimeout\(\s*showPopup1\s*,\s*)\d+/'], 'product' => ['/\b(TMPH_PP_FIRST_DELAY\s*=\s*)\d+/'],
            'collection' => ['/(var\s+FIRST_DELAY\s*=\s*)\d+/'], 'combo' => ['/\b(FIRST_MS\s*=\s*)\d+/']][$page] ?? [];
        // after a popup closes: the loop timer of popup 1 and the shared popup 2 (both ways)
        $again = $page === 'combo' ? ['/\b(REOPEN_MS\s*=\s*)\d+/']
            : ['/\b(TMPH_LOOP_DELAY\s*=\s*)\d+/', '/\b(DELAY_TO_SECOND\s*=\s*)\d+/', '/\b(DELAY_TO_FIRST\s*=\s*)\d+/'];
        foreach ($first as $re) {
            $html = $set($html, $re, $t['first']);
        }
        foreach ($again as $re) {
            $html = $set($html, $re, $t['again']);
        }
        return $html;
    }

    private static function sec(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v >= self::MIN && (int) $v <= self::MAX ? (int) $v : null;
    }
}
