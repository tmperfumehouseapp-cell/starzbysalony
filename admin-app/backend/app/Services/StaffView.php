<?php
/**
 * StaffView (owner, 2 Dec 2026): a link for the sales team. Opening it once on a phone marks that phone (cookie tm_staff),
 * and the website then shows no popups there (and does not count the visits in Analytics). No login needed.
 *   /tm-staff?k=CODE  -> popups off on this phone        /tm-staff?off=1 -> popups on again
 * The code is in the setting "staff.view.code" (Admin > Online Store > Popup timing shows the link; "Make a new link" changes it).
 * Pages are cached for everyone, so the popups are hidden in the browser: HEAD below is put in every page.
 */

declare(strict_types=1);

namespace App\Services;

final class StaffView
{
    private const KEY = 'staff.view.code';

    /** Put in the <head> of every page: marks <html class="tm-staff"> on a staff phone and hides the popups there (the combo page popup stays on: owner, 4 Dec 2026). */
    public const HEAD = '<script>try{if(/(^|;\s*)tm_staff=[a-z0-9]+/.test(document.cookie)){document.documentElement.classList.add("tm-staff")}}catch(e){}</script>'
        . '<style>html.tm-staff #custom-popup1,html.tm-staff #custom-popupC,html.tm-staff #popup-overlay,html.tm-staff #popup-overlayC,html.tm-staff .popup-overlay,'
        . 'html.tm-staff .custom-popup,html.tm-staff #tmphSecondaryOverlay,html.tm-staff #tmphPPOverlay,html.tm-staff #tmphPP2Overlay,'
        . 'html.tm-staff #soldPopup{display:none!important}html.tm-staff body{overflow:auto!important}</style>';

    public static function code(): string
    {
        $c = Orders::get(self::KEY, '');
        if (!preg_match('/^[a-z0-9]{10}$/', $c)) {
            $c = self::newCode();
        }
        return $c;
    }

    /** The cookie value: made from the code, so it cannot be guessed (and a new link ends it on old phones). */
    private static function mark(): string
    {
        return substr(hash_hmac('sha256', 'tm-staff', self::code()), 0, 24);
    }

    /** True on a phone that opened the sales team link (used by the checkout: test payments on staff phones). */
    public static function isStaff(): bool
    {
        $c = (string) ($_COOKIE['tm_staff'] ?? '');
        return $c !== '' && hash_equals(self::mark(), $c);
    }

    public static function newCode(): string
    {
        $c = substr(str_replace(['+', '/', '='], '', strtolower(base64_encode(random_bytes(12)))), 0, 10);
        $c = preg_replace('/[^a-z0-9]/', 'x', str_pad($c, 10, 'x')) ?? 'xxxxxxxxxx';
        Orders::set(self::KEY, $c);
        return $c;
    }

    /** @return array{on:string, off:string} the two links */
    public static function links(): array
    {
        $base = rtrim((string) config('app.url', ''), '/') ?: 'https://tmperfumehouse.com';
        return ['on' => $base . '/tm-staff?k=' . self::code(), 'off' => $base . '/tm-staff?off=1'];
    }

    /** Answers /tm-staff. Returns false for any other address. */
    public static function handle(string $method, string $path): bool
    {
        if ($path !== '/tm-staff' || !in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        header('Cache-Control: no-store');
        if (isset($_GET['off'])) {
            setcookie('tm_staff', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => $secure, 'samesite' => 'Lax']);
        } elseif (hash_equals(self::code(), (string) ($_GET['k'] ?? ''))) {
            setcookie('tm_staff', self::mark(), ['expires' => time() + 400 * 86400, 'path' => '/', 'secure' => $secure, 'samesite' => 'Lax']);
        }
        header('Location: /', true, 302);
        exit;
    }
}
