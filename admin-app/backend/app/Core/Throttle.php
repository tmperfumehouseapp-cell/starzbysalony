<?php
/**
 * Throttle: "at most N tries per X minutes" for things people could guess by trying many times (coupon codes ...).
 *
 *   if (Throttle::blocked('coupon', 15, 600)) { ...refuse... }      // checks the visitor's network
 *   Throttle::hit('coupon');                                        // after a wrong try
 *
 * Table creates itself the first time. Old rows are cleared now and then.
 */

declare(strict_types=1);

namespace App\Core;

final class Throttle
{
    private static function key(string $what, ?string $who): string
    {
        return substr($what . '|' . ($who ?? client_ip_bucket()), 0, 120);
    }

    public static function blocked(string $what, int $max, int $seconds, ?string $who = null): bool
    {
        try {
            return (int) Database::value('SELECT COUNT(*) FROM throttle_hits WHERE k = ? AND created_at > NOW() - INTERVAL ? SECOND', [self::key($what, $who), $seconds]) >= $max;
        } catch (\Throwable) {
            return false;               // table not made yet: nothing counted yet
        }
    }

    public static function hit(string $what, ?string $who = null): void
    {
        $row = ['k' => self::key($what, $who)];
        try {
            Database::insert('throttle_hits', $row);
        } catch (\Throwable) {
            Database::execute("CREATE TABLE IF NOT EXISTS throttle_hits (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, k VARCHAR(120) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id), KEY idx_th_k (k, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Database::insert('throttle_hits', $row);
        }
        if (random_int(1, 100) === 1) {
            Database::execute('DELETE FROM throttle_hits WHERE created_at < NOW() - INTERVAL 1 DAY');
        }
    }
}
