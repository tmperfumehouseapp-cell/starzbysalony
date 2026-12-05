<?php
/**
 * Secret: encrypts passwords of other services (Shiprocket ...) before they are saved in the database.
 *
 * The encryption key is a random file in backend/storage/keys/ (created the first time, readable only by the site).
 * storage/ is never sent by the deploy and never in GitHub, so a copy of the database alone cannot be read.
 */

declare(strict_types=1);

namespace App\Core;

final class Secret
{
    private static ?string $key = null;

    private static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $dir = STORAGE_PATH . '/keys';
        $file = $dir . '/secret.key';
        if (!is_file($file)) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            $tmp = $file . '.' . bin2hex(random_bytes(4));
            file_put_contents($tmp, random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
            @chmod($tmp, 0600);
            if (!@rename($tmp, $file) || !is_file($file)) {       // another request made it at the same moment: use theirs
                @unlink($tmp);
            }
        }
        $k = (string) file_get_contents($file);
        if (strlen($k) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('The secret key file is damaged: ' . $file);
        }
        return self::$key = $k;
    }

    /** A separate key for fingerprints (HMAC), made from the same secret file. */
    public static function hmacKey(): string
    {
        return hash_hmac('sha256', 'tm-hmac-v1', self::key(), true);
    }

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    /** '' when the text is empty or cannot be opened (for example the key file was replaced). */
    public static function decrypt(string $box): string
    {
        if (!str_starts_with($box, 'v1:')) {
            return '';
        }
        $raw = base64_decode(substr($box, 3), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $out = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::key());
        return $out === false ? '' : $out;
    }
}
