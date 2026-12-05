<?php
/**
 * Trusted devices for the admin login.
 *   - Every browser gets a long random "device" cookie (tm_dev). The database keeps only its SHA-256.
 *   - Right password on a trusted device: logged in. On a new device: "waiting for owner approval".
 *   - The owner approves / blocks / removes devices in Settings > Devices. Removing one logs it out at once.
 *   - The owner's very first device is trusted by itself (nothing to approve it from yet). After that, a new
 *     device of the owner needs another trusted device or one of the 10 backup codes.
 *   - A device not used for 90 days needs approval again.
 *   - Team code (optional): config 'admin.team_code_hash' = sha256('team|' . CODE) (CODE in capitals, letters and
 *     digits only). Anyone who knows it can trust their own new device with it (password still needed first).
 *     It works many times. Every use is written on the device ("team code") in Settings > Devices.
 * Switch off with config 'admin.trusted_devices' => false.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class AdminDevices
{
    public const COOKIE = 'tm_dev';
    private const IDLE_DAYS = 90;
    private const CODES = 10;

    private static bool $ensured = false;

    public static function on(): bool
    {
        return (bool) config('admin.trusted_devices', true);
    }

    public static function ensure(): void
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        Database::execute("CREATE TABLE IF NOT EXISTS admin_devices (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            label VARCHAR(120) NOT NULL DEFAULT '',
            ip VARCHAR(45) NOT NULL DEFAULT '',
            status ENUM('pending','trusted','blocked') NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            decided_at DATETIME NULL,
            decided_by VARCHAR(190) NOT NULL DEFAULT '',
            last_seen_at DATETIME NULL,
            PRIMARY KEY (id), UNIQUE KEY uq_ad_user_token (user_id, token_hash), KEY idx_ad_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        Database::execute("CREATE TABLE IF NOT EXISTS admin_backup_codes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            code_hash CHAR(64) NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id), KEY idx_abc_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    // ------------------------------------------------------------ this browser

    /** This browser's device token (made and saved in a cookie the first time). */
    private static function token(): string
    {
        $t = (string) ($_COOKIE[self::COOKIE] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $t)) {
            $t = bin2hex(random_bytes(32));
            $_COOKIE[self::COOKIE] = $t;
            if (!headers_sent()) {
                $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
                setcookie(self::COOKIE, $t, ['expires' => time() + 400 * 86400, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
            }
        }
        return $t;
    }

    private static function hash(string $t): string
    {
        return hash('sha256', 'dev|' . $t);
    }

    /**
     * Right password given: may this browser log in?
     * @return array{state:string,id:int} state: trusted | pending | blocked
     */
    public static function check(array $user): array
    {
        self::ensure();
        $uid = (int) $user['id'];
        $h = self::hash(self::token());
        $row = Database::one('SELECT * FROM admin_devices WHERE user_id = ? AND token_hash = ?', [$uid, $h]);
        $label = ActivityLog::device((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $ip = mb_substr(client_ip(), 0, 45);
        if ($row && $row['status'] === 'trusted' && $row['last_seen_at'] !== null && strtotime((string) $row['last_seen_at']) < time() - self::IDLE_DAYS * 86400) {
            Database::execute("UPDATE admin_devices SET status = 'pending', decided_at = NULL, decided_by = '' WHERE id = ?", [(int) $row['id']]);
            $row['status'] = 'pending';
        }
        if (!$row) {
            // the owner's very first device: nothing to approve it from yet
            $first = ($user['role'] ?? '') === 'owner' && !(int) Database::value('SELECT COUNT(*) FROM admin_devices WHERE user_id = ?', [$uid]);
            $id = Database::insert('admin_devices', [
                'user_id' => $uid, 'token_hash' => $h, 'label' => $label, 'ip' => $ip, 'status' => $first ? 'trusted' : 'pending',
                'decided_at' => $first ? date('Y-m-d H:i:s') : null, 'decided_by' => $first ? 'first device' : '',
            ]);
            return ['state' => $first ? 'trusted' : 'pending', 'id' => $id];
        }
        Database::execute('UPDATE admin_devices SET label = ?, ip = ? WHERE id = ?', [$label, $ip, (int) $row['id']]);
        return ['state' => (string) $row['status'], 'id' => (int) $row['id']];
    }

    /** Called on every admin request: is the device of this login still trusted? */
    public static function stillTrusted(int $uid, int $devId): bool
    {
        if ($devId <= 0) {
            return false;
        }
        try {
            $r = Database::one('SELECT status, last_seen_at FROM admin_devices WHERE id = ? AND user_id = ?', [$devId, $uid]);
        } catch (\Throwable) {
            return false;
        }
        if (!$r || $r['status'] !== 'trusted') {
            return false;
        }
        if ($r['last_seen_at'] === null || strtotime((string) $r['last_seen_at']) < time() - 3600) {
            Database::execute('UPDATE admin_devices SET last_seen_at = NOW() WHERE id = ?', [$devId]);
        }
        return true;
    }

    public static function state(int $devId): string
    {
        self::ensure();
        return (string) (Database::value('SELECT status FROM admin_devices WHERE id = ?', [$devId]) ?: 'gone');
    }

    /** Is a team code set in config.php? */
    public static function teamCodeOn(): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', (string) config('admin.team_code_hash', '')) === 1;
    }

    /** Owner on a new device: one backup code trusts it. Each code works once. Or the team code (anyone, many times). */
    public static function useCode(int $uid, int $devId, string $code, bool $owner = true): bool
    {
        self::ensure();
        $c = strtoupper(preg_replace('/[^a-z0-9]/i', '', $code) ?? '');
        if ($c !== '' && self::teamCodeOn() && hash_equals((string) config('admin.team_code_hash'), hash('sha256', 'team|' . $c))) {
            self::decide($devId, 'trusted', 'team code');
            return true;
        }
        if (!$owner || strlen($c) !== 10) {
            return false;
        }
        $id = (int) Database::value('SELECT id FROM admin_backup_codes WHERE user_id = ? AND code_hash = ? AND used_at IS NULL', [$uid, hash('sha256', 'code|' . $c)]);
        if (!$id || !Database::execute('UPDATE admin_backup_codes SET used_at = NOW() WHERE id = ? AND used_at IS NULL', [$id])) {
            return false;
        }
        self::decide($devId, 'trusted', 'backup code');
        return true;
    }

    // ------------------------------------------------------------ the owner's page

    public static function decide(int $devId, string $status, string $by): void
    {
        self::ensure();
        if (!in_array($status, ['trusted', 'blocked'], true)) {
            throw new ApiException('Unknown choice.', 422);
        }
        if (!Database::execute('UPDATE admin_devices SET status = ?, decided_at = NOW(), decided_by = ?, last_seen_at = IF(? = \'trusted\', NOW(), last_seen_at) WHERE id = ?',
            [$status, mb_substr($by, 0, 190), $status, $devId])) {
            if (!Database::value('SELECT id FROM admin_devices WHERE id = ?', [$devId])) {
                throw new ApiException('This device is not in the list any more. Reload the page.', 404);
            }
        }
    }

    public static function remove(int $devId, int $myDev): void
    {
        self::ensure();
        if ($devId === $myDev) {
            throw new ApiException('This is the device you are using now. Remove it from another device, or log out.', 422);
        }
        Database::execute('DELETE FROM admin_devices WHERE id = ?', [$devId]);
    }

    public static function pendingCount(): int
    {
        try {
            self::ensure();
            return (int) Database::value("SELECT COUNT(*) FROM admin_devices WHERE status = 'pending'");
        } catch (\Throwable) {
            return 0;
        }
    }

    public static function list(int $ownerId, int $myDev): array
    {
        self::ensure();
        $rows = Database::all("SELECT d.*, u.name, u.email, u.role FROM admin_devices d JOIN admin_users u ON u.id = d.user_id
            ORDER BY FIELD(d.status, 'pending', 'trusted', 'blocked'), COALESCE(d.last_seen_at, d.created_at) DESC LIMIT 500");
        return [
            'devices' => array_map(static fn($r) => [
                'id' => (int) $r['id'], 'person' => (string) ($r['name'] ?: $r['email']), 'role' => (string) $r['role'],
                'label' => (string) $r['label'], 'ip' => (string) $r['ip'], 'status' => (string) $r['status'],
                'asked' => (string) $r['created_at'], 'lastSeen' => $r['last_seen_at'], 'decidedBy' => (string) $r['decided_by'],
                'mine' => (int) $r['id'] === $myDev,
            ], $rows),
            'codesLeft' => (int) Database::value('SELECT COUNT(*) FROM admin_backup_codes WHERE user_id = ? AND used_at IS NULL', [$ownerId]),
            'idleDays' => self::IDLE_DAYS,
        ];
    }

    /** New backup codes for the owner (the old ones stop working). Shown once. @return string[] */
    public static function newCodes(int $uid): array
    {
        self::ensure();
        $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codes = [];
        Database::transaction(static function () use ($uid, $abc, &$codes): void {
            Database::execute('DELETE FROM admin_backup_codes WHERE user_id = ?', [$uid]);
            for ($i = 0; $i < self::CODES; $i++) {
                $c = '';
                for ($k = 0; $k < 10; $k++) {
                    $c .= $abc[random_int(0, strlen($abc) - 1)];
                }
                Database::insert('admin_backup_codes', ['user_id' => $uid, 'code_hash' => hash('sha256', 'code|' . $c)]);
                $codes[] = substr($c, 0, 5) . '-' . substr($c, 5);
            }
        });
        return $codes;
    }
}
