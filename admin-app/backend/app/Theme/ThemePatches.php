<?php

declare(strict_types=1);

namespace App\Theme;

/**
 * Small, exact-text fixes applied to theme files when the theme is built from the database (your own copy in the
 * Themes admin is never changed). A fix whose text is not found is skipped, so a theme that was already edited is safe.
 */
final class ThemePatches
{
    /**
     * [path, text to find, replacement]
     *
     * 1) Filter drawer lost its "modal" state after the first filter click, so popups and the WhatsApp pill covered it and
     *    the next clicks did nothing. Cause: two theme scripts move #offer-grid under the filter row on desktop; the page
     *    sent back after a filter click has it somewhere else, so the page update moved the whole drawer and closed its
     *    modal layer. The scripts no longer move it; CSS "order" puts it in the same place (desktop only).
     */
    private const PATCHES = [
        ['blocks/filters.liquid',
            'if (row.nextElementSibling !== el) row.parentNode.insertBefore(el, row.nextSibling);',
            '/* placed by CSS order (ThemePatches) */'],
        ['blocks/filters.liquid',
            'if (row && row.parentNode && row.nextElementSibling !== wrap) row.parentNode.insertBefore(wrap, row.nextSibling);',
            '/* placed by CSS order (ThemePatches) */'],
        ['blocks/filters.liquid',
            '/* ===== Desktop full width fix (offer buttons) ===== */',
            "/* ===== Desktop full width fix (offer buttons) ===== */\n@media (min-width:769px){.collection-wrapper>.tmph-filter-row{order:-2}.collection-wrapper>#offer-grid{order:-1}}"],
        // 2) Menu list (overflow-list.js) gave the JS error "Cannot destructure property 'defaultSlot' of 'this[#refs]'"
        //    on /cart, /search and pages: a resize or 'disabled' change came before the list was ready. Now it waits.
        ['assets/overflow-list.js',
            "  #moveItemsToDefaultSlot() {\n    const { defaultSlot, overflowSlot } = this.#refs;",
            "  #moveItemsToDefaultSlot() {\n    if (!this.#refs) return;\n    const { defaultSlot, overflowSlot } = this.#refs;"],
        ['assets/overflow-list.js',
            "  #reset() {\n    const { list } = this.#refs;",
            "  #reset() {\n    if (!this.#refs) return;\n    const { list } = this.#refs;"],
        ['assets/overflow-list.js',
            "  showAll() {\n    const { placeholder } = this.#refs;",
            "  showAll() {\n    if (!this.#refs) return;\n    const { placeholder } = this.#refs;"],
        ['assets/overflow-list.js',
            "    const { defaultSlot, overflowSlot, moreSlot, list, placeholder } = this.#refs;\n",
            "    if (!this.#refs) return;\n    const { defaultSlot, overflowSlot, moreSlot, list, placeholder } = this.#refs;\n"],
        ['assets/overflow-list.js',
            "    const { overflowSlot } = this.#refs;\n    return overflowSlot;",
            "    return this.#refs?.overflowSlot;"],
        ['assets/overflow-list.js',
            "    const { defaultSlot } = this.#refs;\n    return defaultSlot;",
            "    return this.#refs?.defaultSlot;"],
        // 3) Search box "popular" buttons that point to products no longer on the website (old Shopify addresses):
        //    the same perfume's live page, or the search results when that perfume is not sold any more (never another product)
        ['snippets/search-modal.liquid', '/products/esha-flora-20-ml-copy?', '/products/guchhi-esha-flora-dg-inspired-perfume-tmperfumehouse?'],
        ['snippets/search-modal.liquid', '/products/the-most-desired-inspired-perfume-tmperfumehouse"', '/products/azz-the-most-desired-inspired-perfume-tmperfumehouse"'],
        ['snippets/search-modal.liquid', '/products/why-inspired-perfume?', '/products/yyls-why-inspired-perfume?'],
        ['snippets/search-modal.liquid', '/products/rsa-hawaas-long-lasting-spicy-perfume-tmperfumehouse?', '/products/rasa-love-long-lasting-spicy-perfume-tmperfumehouse?'],
        ['snippets/search-modal.liquid', '/products/red-rouge-inspired-perfume-tmperfumehouse?', '/products/bcara-red-rouge-inspired-perfume-tmperfumehouse?'],
        ['snippets/search-modal.liquid', '/products/miss-di-inspired-perfume-tmperfumehouse?', '/search?type=product&q=miss+di&'],
        ['snippets/search-modal.liquid', '/products/mr-berry-perfume-for-men-tmperfumehouse?', '/search?type=product&q=berry&'],
    ];

    /** Speed pack: GoKwik is gone (your own checkout replaces it). Switch: speed.strip_gokwik */
    private const GOKWIK = [
        ['layout/theme.liquid', '<link rel="dns-prefetch" href="https://pdp.gokwik.co/">', ''],
        ['layout/theme.liquid', '<link rel="dns-prefetch" href="https://api.gokwik.co">', ''],
        ['layout/theme.liquid', "{% render 'gokwik' %}", '{%- comment -%} GoKwik removed (Speed pack) {%- endcomment -%}'],
    ];

    /** Speed pack: a "Show all N" button under filter lists that were cut short (see Facets.php). Switch: speed.lean_filters */
    private const LEAN = [
        ['snippets/list-filter.liquid',
            "          {% echo '</show-more-component>' %}\n        {% endif %}\n",
            "          {% echo '</show-more-component>' %}\n        {% endif %}\n"
            . "        {%- if filter.tm_more and filter.tm_more > 0 -%}\n"
            . "          <button type=\"button\" class=\"tm-showall button-unstyled\" data-tm-showall=\"{{ filter.param_name | escape }}\" style=\"margin:6px 0 2px;padding:6px 0;font:inherit;font-weight:600;text-decoration:underline;cursor:pointer\">Show all {{ filter.tm_total }}</button>\n"
            . "        {%- endif -%}\n"],
    ];

    /** @return list<array{0:string,1:string,2:string}> */
    private static function all(): array
    {
        $list = self::PATCHES;
        try {
            if (Speed::on('strip_gokwik')) {
                $list = array_merge($list, self::GOKWIK);
            }
            if (Speed::on('lean_filters')) {
                $list = array_merge($list, self::LEAN);
            }
        } catch (\Throwable) {
            // no database yet: only the fixed fixes
        }
        return $list;
    }

    public static function apply(string $path, string $content): string
    {
        foreach (self::all() as [$file, $find, $replace]) {
            if ($file === $path && str_contains($content, $find)) {
                $content = str_replace($find, $replace, $content);
            }
        }
        return $content;
    }

    /** Changes when the list above changes (or a Speed switch is changed), so the theme is rebuilt. */
    public static function version(): string
    {
        return substr(md5(serialize(self::all())), 0, 8);
    }
}