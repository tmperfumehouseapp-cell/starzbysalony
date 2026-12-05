<?php
/** Team & access: the owner adds people, picks what each may do, switches them off, resets passwords. Owner only. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Access;
use App\Core\Auth;
use App\Core\Database;

final class TeamApi
{
    /** Everyone + the list of areas/actions and presets the page needs to draw itself. */
    public function list(array $in): array
    {
        Access::ensure();
        $rows = Database::all('SELECT id, name, email, role, permissions, preset, active, last_login_at FROM admin_users ORDER BY (role = \'owner\') DESC, name');
        $me = (int) (Auth::user()['id'] ?? 0);
        $locked = self::lockedWho();

        $people = array_map(static function (array $r) use ($me, $locked): array {
            $u = Access::shape($r);
            return [
                'id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'owner' => $u['role'] === 'owner',
                'preset' => $u['preset'], 'permissions' => $u['permissions'], 'active' => $u['active'],
                'you' => $u['id'] === $me, 'last_login' => $r['last_login_at'] ?: null,
                'locked' => isset($locked[hash('sha256', strtolower(trim((string) $r['email'])))]),
            ];
        }, $rows);

        $areas = [];
        foreach (Access::AREAS as $key => $a) {
            $areas[] = ['key' => $key, 'label' => $a['label'], 'actions' => $a['actions']];
        }
        $presets = [];
        foreach (Access::PRESETS as $key => $p) {
            $presets[] = ['key' => $key, 'label' => $p['label'], 'note' => $p['note'], 'permissions' => Access::presetPerms($key)];
        }
        return ['people' => $people, 'areas' => $areas, 'presets' => $presets, 'actions' => Access::ACTION_LABELS];
    }

    /**
     * Add (no id) or change (id) a person.
     * Params: id?, name, email, preset (sales|content|custom), permissions[] (custom only), password (new person only)
     */
    public function save(array $in): array
    {
        Access::ensure();
        $id     = (int) ($in['id'] ?? 0);
        $name   = trim((string) ($in['name'] ?? ''));
        $email  = strtolower(trim((string) ($in['email'] ?? '')));
        $preset = (string) ($in['preset'] ?? '');

        if ($name === '') {
            throw new ApiException('Please enter the name.', 422);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException('Please enter a valid email address.', 422);
        }
        if (!isset(Access::PRESETS[$preset])) {
            throw new ApiException('Choose a role.', 422);
        }
        $perms = $preset === 'custom' ? Access::clean($in['permissions'] ?? []) : Access::presetPerms($preset);
        if (!$perms) {
            throw new ApiException('Switch on at least one thing this person may do.', 422);
        }

        $dupe = Database::value('SELECT id FROM admin_users WHERE email = ? AND id <> ?', [$email, $id]);
        if ($dupe) {
            throw new ApiException('Another person already uses this email.', 422);
        }

        if ($id > 0) {
            $row = Database::one('SELECT id, role FROM admin_users WHERE id = ?', [$id]);
            if ($row === null) {
                throw new ApiException('Person not found.', 404);
            }
            if ($row['role'] === 'owner') {
                throw new ApiException('The owner account cannot be changed here.', 403);
            }
            Database::execute('UPDATE admin_users SET name = ?, email = ?, preset = ?, permissions = ? WHERE id = ?',
                [mb_substr($name, 0, 150), $email, $preset, json_encode($perms), $id]);
        } else {
            $password = (string) ($in['password'] ?? '');
            if (strlen($password) < 10) {
                throw new ApiException('Password must be at least 10 characters.', 422);
            }
            $id = Database::insert('admin_users', [
                'name' => mb_substr($name, 0, 150), 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'staff', 'preset' => $preset, 'permissions' => json_encode($perms), 'active' => 1,
            ]);
        }
        return ['id' => $id];
    }

    /** Params: id, active (1|0). Nobody can switch off their own account or the owner. */
    public function setActive(array $in): array
    {
        Access::ensure();
        $id = (int) ($in['id'] ?? 0);
        $row = Database::one('SELECT id, role FROM admin_users WHERE id = ?', [$id]);
        if ($row === null) {
            throw new ApiException('Person not found.', 404);
        }
        if ($row['role'] === 'owner' || $id === (int) (Auth::user()['id'] ?? 0)) {
            throw new ApiException('This account cannot be switched off.', 403);
        }
        Database::execute('UPDATE admin_users SET active = ? WHERE id = ?', [empty($in['active']) ? 0 : 1, $id]);
        return ['id' => $id, 'active' => !empty($in['active'])];
    }

    /** Params: id, password */
    public function resetPassword(array $in): array
    {
        Access::ensure();
        $id = (int) ($in['id'] ?? 0);
        $password = (string) ($in['password'] ?? '');
        $row = Database::one('SELECT id, role FROM admin_users WHERE id = ?', [$id]);
        if ($row === null) {
            throw new ApiException('Person not found.', 404);
        }
        if ($row['role'] === 'owner') {
            throw new ApiException('The owner password is changed by the owner only.', 403);
        }
        if (strlen($password) < 10) {
            throw new ApiException('Password must be at least 10 characters.', 422);
        }
        Database::execute('UPDATE admin_users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
        return ['id' => $id];
    }

    /** Accounts blocked by "too many wrong passwords" right now (more than 10 in the last hour), keyed by the email hash Auth uses. */
    private static function lockedWho(): array
    {
        try {
            $rows = Database::all('SELECT who FROM admin_login_fails WHERE created_at > NOW() - INTERVAL 1 HOUR GROUP BY who HAVING COUNT(*) > 10');
        } catch (\Throwable) {
            return [];
        }
        return array_fill_keys(array_column($rows, 'who'), true);
    }

    /** Params: id. Clears the wrong-password wait for one person (their password stays the same). */
    public function unlock(array $in): array
    {
        Access::ensure();
        $row = Database::one('SELECT id, email FROM admin_users WHERE id = ?', [(int) ($in['id'] ?? 0)]);
        if ($row === null) {
            throw new ApiException('Person not found.', 404);
        }
        try {
            Database::execute('DELETE FROM admin_login_fails WHERE who = ?', [hash('sha256', strtolower(trim((string) $row['email'])))]);
        } catch (\Throwable) {
            // no wrong tries saved yet
        }
        return ['id' => (int) $row['id']];
    }
}
