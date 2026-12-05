<?php
/**
 * PixelFront: puts the Meta Pixel on the website.
 *
 *   inject()    adds the pixel code to the <head> of every public page (not for logged-in staff, not when switched off)
 *   tags()      the same code for the checkout and payment-link pages, which are built outside the theme
 *   handle()    GET /tm-pixel/js?v=...     the small script (no ".js" ending: the web server answers those from disk = 404) that sends ViewContent, AddToCart, InitiateCheckout, Search, Purchase
 *               GET /tm-pixel/ids?v=1,2,3  the product ID Meta should see for each variant (matches the product catalog)
 *
 * Pages that a browser only pre-loads in the background (prerender) send nothing until the visitor really opens them.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Services\Pixel;

final class PixelFront
{
    /**
     * Saves the Meta ad click id at once, before Meta's script loads: a visitor who came from an ad has "fbclid" in the
     * address; it is written as the _fbc cookie in Meta's own format (fb.1.<time ms>.<fbclid>, 90 days, site-wide), the
     * same cookie Meta's script would write. Without this the id was lost when the visitor moved on before the
     * (late) script arrived, and the order reached Meta without its ad click. A new ad click replaces an older one.
     */
    public const FBC_JS = '(function(){try{var m=location.search.match(/[?&]fbclid=([A-Za-z0-9_\-]{10,500})/);if(!m)return;'
        . 'var c=document.cookie.match(/(?:^|; )_fbc=fb\.\d\.\d+\.([^;]+)/);if(c&&c[1]===m[1])return;'
        . 'var p=location.hostname.split("."),d=p.length>1?"; domain=."+p.slice(-2).join("."):"";'
        . 'document.cookie="_fbc=fb.1."+Date.now()+"."+m[1]+"; max-age=7776000; path=/"+d+"; SameSite=Lax"+(location.protocol==="https:"?"; Secure":"")}catch(e){}})();';

    /** A visitor who came from a Meta ad (fbclid in the address) gets Meta's script at once, everyone else after the page is ready. */
    private const FROM_AD_JS = '/[?&]fbclid=/.test(location.search)';

    /**
     * The pixel code (as <script> tags) or '' when the pixel is off.
     * @param bool $late load Meta's script after the page is ready (shop pages; events wait in the fbq queue), except for
     *                   visitors who came from a Meta ad; checkout / payment pages load it at once so a purchase is never missed
     */
    public static function tags(bool $late = false): string
    {
        $c = Pixel::get();
        if (!$c['on']) {
            return '';
        }
        $ev = [];
        foreach ($c['events'] as $k => $on) {
            $ev[$k] = $on ? 1 : 0;
        }
        $cfg = json_encode(['id' => $c['id'], 'ev' => $ev], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
        $id = $c['id'];                                                    // digits only (checked when saved)
        $boot = '!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version="2.0";n.queue=[];'
            . ($late ? '(' . self::FROM_AD_JS . '?function(g){g()}:tmLate)(function(){t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)})' : 't=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)')
            . '}(window,document,"script","https://connect.facebook.net/en_US/fbevents.js");';
        return '<script>' . self::FBC_JS . ($late ? GaFront::LATE_JS : '') . $boot
            . 'window.TMPX=' . $cfg . ';'
            . '(function(){function go(){fbq("init","' . $id . '");fbq("track","PageView")}if(document.prerendering){document.addEventListener("prerenderingchange",go,{once:true})}else{go()}})();</script>'
            . '<script src="/tm-pixel/js?v=' . $c['version'] . '.' . (int) @filemtime(__DIR__ . '/pixel.js') . '" defer></script>'
            . ($c['custom'] !== '' ? "\n" . $c['custom'] . "\n" : '');                  // the owner's own script, only while the pixel is on
    }

    /** Adds the pixel to a public page. Pages that already have a Meta pixel are left alone. */
    public static function inject(string $html, bool $isStaff): string
    {
        if ($isStaff || !Pixel::active() || stripos($html, '</head>') === false || str_contains($html, 'fbevents.js') || str_contains($html, 'TMPX')) {
            return $html;
        }
        $tags = self::tags(true);                                             // shop pages: Meta's script after the page is ready
        if ($tags === '') {
            return $html;
        }
        $pos = stripos($html, '</head>');
        return substr($html, 0, $pos) . $tags . substr($html, $pos);
    }

    /** Answers a /tm-pixel/... address. Returns false when it is not one. */
    public static function handle(string $method, string $path): bool
    {
        if (!in_array($method, ['GET', 'HEAD'], true) || !in_array($path, ['/tm-pixel/js', '/tm-pixel/p.js', '/tm-pixel/ids'], true)) {
            return false;
        }
        if (!Pixel::active()) {
            http_response_code(404);
            exit;
        }
        if ($path === '/tm-pixel/ids') {
            $ids = array_map('intval', explode(',', substr((string) ($_GET['v'] ?? ''), 0, 600)));
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: public, max-age=300');
            echo json_encode(['variants' => (object) Pixel::contentIds($ids)], JSON_UNESCAPED_SLASHES);
            exit;
        }
        $file = __DIR__ . '/pixel.js';
        if (!is_file($file)) {
            http_response_code(404);
            exit;
        }
        $body = (string) file_get_contents($file);
        $etag = '"' . md5($body) . '"';
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        header('ETag: ' . $etag);
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            exit;
        }
        echo $body;
        exit;
    }
}