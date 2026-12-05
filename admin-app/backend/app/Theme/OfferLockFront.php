<?php
/**
 * "Login to check" endpoints for the product page (store/js/offer-lock.js):
 *   GET  /tm-offer/state?h=HANDLE           {lock, pct, phone, consent}
 *   POST /tm-offer/event   {e: saw|tap, h}
 *   POST /tm-offer/otp     {phone, h}       send the login code (the same OTP as My account / checkout)
 *   POST /tm-offer/verify  {phone, code, h} check it: logged in for 30 days, offer unlocked everywhere
 * POSTs need the X-TM-Offer header and a same-site origin. Answers are JSON, never cached.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Api\ApiException;
use App\Services\OfferLock;

final class OfferLockFront
{
    public static function handle(string $method, string $path): never
    {
        try {
            $h = strtolower(preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) ($_GET['h'] ?? '')) ?? '');
            if ($method === 'GET' && $path === '/tm-offer/state') {
                self::json(OfferLock::state($h));
            }
            if ($method !== 'POST' || !in_array($path, ['/tm-offer/event', '/tm-offer/otp', '/tm-offer/verify'], true)) {
                self::json(['ok' => false, 'error' => 'Not found'], 404);
            }
            self::guard();
            $in = json_decode((string) file_get_contents('php://input', false, null, 0, 4096), true);
            $in = is_array($in) ? $in : [];
            $h = strtolower(preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) ($in['h'] ?? '')) ?? '');
            if ($path === '/tm-offer/event') {
                OfferLock::event((string) ($in['e'] ?? ''), $h);
                self::json(['ok' => true]);
            }
            if (!OfferLock::appliesTo($h)) {
                self::json(['ok' => false, 'error' => 'This offer is open already. Please refresh the page.'], 409);
            }
            if ($path === '/tm-offer/otp') {
                $r = OfferLock::sendCode((string) ($in['phone'] ?? ''), $h);
                self::json(['ok' => true, 'wait' => (int) ($r['wait'] ?? 30)]);
            }
            $r = OfferLock::verify((string) ($in['phone'] ?? ''), (string) ($in['code'] ?? ''), $h);
            \App\Services\Segments::linkVisitor((string) ($in['vid'] ?? ''), (string) ($in['phone'] ?? ''));   // Customers > Segments: "looked at"
            self::json($r);
        } catch (ApiException $e) {
            self::json(['ok' => false, 'error' => $e->getMessage()], $e->status());
        } catch (\Throwable $e) {
            app_log('offer lock: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            self::json(['ok' => false, 'error' => 'Something went wrong. Please try again.'], 500);
        }
    }

    private static function guard(): void
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $ok = $origin === '' || strtolower((string) parse_url($origin, PHP_URL_HOST) . ((($p = parse_url($origin, PHP_URL_PORT)) ? ':' . $p : ''))) === $host;
        if (($_SERVER['HTTP_X_TM_OFFER'] ?? '') !== '1' || !$ok) {
            self::json(['ok' => false, 'error' => 'Please refresh the page and try again.'], 403);
        }
    }

    private static function json(array $d, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
