<?php
/**
 * Auth: admin login session, CSRF protection, flash messages, login rate limit.
 *
 *   Auth::start();                       // call once per admin request
 *   Auth::check();                       // is someone logged in?
 *   Auth::user();                        // ['id','name','email','role'] or null
 *   Auth::attempt($email, $password);    // null on success, or an error message
 *   Auth::csrfField();                   // <input type="hidden" ...> inside every admin form
 *   Auth::requireCsrf();                 // call at the top of every admin POST handler
 */

declare(strict_types=1);

namespace App\Core;

final class Auth
{
    private const MAX_FAILS   = 8;      // wrong passwords allowed ...
    private const LOCK_SECS   = 900;    // ... per 15 minutes per IP
    private const SESSION_TTL = 43200;  // stay logged in up to 12 hours

    private static ?array $user = null;
    private static bool $userLoaded = false;

    // ---------------------------------------------------------------- session

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $dir = STORAGE_PATH . '/sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }

        ini_set('session.gc_maxlifetime', (string) self::SESSION_TTL);
        session_name('tm_sess');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => self::sameSite(),
        ]);
        session_start();

        // Idle too long -> logged out
        if (isset($_SESSION['last_seen']) && time() - (int) $_SESSION['last_seen'] > self::SESSION_TTL) {
            self::logout();
            session_start();
        }
        $_SESSION['last_seen'] = time();
    }

    /** 'None' only while testing from an allowed outside address (config cors.origins) over https. Otherwise 'Lax'. */
    private static function sameSite(): string
    {
        return !empty(config('cors.origins', [])) && self::isHttps() ? 'None' : 'Lax';
    }

    private static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    // ------------------------------------------------------------------ login

    public static function check(): bool
    {
        return self::user() !== null;
    }

    /** @return array{id:int,name:string,email:string,role:string,preset:string,permissions:array,active:bool}|null */
    public static function user(): ?array
    {
        if (self::$userLoaded) {
            return self::$user;
        }
        self::$userLoaded = true;

        $id = (int) ($_SESSION['admin_id'] ?? 0);
        if ($id > 0) {
            $row = self::loadRow('id = ?', [$id]);
            // a new password (reset by the owner) ends every older login of that person
            $pwOk = $row !== null && (!isset($_SESSION['pw']) || hash_equals((string) $_SESSION['pw'], self::pwMark((string) $row['password_hash'])));
            $devOk = !\App\Services\AdminDevices::on() || ($row !== null && \App\Services\AdminDevices::stillTrusted($id, (int) ($_SESSION['dev'] ?? 0)));
            self::$user = ($row !== null && (int) ($row['active'] ?? 1) === 1 && $pwOk && $devOk) ? Access::shape($row) : null;
            if (self::$user === null) {
                unset($_SESSION['admin_id']);
            }
        }
        return self::$user;
    }

    /** One admin_users row; adds the access columns on first use if the table is older. */
    private static function loadRow(string $where, array $params): ?array
    {
        $sql = 'SELECT id, name, email, role, permissions, preset, active, password_hash FROM admin_users WHERE ' . $where;
        try {
            return Database::one($sql, $params);
        } catch (\Throwable) {
            Access::ensure();
            return Database::one($sql, $params);
        }
    }

    /** Writes one login try down (table made the first time). */
    private static function failNote(string $ip, string $who): int
    {
        $row = ['ip' => $ip, 'who' => $who];
        try {
            $id = Database::insert('admin_login_fails', $row);
        } catch (\Throwable) {
            Database::execute("CREATE TABLE IF NOT EXISTS admin_login_fails (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, ip VARCHAR(45) NOT NULL, who CHAR(64) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id), KEY idx_alf_ip (ip, created_at), KEY idx_alf_who (who, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $id = Database::insert('admin_login_fails', $row);
        }
        if (random_int(1, 50) === 1) {
            Database::execute('DELETE FROM admin_login_fails WHERE created_at < NOW() - INTERVAL 1 DAY');
        }
        return $id;
    }

    /** Returns null when login worked, otherwise the error text to show. */
    public static function attempt(string $email, string $password): ?string
    {
        // Wrong passwords are counted in the database: 8 per 15 minutes per network, 10 per hour per account.
        // The try is written down BEFORE the password is checked, so 100 tries sent at the same moment all count.
        $email = strtolower(trim($email));
        $ip = substr(client_ip_bucket(), 0, 45);
        $who = hash('sha256', $email);
        $failId = self::failNote($ip, $who);
        $byIp = (int) Database::value('SELECT COUNT(*) FROM admin_login_fails WHERE ip = ? AND created_at > NOW() - INTERVAL 15 MINUTE', [$ip]);
        $byEmail = (int) Database::value('SELECT COUNT(*) FROM admin_login_fails WHERE who = ? AND created_at > NOW() - INTERVAL 1 HOUR', [$who]);
        if ($byIp > self::MAX_FAILS || $byEmail > 10) {
            Database::execute('DELETE FROM admin_login_fails WHERE id = ?', [$failId]);      // a blocked try checks no password: it must not make the wait longer
            app_log('Admin login blocked (too many tries) for ' . ($byEmail > 10 ? 'account ' . substr($who, 0, 8) : 'network ' . $ip));
            return $byEmail > 10 ? 'Too many wrong passwords for this account. Please wait an hour without trying (or the owner can run "Admin unlock" in GitHub Actions), then try again carefully.' : 'Too many wrong attempts. Please wait 15 minutes and try again.';
        }

        $row = $email === '' ? null : Database::one('SELECT * FROM admin_users WHERE email = ?', [$email]);
        $off = $row !== null && array_key_exists('active', $row) && (int) $row['active'] === 0;

        // Always run a hash check so timing does not reveal whether the email exists
        $hash = $row['password_hash'] ?? '$2y$10$CY9gO8asBeHZUS8vdewTj.K5xerjdbrb25/aXYMMSdZ32OzPfampe';
        $ok = password_verify($password, $hash) && $row !== null;

        if ($ok && $off) {
            return 'This account is switched off. Ask the owner.';
        }
        if (!$ok) {
            return 'Email or password is not correct.';
        }

        Database::execute('DELETE FROM admin_login_fails WHERE id = ? OR who = ?', [$failId, $who]);       // right password: this try does not count

        // trusted devices: a new phone / laptop waits for the owner's approval (Settings > Devices)
        $dev = 0;
        if (\App\Services\AdminDevices::on()) {
            $d = \App\Services\AdminDevices::check($row);
            if ($d['state'] === 'blocked') {
                return 'The owner has blocked this device. Ask the owner.';
            }
            if ($d['state'] === 'pending') {
                $_SESSION['pending_dev'] = ['uid' => (int) $row['id'], 'dev' => $d['id'], 'at' => time(), 'tries' => 0];
                return null;                    // password right, but not logged in yet: see pending()
            }
            $dev = $d['id'];
        }
        self::loginAs((int) $row['id']);
        $_SESSION['dev'] = $dev;
        Database::execute('UPDATE admin_users SET last_login_at = NOW() WHERE id = ?', [$row['id']]);
        return null;
    }

    /** A login waiting for the owner to approve this device: ['uid','dev','at','tries'] or null (gone after 1 hour). */
    public static function pending(): ?array
    {
        $p = $_SESSION['pending_dev'] ?? null;
        if (!is_array($p) || time() - (int) ($p['at'] ?? 0) > 3600) {
            unset($_SESSION['pending_dev']);
            return null;
        }
        return $p;
    }

    public static function pendingTry(): int
    {
        $_SESSION['pending_dev']['tries'] = (int) ($_SESSION['pending_dev']['tries'] ?? 0) + 1;
        return $_SESSION['pending_dev']['tries'];
    }

    public static function dropPending(): void
    {
        unset($_SESSION['pending_dev']);
    }

    /** The device was approved: finish the login. */
    public static function completePending(): bool
    {
        $p = self::pending();
        if ($p === null || \App\Services\AdminDevices::state((int) $p['dev']) !== 'trusted') {
            return false;
        }
        $active = (int) Database::value('SELECT COUNT(*) FROM admin_users WHERE id = ? AND (active IS NULL OR active = 1)', [(int) $p['uid']]);
        unset($_SESSION['pending_dev']);
        if (!$active) {
            return false;
        }
        self::loginAs((int) $p['uid']);
        $_SESSION['dev'] = (int) $p['dev'];
        Database::execute('UPDATE admin_users SET last_login_at = NOW() WHERE id = ?', [(int) $p['uid']]);
        return true;
    }

    /** The device of this login (0 when devices are switched off). */
    public static function deviceId(): int
    {
        return (int) ($_SESSION['dev'] ?? 0);
    }

    /** A short fingerprint of the saved password hash (changes when the password changes). */
    private static function pwMark(string $hash): string
    {
        return substr(hash('sha256', 'pw|' . $hash), 0, 24);
    }

    public static function loginAs(int $adminId): void
    {
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $adminId;
        $_SESSION['last_seen'] = time();
        $_SESSION['pw'] = self::pwMark((string) Database::value('SELECT password_hash FROM admin_users WHERE id = ?', [$adminId]));
        self::$userLoaded = false;
        self::$user = null;

        // Marker cookie: tells the public page cache to skip this browser (admin sees live pages)
        setcookie('tm_admin', '1', [
            'expires'  => 0,
            'path'     => '/',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => self::sameSite(),
        ]);
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        self::$userLoaded = false;
        self::$user = null;
        setcookie('tm_admin', '', ['expires' => time() - 3600, 'path' => '/']);
    }

    // ------------------------------------------------------------------- CSRF

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION['csrf'];
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e(self::csrfToken()) . '">';
    }

    /** True when $sent (from the X-CSRF-Token header) matches this session's token. */
    public static function csrfValid(string $sent): bool
    {
        return $sent !== '' && hash_equals(self::csrfToken(), $sent);
    }

    public static function requireCsrf(): void
    {
        $sent = (string) ($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($sent === '' || !hash_equals(self::csrfToken(), $sent)) {
            http_response_code(419);
            echo 'Your session expired. Go back, refresh the page and try again.';
            exit;
        }
    }

    // ------------------------------------------------------------------ flash

    public static function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    /** @return array<int, array{type:string,message:string}> */
    public static function flashes(): array
    {
        $all = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $all;
    }
}