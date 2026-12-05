<?php
/** Settings > Devices (owner only): approve new phones / laptops of the team, remove old ones, backup codes. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Core\Database;
use App\Services\AdminDevices;

final class DevicesApi
{
    public function list(array $in): array
    {
        return AdminDevices::list((int) Auth::user()['id'], Auth::deviceId()) + ['on' => AdminDevices::on()];
    }

    public function approve(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        AdminDevices::decide($id, 'trusted', $this->me());
        return ['logName' => $this->name($id)];
    }

    public function block(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        if ($id === Auth::deviceId()) {
            throw new ApiException('This is the device you are using now.', 422);
        }
        AdminDevices::decide($id, 'blocked', $this->me());
        return ['logName' => $this->name($id)];
    }

    public function remove(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);
        $name = $this->name($id);
        AdminDevices::remove($id, Auth::deviceId());
        return ['logName' => $name];
    }

    /** Shown once: the owner prints / writes them down. */
    public function codes(array $in): array
    {
        return ['codes' => AdminDevices::newCodes((int) Auth::user()['id'])];
    }

    private function me(): string
    {
        $u = Auth::user() ?? [];
        return (string) (($u['name'] ?? '') ?: ($u['email'] ?? 'owner'));
    }

    /** "Riya: Chrome on Android" for the activity log. */
    private function name(int $id): string
    {
        $r = Database::one('SELECT d.label, u.name, u.email FROM admin_devices d JOIN admin_users u ON u.id = d.user_id WHERE d.id = ?', [$id]);
        return $r ? (($r['name'] ?: $r['email']) . ': ' . $r['label']) : '';
    }
}
