<?php
/**
 * Settings > Integrations > Shiprocket (owner) and the Shiprocket box on an order page (staff with order rights).
 */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Core\Database;
use App\Services\Shiprocket;

final class ShiprocketApi
{
    private static function by(): array
    {
        $u = Auth::user() ?? [];
        return ['name' => (string) ($u['name'] ?? 'Staff')];
    }

    private static function id(array $in): int
    {
        $id = (int) ($in['id'] ?? 0);
        if ($id <= 0) {
            throw new ApiException('Order not found.', 404);
        }
        return $id;
    }

    /** The settings page: connection, settings, pickup addresses, tracking-update address, counts, recent orders. */
    public function get(array $in): array
    {
        Shiprocket::ensure();
        $base = rtrim((string) config('app.url', ''), '/');
        if ($base === '') {
            $base = 'https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
        }
        $on = Shiprocket::connected();
        return [
            'connected' => $on,
            'email' => $on ? \App\Services\Orders::get('sr.email', '') : '',
            'settings' => Shiprocket::settings(),
            'prefs' => Shiprocket::PREFS,
            'pickups' => $on ? Shiprocket::pickupsCached() : [],
            'hook_url' => $base . '/tm-ship/hook',
            'hook_token' => $on ? Shiprocket::hookToken() : '',
            'stats' => Shiprocket::stats(),
            'recent' => Shiprocket::recent(),
        ];
    }

    public function connect(array $in): array
    {
        Shiprocket::connect((string) ($in['email'] ?? ''), (string) ($in['password'] ?? ''));
        return $this->get([]);
    }

    public function disconnect(array $in): array
    {
        Shiprocket::disconnect();
        return $this->get([]);
    }

    public function save(array $in): array
    {
        Shiprocket::saveSettings($in);
        return $this->get([]);
    }

    public function pickups(array $in): array
    {
        return ['pickups' => Shiprocket::pickups(true)];
    }

    /** "Sync now": send waiting orders, cancel cancelled ones, check tracking. */
    public function sync(array $in): array
    {
        $r = Shiprocket::run(30, true);
        return ['result' => $r] + $this->get([]);
    }

    /** Params: pincode, weight, cod */
    public function check(array $in): array
    {
        return Shiprocket::couriers(trim((string) ($in['pincode'] ?? '')), (float) ($in['weight'] ?? 0.5), filter_var($in['cod'] ?? false, FILTER_VALIDATE_BOOLEAN));
    }

    // ---- one order (order page)

    public function order(array $in): array
    {
        return Shiprocket::forOrder(self::id($in));
    }

    public function orderPush(array $in): array
    {
        Shiprocket::push(self::id($in), false, self::by());
        return Shiprocket::forOrder(self::id($in));
    }

    /**
     * Many orders at once (tick boxes on the Orders page). The page sends them in small groups.
     * Params: ids (list, at most 10), awb (true = also assign the courier by the setting)
     * Returns: results[] {id, number, result: sent|skipped|failed, msg}
     */
    public function bulkPush(array $in): array
    {
        $ids = is_array($in['ids'] ?? null) ? $in['ids'] : explode(',', (string) ($in['ids'] ?? ''));
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn($n) => $n > 0))), 0, 10);
        if (!$ids) {
            throw new ApiException('Choose at least one order.', 422);
        }
        if (!Shiprocket::connected()) {
            throw new ApiException('Shiprocket is not connected. Connect it in Settings → Shiprocket.', 409);
        }
        Shiprocket::ensure();
        @set_time_limit(180);
        // 'setting' = follow Settings > Shipping "Assign a courier straight away" (owner, 26 Nov: orders stay in NEW, no courier)
        $awb = ($in['awb'] ?? '') === 'setting' ? Shiprocket::settings()['auto_awb'] : filter_var($in['awb'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $by = self::by();
        $out = [];
        foreach ($ids as $id) {
            $o = Database::one('SELECT id, order_number FROM orders WHERE id = ?', [$id]);
            if (!$o) {
                continue;
            }
            $res = ['id' => $id, 'number' => (string) $o['order_number'], 'result' => 'sent', 'msg' => ''];
            $row = Shiprocket::row($id);
            if ($row && in_array($row['state'], ['sent', 'sending'], true)) {
                $res['result'] = 'skipped';
                $res['msg'] = 'Already in Shiprocket.';
            } else {
                try {
                    Shiprocket::push($id, false, $by);
                } catch (ApiException $e) {
                    $res['result'] = 'failed';
                    $res['msg'] = preg_replace('/^Not sent to Shiprocket: /', '', $e->getMessage()) ?? $e->getMessage();
                }
            }
            if ($awb && $res['result'] !== 'failed') {
                $row = Shiprocket::row($id);
                if ($row && $row['state'] === 'sent' && !$row['awb']) {
                    try {
                        Shiprocket::assignAwb($id, null, $by);
                        $res['msg'] = trim($res['msg'] . ' Courier assigned.');
                    } catch (ApiException $e) {
                        $res['msg'] = trim($res['msg'] . ' Courier not assigned: ' . $e->getMessage());
                    }
                }
            }
            $out[] = $res;
        }
        return ['results' => $out];
    }

    /** Couriers for this order's pincode, with prices. */
    public function orderCouriers(array $in): array
    {
        $id = self::id($in);
        $f = Shiprocket::forOrder($id);
        $o = \App\Core\Database::one('SELECT ship_pincode, payment_status, total FROM orders WHERE id = ?', [$id]);
        $w = (float) ($in['weight'] ?? 0) ?: (float) ($f['weight'] ?? 0.5);
        return Shiprocket::couriers((string) $o['ship_pincode'], $w, $o['payment_status'] !== 'paid', (float) $o['total']);
    }

    /** Params: id, courier_id (optional: empty = by the setting) */
    public function orderAwb(array $in): array
    {
        $c = (int) ($in['courier_id'] ?? 0);
        Shiprocket::assignAwb(self::id($in), $c > 0 ? $c : null, self::by());
        return Shiprocket::forOrder(self::id($in));
    }

    public function orderPickup(array $in): array
    {
        Shiprocket::pickup(self::id($in), self::by());
        return Shiprocket::forOrder(self::id($in));
    }

    public function orderLabel(array $in): array
    {
        return ['url' => Shiprocket::label(self::id($in))];
    }

    public function orderInvoice(array $in): array
    {
        return ['url' => Shiprocket::invoice(self::id($in))];
    }

    public function orderTrack(array $in): array
    {
        $t = Shiprocket::track(self::id($in));
        return ['scans' => $t['scans']] + Shiprocket::forOrder(self::id($in));
    }

    public function orderCancel(array $in): array
    {
        Shiprocket::cancel(self::id($in), self::by());
        return Shiprocket::forOrder(self::id($in));
    }
}
