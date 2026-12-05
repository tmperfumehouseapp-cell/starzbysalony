<?php
/**
 * AccountFront: the small JSON addresses behind the "My account" page (/account).
 *
 *   POST /tm-account/otp       {phone}          send the login code
 *   POST /tm-account/verify    {phone, code}    check it, log in (sets the tm_cust cookie)
 *   GET  /tm-account/me                         profile + order history (401 when not logged in)
 *   POST /tm-account/profile   {first_name, last_name, email}
 *   POST /tm-account/logout    {everywhere?}
 *
 * POSTs must be JSON from this same website (another website cannot make a visitor's browser call them).
 * Nothing here is ever cached.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Api\ApiException;
use App\Core\Cache;
use App\Services\CustomerAuth;

final class AccountFront
{
    public static function handle(string $method, string $path): never
    {
        Cache::skipPage();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex');
        try {
            $action = substr($path, strlen('/tm-account/'));
            $post = $method === 'POST';
            if ($post) {
                self::sameSite();
            }
            $in = $post ? self::body() : [];
            $data = match (true) {
                $action === 'otp' && $post => CustomerAuth::sendCode((string) ($in['phone'] ?? '')),
                $action === 'verify' && $post => (function () use ($in): array {
                    $r = CustomerAuth::verify((string) ($in['phone'] ?? ''), (string) ($in['code'] ?? '')) + CustomerAuth::account();
                    \App\Services\Segments::linkVisitor((string) ($in['vid'] ?? ''), (string) ($in['phone'] ?? ''));   // Customers > Segments: "looked at"
                    return $r;
                })(),
                $action === 'me' && $method === 'GET' => CustomerAuth::account(),
                $action === 'profile' && $post => CustomerAuth::saveProfile($in),
                $action === 'logout' && $post => (function () use ($in): array {
                    CustomerAuth::logout(filter_var($in['everywhere'] ?? false, FILTER_VALIDATE_BOOLEAN));
                    return ['ok' => true];
                })(),
                default => throw new ApiException('Not found.', 404),
            };
            self::send(200, ['ok' => true, 'data' => $data]);
        } catch (ApiException $e) {
            // the page also needs to know whether login by OTP is switched on (to show the form or a "coming soon" note)
            self::send($e->status(), ['ok' => false, 'error' => $e->getMessage(), 'login_open' => CustomerAuth::enabled() && \App\Services\Sms::ready()]);
        } catch (\Throwable $e) {
            app_log('Account ' . $path . ': ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            self::send(500, ['ok' => false, 'error' => 'Something went wrong. Please try again.']);
        }
    }

    /** Only JSON posts from this website. */
    private static function sameSite(): void
    {
        if (!str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
            throw new ApiException('Blocked.', 415);
        }
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '') {
            $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
            $port = parse_url($origin, PHP_URL_PORT);
            if ($host . ($port ? ':' . $port : '') !== strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''))) {
                throw new ApiException('Blocked.', 403);
            }
        }
        if (strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin')) === 'cross-site') {
            throw new ApiException('Blocked.', 403);
        }
    }

    private static function body(): array
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, 10_001);
        if (strlen($raw) > 10_000) {
            throw new ApiException('Too large.', 413);
        }
        $j = json_decode($raw, true);
        return is_array($j) ? $j : [];
    }

    private static function send(int $code, array $body): never
    {
        http_response_code($code);
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
