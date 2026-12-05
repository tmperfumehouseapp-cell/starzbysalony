<?php
/**
 * GaFront: puts Google Analytics 4 on the website.
 *
 *   inject()   adds the Google tag to the <head> of every public page (not for logged-in staff, not when switched off)
 *   tags()     the same code for the checkout and payment-link pages, which are built outside the theme
 *   handle()   GET /tm-ga/js?v=...  the small script (Theme/ga.js) that sends the shop events: speed, products,
 *              add to cart, checkout, purchase, search, WhatsApp taps, banner clicks, errors, failed payments, broken links.
 *              No ".js" ending: the web server answers those from disk (= 404).
 *
 * Pages that a browser only pre-loads in the background (prerender) send nothing until the visitor really opens them.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Services\GoogleAnalytics;

final class GaFront
{
    /**
     * Speed: runs a function at the visitor's first tap / scroll / key, or 3 seconds after the page has loaded,
     * whichever comes first. Shop pages load the Google and Meta scripts this way, so the page shows before them.
     * Events sent before that wait in the queue (dataLayer / fbq) and go out when the script arrives.
     */
    public const LATE_JS = 'window.tmLate=window.tmLate||(function(){var q=[],d=0;function run(){if(d)return;d=1;var l=q;q=[];l.forEach(function(f){try{f()}catch(e){}})}'
        . '["pointerdown","keydown","touchstart","scroll"].forEach(function(e){addEventListener(e,run,{once:true,passive:true})});'
        . 'function t(){setTimeout(run,3000)}if(document.readyState==="complete"){t()}else{addEventListener("load",t)}return function(f){d?f():q.push(f)}})();';

    /**
     * The Google tag (as <script> tags) or '' when it is off.
     * @param bool $notFound the page is a "page not found" (404): the script also sends page_not_found
     * @param bool $late     load Google's script after the page is ready (shop pages); checkout / payment pages load it at once
     */
    public static function tags(bool $notFound = false, bool $late = false): string
    {
        $c = GoogleAnalytics::get();
        if (!$c['on']) {
            return '';
        }
        $id = GoogleAnalytics::loadId();                                      // GT- (Google tag) or G-, letters / digits only (checked when saved)
        $cfg = json_encode(['id' => $id, 'mid' => $c['id'], 'nf' => $notFound ? 1 : 0], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
        if (str_starts_with($id, 'GT-')) {
            // A Google tag container (GT-): Google's own snippet loads gtm.js with the GT- ID and does not call config;
            // the container sends the page view to its destinations (the G- stream, Google Ads...). Added only when the page
            // is really opened (not while pre-loaded).
            $load = 'var s=document.createElement("script");s.async=true;s.src="https://www.googletagmanager.com/gtm.js?id=' . $id . '";document.head.appendChild(s)';
            $head = '<script>' . ($late ? self::LATE_JS : '') . 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}window.TMGA=' . $cfg . ';'
                . '(function(){function go(){gtag("js",new Date());' . ($late ? 'tmLate(function(){' . $load . '})' : $load) . '}'
                . 'if(document.prerendering){document.addEventListener("prerenderingchange",go,{once:true})}else{go()}})();</script>';
        } elseif ($late) {
            $head = '<script>' . self::LATE_JS . 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}window.TMGA=' . $cfg . ';'
                . '(function(){function go(){gtag("js",new Date());gtag("config","' . $id . '");tmLate(function(){var s=document.createElement("script");s.async=true;s.src="https://www.googletagmanager.com/gtag/js?id=' . $id . '";document.head.appendChild(s)})}'
                . 'if(document.prerendering){document.addEventListener("prerenderingchange",go,{once:true})}else{go()}})();</script>';
        } else {
            $head = '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $id . '"></script>'
                . '<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}window.TMGA=' . $cfg . ';'
                . '(function(){function go(){gtag("js",new Date());gtag("config","' . $id . '")}if(document.prerendering){document.addEventListener("prerenderingchange",go,{once:true})}else{go()}})();</script>';
        }
        return $head
            . '<script src="/tm-ga/js?v=' . $c['version'] . '.' . (int) @filemtime(__DIR__ . '/ga.js') . '" defer></script>';
    }

    /** Adds the Google tag to a public page. Pages that already have it are left alone. */
    public static function inject(string $html, bool $isStaff, bool $notFound = false): string
    {
        if ($isStaff || !GoogleAnalytics::active() || stripos($html, '</head>') === false || str_contains($html, 'TMGA=') || str_contains($html, 'googletagmanager.com/gtag/js')) {
            return $html;
        }
        $tags = self::tags($notFound, true);                                 // shop pages: Google's script after the page is ready
        if ($tags === '') {
            return $html;
        }
        $pos = stripos($html, '</head>');
        return substr($html, 0, $pos) . $tags . substr($html, $pos);
    }

    /** Answers /tm-ga/js. Returns false when it is not that address. */
    public static function handle(string $method, string $path): bool
    {
        if (!in_array($method, ['GET', 'HEAD'], true) || $path !== '/tm-ga/js') {
            return false;
        }
        $file = __DIR__ . '/ga.js';
        if (!GoogleAnalytics::active() || !is_file($file)) {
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
        if ($method !== 'HEAD') {
            echo $body;
        }
        exit;
    }
}
