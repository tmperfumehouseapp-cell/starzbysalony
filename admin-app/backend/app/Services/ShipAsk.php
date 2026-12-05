<?php
/**
 * ShipAsk: "Order ready: tap OK to send the AWB" on the phone of the person who created the order.
 *
 *   - When a team member creates an order in the admin (COD or paid) or the customer pays its payment link, the person who
 *     created it gets a notification (Web Push, the same as the owner's "New order") on every phone where they turned
 *     notifications on (Settings > Order notifications, or Orders > "Ship with one tap").
 *   - The notification has an "OK, send AWB" button. It opens orders/ship-ok.html, which sends the order to Shiprocket and
 *     assigns the courier (AWB) by the Shiprocket setting, the same as ticking it on the Orders page and pressing
 *     "Send to Shiprocket" with "Also assign the courier". Nothing is sent to Shiprocket without that tap.
 *   - Once per order. A failed delivery is tried 2 more times. Never makes the order wait or fail.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class ShipAsk
{
    private const MAX_TRIES = 3;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        self::$ready = true;
        OrderPush::ensure();
        Database::execute("CREATE TABLE IF NOT EXISTS ship_ask (
            order_id BIGINT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'queued',
            tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (order_id), KEY idx_sa_status (status, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /** A team order is ready to ship: remember to ask its creator. Never throws. ensure() must have run outside a transaction. */
    public static function queue(int $orderId, int $userId): void
    {
        if ($orderId <= 0 || $userId <= 0) {
            return;
        }
        try {
            // no CREATE TABLE here: this runs inside the order / payment transaction (ensure() ran before it)
            if (!(int) Database::value('SELECT COUNT(*) FROM push_subs WHERE user_id = ?', [$userId])) {
                return;                                          // this person has no phone turned on
            }
            Database::execute('INSERT IGNORE INTO ship_ask (order_id, user_id) VALUES (?, ?)', [$orderId, $userId]);
            OrderPush::kick();
        } catch (\Throwable $e) {
            app_log('ship ask queue: ' . $e->getMessage());
        }
    }

    public static function pending(): int
    {
        self::ensure();
        return (int) Database::value("SELECT COUNT(*) FROM ship_ask WHERE status IN ('queued','failed')");
    }

    /** Sends what is queued (called by OrderPush::tick). */
    public static function run(int $limit = 10): array
    {
        self::ensure();
        $out = ['sent' => 0, 'failed' => 0];
        $rows = Database::all("SELECT * FROM ship_ask WHERE status = 'queued'
            OR (status = 'failed' AND tries < ? AND updated_at < NOW() - INTERVAL 2 MINUTE) ORDER BY created_at LIMIT " . max(1, $limit), [self::MAX_TRIES]);
        foreach ($rows as $q) {
            if (Database::execute("UPDATE ship_ask SET status = 'sending', tries = tries + 1 WHERE order_id = ? AND status = ?", [(int) $q['order_id'], (string) $q['status']]) === 0) {
                continue;
            }
            $o = Database::one('SELECT id, order_number, total, payment_method, payment_status, ship_city, ship_name FROM orders WHERE id = ?', [(int) $q['order_id']]);
            if (!$o || str_starts_with((string) $o['order_number'], 'LINK-') || str_starts_with((string) $o['order_number'], 'DRAFT-')) {
                Database::execute("UPDATE ship_ask SET status = 'done' WHERE order_id = ?", [(int) $q['order_id']]);
                continue;
            }
            $ok = OrderPush::sendTo((int) $q['user_id'], self::message($o)) > 0;
            Database::execute('UPDATE ship_ask SET status = ? WHERE order_id = ?', [$ok ? 'done' : 'failed', (int) $q['order_id']]);
            $ok ? $out['sent']++ : $out['failed']++;
        }
        if (random_int(1, 200) === 1) {
            Database::execute('DELETE FROM ship_ask WHERE created_at < NOW() - INTERVAL 14 DAY');
        }
        return $out;
    }

    /** The notification: clear words, an OK button. */
    public static function message(array $o): array
    {
        $rs = '₹' . number_format((float) $o['total'], 0, '.', ',');
        $pay = (string) $o['payment_status'] === 'paid' ? 'Paid' : ((string) $o['payment_method'] === 'cod' ? 'COD' : 'Payment pending');
        $first = trim(explode(' ', trim((string) $o['ship_name']))[0] ?? '');
        $who = trim($first . ((string) $o['ship_city'] !== '' ? ', ' . $o['ship_city'] : ''));
        $url = '/admin/orders/ship-ok.html?id=' . (int) $o['id'];
        return [
            'title' => '✅ Order ' . $o['order_number'] . ' created · ' . $rs,
            'body' => $pay . ($who !== '' ? ' · ' . $who : '') . "\nTap OK to send it to Shiprocket.",
            'url' => $url, 'tag' => 'tm-ship-' . (int) $o['id'], 'kind' => 'ship',
            'actions' => [['action' => 'ok', 'title' => 'OK, send', 'url' => $url . '&go=1']],
        ];
    }
}
