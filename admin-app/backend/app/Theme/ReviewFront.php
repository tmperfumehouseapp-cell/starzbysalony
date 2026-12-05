<?php
/**
 * ReviewFront: the small JSON addresses behind "Write a review" (product page) and the personal review link (/r/CODE).
 *
 *   GET  /tm-review/state?handle=X       logged in (OTP, 30 days)? name, bought it, my old review
 *   POST /tm-review/submit               {handle, rating, title, body, photos[]}   (needs the OTP login)
 *   GET  /tm-review/link?c=CODE          the order of a personal link: first name + its perfumes
 *   POST /tm-review/link                 {code, reviews: [{product_id, rating, title, body, photos[]}]}
 *
 * The OTP itself is the same as "My account": POST /tm-account/otp and /tm-account/verify.
 * POSTs must be JSON from this same website. Nothing here is ever cached.
 */

declare(strict_types=1);

namespace App\Theme;

use App\Api\ApiException;
use App\Core\Cache;
use App\Core\Database;
use App\Services\Reviews;

final class ReviewFront
{
    private const MAX_BODY = 8_000_000;      // up to 6 small photos (the page makes them small before sending)

    public static function handle(string $method, string $path): never
    {
        Cache::skipPage();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex');
        try {
            $action = substr($path, strlen('/tm-review/'));
            $post = $method === 'POST';
            if ($post) {
                self::sameSite();
            }
            $in = $post ? self::body() : [];
            $data = match (true) {
                $action === 'state' && !$post => Reviews::formState((int) Database::value("SELECT id FROM products WHERE handle = ? AND status = 'active'", [strtolower((string) ($_GET['handle'] ?? ''))])),
                $action === 'submit' && $post => Reviews::submitForm($in),
                $action === 'link' && !$post => Reviews::linkPage((string) ($_GET['c'] ?? '')),
                $action === 'link' && $post => Reviews::submitLink($in),
                default => throw new ApiException('Not found.', 404),
            };
            self::send(200, ['ok' => true, 'data' => $data]);
        } catch (ApiException $e) {
            self::send($e->status(), ['ok' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            app_log('Review ' . $path . ': ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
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
        $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($raw) > self::MAX_BODY) {
            throw new ApiException('The photos are too big. Please send fewer photos.', 413);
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
