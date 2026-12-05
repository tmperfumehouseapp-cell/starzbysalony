<?php
/** Login, logout, "who am I", and the one-time owner setup. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Services\AdminDevices;
use App\Core\Database;

final class AuthApi
{
    /** Who is logged in + the CSRF token every POST must send back. Safe to call before login. */
    public function me(array $in): array
    {
        $u = Auth::user();
        return [
            'user'      => $u,
            'csrf'      => Auth::csrfToken(),
            'needSetup' => $this->adminCount() === 0,
            'devicesPending' => ($u['role'] ?? '') === 'owner' && AdminDevices::on() ? AdminDevices::pendingCount() : 0,
        ];
    }

    public function login(array $in): array
    {
        $error = Auth::attempt((string) ($in['email'] ?? ''), (string) ($in['password'] ?? ''));
        if ($error !== null) {
            throw new ApiException($error, 401);
        }
        if (!Auth::check() && ($p = Auth::pending()) !== null) {
            $who = Database::one('SELECT name, email, role FROM admin_users WHERE id = ?', [(int) $p['uid']]) ?? [];
            return ['pending' => true, 'owner' => ($who['role'] ?? '') === 'owner', 'team' => AdminDevices::teamCodeOn(), 'name' => (string) (($who['name'] ?? '') ?: ($who['email'] ?? '')),
                'device' => \App\Services\ActivityLog::device((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 'csrf' => Auth::csrfToken()];
        }
        return ['user' => Auth::user(), 'csrf' => Auth::csrfToken()];
    }

    /** The login page asks every few seconds: has the owner approved this device? */
    public function deviceWait(array $in): array
    {
        $p = Auth::pending();
        if ($p === null) {
            throw new ApiException('The wait is over (1 hour). Please log in again.', 401);
        }
        $state = AdminDevices::state((int) $p['dev']);
        if ($state === 'trusted') {
            if (!Auth::completePending()) {
                throw new ApiException('Please log in again.', 401);
            }
            return ['done' => true, 'user' => Auth::user(), 'csrf' => Auth::csrfToken()];
        }
        if ($state === 'blocked' || $state === 'gone') {
            Auth::dropPending();
            throw new ApiException($state === 'blocked' ? 'The owner has blocked this device.' : 'The owner removed this request. Please log in again.', 403);
        }
        return ['waiting' => true];
    }

    /** Owner on a new device with no other device nearby: one backup code. 5 tries. */
    public function deviceCode(array $in): array
    {
        $p = Auth::pending();
        if ($p === null) {
            throw new ApiException('Please log in again.', 401);
        }
        if (Auth::pendingTry() > 5) {
            Auth::dropPending();
            throw new ApiException('Too many wrong codes. Please log in again.', 429);
        }
        $owner = (string) (Database::value('SELECT role FROM admin_users WHERE id = ?', [(int) $p['uid']]) ?: '') === 'owner';
        if (!AdminDevices::useCode((int) $p['uid'], (int) $p['dev'], (string) ($in['code'] ?? ''), $owner) || !Auth::completePending()) {
            throw new ApiException('This code is not correct or was already used.', 422);
        }
        return ['done' => true, 'user' => Auth::user(), 'csrf' => Auth::csrfToken()];
    }

    public function logout(array $in): array
    {
        Auth::logout();
        return [];
    }

    /** Is the one-time setup page allowed? (no admin yet AND the secret key matches) */
    public function setupCheck(array $in): array
    {
        return ['allowed' => $this->setupAllowed((string) ($in['key'] ?? ''))];
    }

    public function setup(array $in): array
    {
        if (!$this->setupAllowed((string) ($in['key'] ?? ''))) {
            throw new ApiException('Not found.', 404);
        }

        $name     = trim((string) ($in['name'] ?? ''));
        $email    = strtolower(trim((string) ($in['email'] ?? '')));
        $password = (string) ($in['password'] ?? '');

        if ($name === '') {
            throw new ApiException('Please enter your name.', 422);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException('Please enter a valid email address.', 422);
        }
        if (strlen($password) < 10) {
            throw new ApiException('Password must be at least 10 characters.', 422);
        }
        if ($password !== (string) ($in['password2'] ?? '')) {
            throw new ApiException('The two passwords do not match.', 422);
        }

        $id = Database::insert('admin_users', [
            'name'          => mb_substr($name, 0, 150),
            'email'         => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role'          => 'owner',
        ]);
        Auth::loginAs($id);
        if (AdminDevices::on()) {                       // the owner's first device is trusted by itself
            $d = AdminDevices::check(['id' => $id, 'role' => 'owner']);
            $_SESSION['dev'] = $d['id'];
        }
        return ['user' => Auth::user(), 'csrf' => Auth::csrfToken()];
    }

    // ------------------------------------------------------------------

    private function adminCount(): int
    {
        try {
            return (int) Database::value('SELECT COUNT(*) FROM admin_users');
        } catch (\Throwable) {
            return -1;      // table missing: not "zero", so no setup hint
        }
    }

    private function setupAllowed(string $sent): bool
    {
        $key = (string) config('app.health_key', '');
        if ($key === '' || $key === 'CHANGE_ME_to_a_long_random_text' || !hash_equals($key, $sent)) {
            return false;
        }
        return $this->adminCount() === 0;
    }
}
