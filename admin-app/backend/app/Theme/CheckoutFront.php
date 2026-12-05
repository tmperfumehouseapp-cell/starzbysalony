<?php
/**
 * CheckoutFront: the public checkout (your own, not GoKwik / Shopify).
 *
 *   GET  /checkout                  the checkout page
 *   GET  /checkout/thank-you?t=...  the page after payment
 *   GET  /tm-checkout/js|css          the page's script and style (cached by the browser; no file ending: the web server answers addresses ending in .js/.css by itself)
 *   GET  /tm-checkout/quote         prices for the cart (JSON)
 *   GET  /tm-checkout/recs          "Add this next" products (JSON)
 *   GET  /tm-checkout/pincode?pin=  city + state + delivery date for a pincode
 *   POST /tm-checkout/coupon        apply / remove a coupon
 *   POST /tm-checkout/gift          the gift perfumes chosen on the checkout {vids:[...]} -> the new quote
 *   POST /tm-checkout/place         check the form and start the payment
 *   GET  /tm-checkout/order?t=...   what the thank-you page shows
 *   GET/POST /tm-checkout/test-pay, /tm-checkout/test-result   the pretend gateway (only when switched on)
 *   POST /tm-checkout/easebuzz-return, /tm-checkout/easebuzz-webhook   Easebuzz sends the customer / its server message here (signature checked)
 *   GET  /tm-checkout/phonepe-return?t=...   the customer back from PhonePe (the status is asked from PhonePe)
 *   POST /tm-checkout/phonepe-webhook        PhonePe's server message (Authorization header checked, then the status is asked)
 *   GET  /tm-checkout/cashfree-pay?t=...     opens Cashfree's checkout (Cashfree's own script)
 *   GET  /tm-checkout/cashfree-return?t=...  the customer back from Cashfree (the status is asked from Cashfree)
 *   POST /tm-checkout/cashfree-webhook       Cashfree's server message (signature checked, then the status is asked)
 *
 * The page is small on purpose: no theme, no tracking scripts, two files and two fonts. That is what makes it fast.
 * All money is worked out in Services/Checkout.php; this file only moves data in and out.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Core\Database;

use App\Services\Checkout;
use App\Services\Gateways;

final class CheckoutFront
{
    private const BRAND = 'TM Perfume House';
    /** The same logo as the website header (black TM PH | TMPERFUME HOUSE). */
    private const SITE_LOGO = '/cdn/shop/files/New_all_Logos_500_x_200_px_500_x_160_px_12ca5d4e-7018-400c-a889-e74b05c83ec7.png?width=400';

    public static function handle(string $method, string $path): bool
    {
        if ($path !== '/checkout' && !str_starts_with($path, '/checkout/') && !str_starts_with($path, '/tm-checkout/')) {
            return false;
        }
        try {
            if ($method === 'GET' && $path === '/checkout') {
                self::page('checkout');
            } elseif ($method === 'GET' && $path === '/checkout/thank-you') {
                self::page('thanks');
            } elseif ($method === 'GET' && in_array($path, ['/tm-checkout/js', '/tm-checkout/css', '/tm-checkout/app.js', '/tm-checkout/app.css'], true)) {
                self::asset(str_ends_with($path, 'js') ? 'checkout.js' : 'checkout.css');
            } elseif ($method === 'GET' && $path === '/tm-checkout/quote') {
                self::json(Checkout::quote());
            } elseif ($method === 'GET' && $path === '/tm-checkout/recs') {
                self::json(['items' => self::recs()]);
            } elseif ($method === 'GET' && $path === '/tm-checkout/pincode') {
                self::json(Checkout::pincode((string) ($_GET['pin'] ?? '')));
            } elseif ($method === 'GET' && $path === '/tm-checkout/order') {
                $o = Checkout::order((string) ($_GET['t'] ?? ''));
                self::json($o ?? ['status' => 'missing'], $o ? 200 : 404);
            } elseif ($method === 'GET' && $path === '/tm-checkout/test-pay') {
                self::testPage((string) ($_GET['t'] ?? ''));
            } elseif ($path === '/tm-checkout/phonepe-return') {
                header('Cache-Control: private, no-store');
                header('Location: ' . \App\Services\PhonePe::returned((string) ($_GET['t'] ?? '')), true, 303);
                exit;
            } elseif ($method === 'GET' && $path === '/tm-checkout/cashfree-pay') {
                $html = \App\Services\Cashfree::payPage((string) ($_GET['t'] ?? ''));
                header('Cache-Control: private, no-store');
                header('X-Robots-Tag: noindex');
                if ($html === '') {
                    header('Location: /checkout?failed=1', true, 303);
                    exit;
                }
                header('Content-Type: text/html; charset=utf-8');
                echo $html;
                exit;
            } elseif ($path === '/tm-checkout/cashfree-return') {
                header('Cache-Control: private, no-store');
                header('Location: ' . \App\Services\Cashfree::returned((string) ($_GET['t'] ?? '')), true, 303);
                exit;
            } elseif ($path === '/tm-checkout/cashfree-webhook') {
                if ($method !== 'POST') {
                    self::json(['ok' => true]);
                }
                $r = \App\Services\Cashfree::webhook((string) ($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? ''), (string) ($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? ''), (string) file_get_contents('php://input', false, null, 0, 65536));
                self::json($r, $r['ok'] ? 200 : 401);
            } elseif ($path === '/tm-checkout/phonepe-webhook') {
                if ($method !== 'POST') {
                    self::json(['ok' => true]);
                }
                $r = \App\Services\PhonePe::webhook((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), (string) file_get_contents('php://input', false, null, 0, 65536));
                self::json($r, $r['ok'] ? 200 : 401);
            } elseif (in_array($path, ['/tm-checkout/easebuzz-return', '/tm-checkout/easebuzz-webhook'], true)) {
                self::easebuzz($method, $path);
            } elseif ($method === 'GET' && $path === '/tm-checkout/addresses') {
                self::json(['addresses' => Checkout::savedAddresses()]);
            } elseif ($method === 'POST' && in_array($path, ['/tm-checkout/otp-send', '/tm-checkout/otp-verify', '/tm-checkout/otp-reset'], true)) {
                self::guardPost();
                self::otp($path, self::body());
            } elseif ($method === 'POST' && in_array($path, ['/tm-checkout/coupon', '/tm-checkout/place', '/tm-checkout/test-result', '/tm-checkout/gift'], true)) {
                self::guardPost();
                $in = self::body();
                if ($path === '/tm-checkout/gift') {          // the gift perfumes chosen on a checkout link (checked again in the quote)
                    \App\Services\CheckoutLinks::ensure();
                    Cart::setGifts(array_slice(array_map('intval', (array) ($in['vids'] ?? [])), 0, 8));
                    self::json(Checkout::quote());
                } elseif ($path === '/tm-checkout/coupon') {
                    self::json(Checkout::applyCoupon((string) ($in['code'] ?? '')));
                } elseif ($path === '/tm-checkout/place') {
                    $r = Checkout::place($in);
                    if (!empty($r['ok'])) {
                        \App\Services\Segments::linkVisitor((string) ($in['vid'] ?? ''), (string) ($in['phone'] ?? ''));
                    }
                    self::json($r);
                } else {
                    self::json(Checkout::testResult((string) ($in['t'] ?? ''), ($in['result'] ?? '') === 'success'));
                }
            } else {
                self::json(['error' => 'Not found'], 404);
            }
        } catch (\Throwable $e) {
            app_log('checkout error: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            self::json(['ok' => false, 'error' => 'Something went wrong. Please try again.'], 500);
        }
        return true;
    }

    // ------------------------------------------------------------------ pages

    /** The store logo (Online Store > Themes > logo picture), as a path on this site. Empty = show the written name. */
    public static function logo(): string
    {
        $src = '';
        try {
            $dir = ThemeBuilder::ensure();
            if ($dir !== null) {
                $d = (new ThemeFiles($dir, ThemeBuilder::cacheDir()))->json('config/settings_data.json');
                $ref = trim((string) (($d['current']['logo_url'] ?? '')));
                if ($ref !== '') {
                    $src = (string) (Data::shopFile($ref)['src'] ?? '');
                    if (str_starts_with($src, '/cdn/') && !str_contains($src, '?')) {
                        $src .= '?width=360';
                    }
                }
            }
        } catch (\Throwable) {
            $src = '';
        }
        // no theme logo: the same logo as the website header
        return (str_starts_with($src, '/') && !str_starts_with($src, '//')) || str_starts_with($src, 'https://') ? $src : self::SITE_LOGO;
    }

    /** The shower gel deal numbers (Admin > Online Store > Facts & numbers). */
    private static function gelDeal(): array
    {
        try {
            $f = \App\Services\StoreFacts::map();
        } catch (\Throwable) {
            $f = [];
        }
        $rs = static fn($v, string $d): string => is_numeric($v) ? number_format((float) $v, 0, '.', ',') : ((string) $v !== '' ? (string) $v : $d);
        return ['count' => (string) ($f['gel_deal_count'] ?? '3'), 'price' => $rs($f['gel_deal_price'] ?? '', '999'), 'combo' => $rs($f['gel_combo_price'] ?? '', '2,099')];
    }

    /** The website offers (8 x 20ml ...) for the ticker and the "next order" cards; empty when none are set. */
    private static function offers(): array
    {
        try {
            $o = \App\Services\Offers::forPage();
            return ['title' => (string) $o['title'], 'items' => $o['items'], 'msg' => $o['msg'], 'msgs' => $o['msgs']];
        } catch (\Throwable) {
            return ['title' => '', 'items' => [], 'msg' => '', 'msgs' => (object) []];
        }
    }

    private static function page(string $which): never
    {
        $v = max((int) @filemtime(__DIR__ . '/checkout.js'), (int) @filemtime(__DIR__ . '/checkout.css'));
        $st = Checkout::settings();
        $data = [
            'page' => $which, 'brand' => self::BRAND, 'logo' => self::logo(), 'support_wa' => $st['support_wa'],
            'cod_pct' => $st['cod_pct'], 'cod_fee' => $st['cod_fee'],
            'failed' => isset($_GET['failed']),
            'state' => $which === 'checkout' ? Checkout::quote() : null,
            'offers' => self::offers(),
            'gel' => $which === 'checkout' && self::gelCart(array_values(array_unique(array_map('intval', array_column(Cart::json()['items'], 'product_id'))))),
            'gel_deal' => self::gelDeal(),
            'prefill' => $which === 'checkout' ? self::linkPrefill() : null,
        ];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
        $title = $which === 'thanks' ? 'Order placed' : 'Checkout';
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        // the thank-you token opens the order (name, phone, address): keep it out of the address bar, so the Meta / Google
        // pixels (which send the page address) never get it. The page reads it back from this tab's sessionStorage.
        $hide = $which === 'thanks' ? '<script>try{var q=new URLSearchParams(location.search),k=q.get("t");if(k){sessionStorage.setItem("tmck_t",k);history.replaceState(null,"","/checkout/thank-you")}}catch(e){}</script>' : '';
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">' . $hide
            . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
            . '<meta name="robots" content="noindex, nofollow"><meta name="theme-color" content="#FF7A2F">'
            . '<title>' . htmlspecialchars($title . ' - ' . self::BRAND) . '</title>'
            . '<link rel="preload" href="/cdn/fonts/figtree_n4.woff2" as="font" type="font/woff2" crossorigin>'
            . '<link rel="preload" href="/cdn/fonts/figtree_n7.woff2" as="font" type="font/woff2" crossorigin>'
            . '<link rel="preload" href="/cdn/fonts/fredoka_n6.woff2" as="font" type="font/woff2" crossorigin>'
            . \App\Services\Favicon::tags() . '<link rel="stylesheet" href="/tm-checkout/css?v=' . $v . '">' . PixelFront::tags() . (Front::isAdmin() ? '' : GaFront::tags()) . '</head>'
            . '<body class="tmck-' . $which . '"><div id="tmck"><div class="tmck-boot"><i></i>Loading your checkout...</div></div>'
            . '<noscript><p style="padding:24px;font-family:sans-serif">Please turn on JavaScript to checkout.</p></noscript>'
            . '<script id="tmck-data" type="application/json">' . $json . '</script>'
            . '<script src="/tm-checkout/js?v=' . $v . '" defer></script>'
            // shop analytics: the "checkout" and "order placed" steps (staff who are logged in are not counted)
            . (Front::isAdmin() ? '' : '<script src="/store/js/track.js?v=' . Front::TRACK_V . '" data-p="' . ($which === 'thanks' ? 'thanks' : 'checkout') . '" defer></script>')
            . '</body></html>';
        exit;
    }

    /** The mobile and the name of a checkout link from the WhatsApp chat (to fill the empty boxes), or null. */
    private static function linkPrefill(): ?array
    {
        try {
            $id = Cart::linkState()[0];
            $l = $id > 0 ? \App\Services\CheckoutLinks::byId($id) : null;
            if (!$l) {
                return null;
            }
            $name = trim((string) (preg_replace('/[^\p{L}\s.\'-]+/u', ' ', (string) ($l['name'] ?? '')) ?? ''));     // a WhatsApp name can carry emojis
            $name = trim((string) preg_replace('/\s+/', ' ', $name));
            if (strcasecmp($name, 'Customer') === 0 || mb_strlen($name) < 2) {
                $name = '';
            }
            $parts = $name !== '' ? preg_split('/\s+/', $name, 2) : [];
            $phone = preg_replace('/\D/', '', (string) ($l['phone'] ?? '')) ?? '';
            return ['phone' => strlen($phone) >= 10 ? substr($phone, -10) : '', 'first' => (string) ($parts[0] ?? ''), 'last' => (string) ($parts[1] ?? '')];
        } catch (\Throwable) {
            return null;
        }
    }

    private static function asset(string $file): never
    {
        $p = __DIR__ . '/' . $file;
        if (!is_file($p)) {
            http_response_code(404);
            exit;
        }
        $body = (string) file_get_contents($p);
        $etag = '"' . md5($body) . '"';
        header('Content-Type: ' . (str_ends_with($file, '.js') ? 'application/javascript' : 'text/css') . '; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        header('ETag: ' . $etag);
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            exit;
        }
        echo $body;
        exit;
    }

    /** The pretend payment screen (only when the "test" gateway is switched on). */
    private static function testPage(string $token): never
    {
        $gw = Gateways::active();
        $a = preg_match('/^[a-f0-9]{32}$/', $token) ? \App\Core\Database::one('SELECT total, pay_now, method FROM checkout_attempts WHERE token = ?', [$token]) : null;
        if (!$gw || $gw->id() !== 'test' || !$a) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Test payment is not available.';
            exit;
        }
        $amt = '₹' . number_format((int) $a['pay_now'] / 100, 0);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Test payment</title>'
            . '<style>body{margin:0;font-family:system-ui,sans-serif;background:#fdf8f1;color:#1c1410;display:grid;place-items:center;min-height:100vh;padding:16px}'
            . '.b{background:#fff;border-radius:16px;padding:24px;max-width:380px;width:100%;box-shadow:0 2px 14px #0002;text-align:center}'
            . '.t{background:#b42318;color:#fff;border-radius:8px;padding:6px 10px;font-weight:700;font-size:13px;margin-bottom:14px}'
            . 'h1{font-size:34px;margin:6px 0 4px}p{color:#6f6358;margin:0 0 18px}button{display:block;width:100%;border:0;border-radius:12px;padding:14px;font:700 16px system-ui;margin-top:10px;cursor:pointer}'
            . '.ok{background:#0b6b3a;color:#fff}.no{background:#eee;color:#222}</style></head><body><div class="b"><div class="t">TEST PAYMENT - no real money</div>'
            . '<p>You would pay</p><h1>' . htmlspecialchars($amt) . '</h1><p>' . ($a['method'] === 'cod' ? '30% advance for cash on delivery' : 'Online payment') . '</p>'
            . '<button class="ok" id="ok">Pretend payment succeeded</button><button class="no" id="no">Pretend payment failed</button><p id="m" style="margin-top:14px"></p></div>'
            . '<script>function go(r){var m=document.getElementById("m");m.textContent="Please wait...";fetch("/tm-checkout/test-result",{method:"POST",headers:{"Content-Type":"application/json","X-TM-Checkout":"1"},body:JSON.stringify({t:' . json_encode($token) . ',result:r})}).then(function(x){return x.json()}).then(function(j){if(j.url){location.href=j.url}else{m.textContent=j.error||"Error"}}).catch(function(){m.textContent="Error"})}'
            . 'document.getElementById("ok").onclick=function(){go("success")};document.getElementById("no").onclick=function(){go("fail")};</script></body></html>';
        exit;
    }

    /**
     * Easebuzz sends the customer back here (surl / furl) and also calls the webhook. Neither carries our login or header,
     * so the only proof is the signature (hash), which Easebuzz::respond() checks.
     */
    private static function easebuzz(string $method, string $path): never
    {
        $webhook = $path === '/tm-checkout/easebuzz-webhook';
        if ($method !== 'POST' || empty($_POST)) {
            if ($webhook) {
                self::json(['ok' => true]);
            }
            header('Location: /checkout', true, 303);
            exit;
        }
        $r = \App\Services\Easebuzz::respond($_POST);
        if ($webhook) {
            self::json(['ok' => true, 'state' => $r['state']]);
        }
        header('Location: ' . $r['url'], true, 303);
        header('Cache-Control: private, no-store');
        exit;
    }

    // ------------------------------------------------------------------ data

    /** "Add this next": a few products the cart does not have yet. */
    private static function recs(): array
    {
        try {
            $cfg = \App\Services\CartDrawer::load()['config'];
            $ids = array_values(array_unique(array_map('intval', array_column(Cart::json()['items'], 'product_id'))));
            if (self::gelCart($ids)) {      // a shower gel cart: suggest more shower gels, not perfumes
                $in = implode(',', $ids ?: [0]);
                $more = array_map('intval', array_column(Database::all("SELECT id FROM products WHERE status = 'active' AND template_suffix = 'originals'
                    AND title LIKE '%shower gel%' AND title NOT LIKE '%perfume%' AND id NOT IN ($in) ORDER BY units_sold DESC, id LIMIT 24"), 'id'));
                return CartDrawerFront::cardsFor($more, 8);
            }
            return array_slice(CartDrawerFront::upsell($cfg, $ids, false), 0, 8);
        } catch (\Throwable $e) {
            app_log('checkout recs error: ' . $e->getMessage());
            return [];
        }
    }

    /** Every product in the cart is from the shower gel shop (Shopify template "originals"). */
    private static function gelCart(array $ids): bool
    {
        if (!$ids) {
            return false;
        }
        $in = implode(',', array_map('intval', $ids));
        return (int) Database::value("SELECT COUNT(*) FROM products WHERE id IN ($in) AND template_suffix = 'originals'") === count($ids);
    }

    /** POSTs must come from our own pages: custom header + same site. */
    /** OTP at checkout: send the code, check it (logs the number in on this browser), or "Not you?" (forget it here). */
    private static function otp(string $path, array $in): never
    {
        try {
            if ($path === '/tm-checkout/otp-reset') {
                \App\Services\CustomerAuth::logout();
                self::json(['ok' => true]);
            }
            if (Checkout::otpMode() === 'off') {
                self::json(['ok' => false, 'error' => 'OTP is not needed right now. Please refresh the page.'], 409);
            }
            if ($path === '/tm-checkout/otp-send') {
                $r = \App\Services\CustomerAuth::sendCode((string) ($in['phone'] ?? ''));
                self::json(['ok' => true, 'wait' => (int) ($r['wait'] ?? 30)]);
            }
            \App\Services\CustomerAuth::verify((string) ($in['phone'] ?? ''), (string) ($in['code'] ?? ''));
            $phone = \App\Services\CustomerAuth::me()['phone'] ?? '';
            Checkout::lead($phone);
            \App\Services\Segments::linkVisitor((string) ($in['vid'] ?? ''), $phone);   // Customers > Segments: "looked at"
            self::json(['ok' => true, 'phone' => $phone, 'addresses' => Checkout::savedAddresses()]);
        } catch (\App\Api\ApiException $e) {
            self::json(['ok' => false, 'error' => $e->getMessage()], $e->status());
        }
    }

    private static function guardPost(): void
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $okOrigin = $origin === '' || strtolower((string) parse_url($origin, PHP_URL_HOST) . ((($p = parse_url($origin, PHP_URL_PORT)) ? ':' . $p : ''))) === $host;
        if (($_SERVER['HTTP_X_TM_CHECKOUT'] ?? '') !== '1' || !$okOrigin) {
            self::json(['ok' => false, 'error' => 'Please refresh the page and try again.'], 403);
        }
    }

    private static function body(): array
    {
        $j = json_decode((string) file_get_contents('php://input'), true);
        return is_array($j) ? $j : [];
    }

    private static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}