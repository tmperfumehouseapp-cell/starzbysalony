<?php
/**
 * ShopifyClient: read-only access to the Shopify Admin GraphQL API.
 *
 * Credentials come ONLY from config/config.php ('shopify' block). Two ways to log in:
 *   1. 'access_token'  -> a token that starts with shpat_  (old custom app)
 *   2. 'client_id' + 'client_secret' -> Dev Dashboard app; a 24-hour token is fetched
 *      automatically and cached in storage/cache (never printed, never logged).
 *
 * This class only READS from Shopify. It never changes anything in your Shopify store
 * (the one write-style call, bulkOperationRunQuery, only asks Shopify to prepare an export file).
 */

declare(strict_types=1);

namespace App\Services;

final class ShopifyClient
{
    private string $shop;
    private string $base;
    private string $version;
    private ?string $token = null;

    public function __construct()
    {
        $shop = trim((string) config('shopify.shop', ''));
        if ($shop === '' || !preg_match('/^[a-z0-9][a-z0-9\-]*\.myshopify\.com$/i', $shop)) {
            // base_url override is allowed only for automated tests
            if (config('shopify.base_url') === null) {
                throw new \RuntimeException('Shopify is not set up: add the "shopify" block to config/config.php (shop must look like yourstore.myshopify.com).');
            }
        }
        $this->shop    = $shop;
        $this->base    = rtrim((string) config('shopify.base_url', 'https://' . $shop), '/');
        $this->version = (string) config('shopify.api_version', '2026-10');
    }

    public function isConfigured(): bool
    {
        return (string) config('shopify.access_token', '') !== ''
            || ((string) config('shopify.client_id', '') !== '' && (string) config('shopify.client_secret', '') !== '');
    }

    /**
     * Run a GraphQL query. Returns the "data" array. Throws on any error
     * (messages never contain the token or secret).
     */
    public function graphql(string $query, array $variables = [], int $retry = 0): array
    {
        $res = $this->http('POST', '/admin/api/' . $this->version . '/graphql.json', [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Shopify-Access-Token: ' . $this->token(),
        ], json_encode(['query' => $query, 'variables' => (object) $variables], JSON_UNESCAPED_UNICODE));

        if ($res['status'] === 429 || $res['status'] >= 500) {
            if ($retry < 4) {
                sleep(2 + $retry * 2);
                return $this->graphql($query, $variables, $retry + 1);
            }
        }
        if ($res['status'] === 401 || $res['status'] === 403) {
            $this->forgetToken();
            throw new \RuntimeException('Shopify refused the login (HTTP ' . $res['status'] . '). Check the token/secret in config/config.php and that the app is installed on the store with the read scopes.');
        }
        if ($res['status'] !== 200) {
            throw new \RuntimeException('Shopify answered HTTP ' . $res['status'] . '.');
        }

        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            throw new \RuntimeException('Shopify sent a reply that is not JSON.');
        }
        if (!empty($json['errors'])) {
            // THROTTLED -> wait and retry
            $codes = json_encode($json['errors']);
            if (str_contains((string) $codes, 'THROTTLED') && $retry < 6) {
                sleep(2 + $retry);
                return $this->graphql($query, $variables, $retry + 1);
            }
            throw new \RuntimeException('Shopify GraphQL error: ' . $this->clip($codes));
        }
        return $json['data'] ?? [];
    }

    /** Download a (big) file straight to disk. Used for the bulk export file. */
    public function download(string $url, string $toFile): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $okHost = $host !== '' && (
            str_ends_with($host, '.shopify.com') || str_ends_with($host, '.googleapis.com')
            || in_array($host, (array) config('shopify.download_hosts', []), true)
        );
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' && !in_array($host, (array) config('shopify.download_hosts', []), true)) {
            throw new \RuntimeException('Refusing to download from a non-HTTPS address.');
        }
        if (!$okHost) {
            throw new \RuntimeException('Refusing to download from an unexpected host.');
        }

        $tmp = $toFile . '.part';
        $fh  = fopen($tmp, 'wb');
        if ($fh === false) {
            throw new \RuntimeException('Cannot write to ' . dirname($toFile));
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fh,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 600,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $ok   = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($fh);

        if ($ok === false || $code !== 200) {
            @unlink($tmp);
            throw new \RuntimeException('Could not download the export file (HTTP ' . $code . ').');
        }
        rename($tmp, $toFile);
    }

    // ------------------------------------------------------------------
    // Token handling
    // ------------------------------------------------------------------

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        $static = (string) config('shopify.access_token', '');
        if ($static !== '') {
            return $this->token = $static;
        }

        $cacheFile = STORAGE_PATH . '/cache/shopify_token.json';
        if (is_file($cacheFile)) {
            $c = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($c) && !empty($c['token']) && ($c['expires'] ?? 0) > time() + 120) {
                return $this->token = (string) $c['token'];
            }
        }

        $id     = (string) config('shopify.client_id', '');
        $secret = (string) config('shopify.client_secret', '');
        if ($id === '' || $secret === '') {
            throw new \RuntimeException('Shopify login missing: set access_token, or client_id + client_secret, in config/config.php.');
        }

        $res = $this->http('POST', '/admin/oauth/access_token', [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ], http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => $id,
            'client_secret' => $secret,
        ]));

        $json = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($json) || empty($json['access_token'])) {
            throw new \RuntimeException('Shopify did not give a token (HTTP ' . $res['status'] . '). Check client_id / client_secret, that the app is installed on this store, and that both belong to the same organization.');
        }

        $ttl = (int) ($json['expires_in'] ?? 86399);
        if (!is_dir(dirname($cacheFile))) {
            @mkdir(dirname($cacheFile), 0775, true);
        }
        @file_put_contents($cacheFile, json_encode(['token' => $json['access_token'], 'expires' => time() + $ttl]), LOCK_EX);
        @chmod($cacheFile, 0600);

        return $this->token = (string) $json['access_token'];
    }

    private function forgetToken(): void
    {
        $this->token = null;
        @unlink(STORAGE_PATH . '/cache/shopify_token.json');
    }

    // ------------------------------------------------------------------

    /** @return array{status:int, body:string} */
    private function http(string $method, string $path, array $headers, string $body): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $out = curl_exec($ch);
        if ($out === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('Could not reach Shopify: ' . $err);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $out];
    }

    private function clip(string $s): string
    {
        return mb_substr($s, 0, 600);
    }
}
