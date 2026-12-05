<?php
/**
 * PaymentWatch: the safety net behind online payments (owner, 28 Nov 2026).
 *
 * A customer can press Pay several times; each press is a new Cashfree / PhonePe payment id. The page and the gateway's
 * message normally settle the payment, but if both miss (customer closed the phone, the message came late or was lost),
 * money would sit with the gateway without an order. So every payment id is written down here, and after the answer
 * reached the visitor (tick) the open ones are asked again: 10 minutes, 30 minutes, 2 hours, 12 hours and 36 hours after
 * the Pay. A PAID one becomes the order the normal way (Cashfree::reconcile / PhonePe::reconcile -> Checkout::confirm);
 * a second payment for an order that is already paid is written on the order as "refund it".
 * Each catch is written on the order, in the log, and in "paywatch.found" (Admin > Home shows it).
 * Only reads the gateway (no side effects) unless a payment is PAID.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class PaymentWatch
{
    private const TICK_SECONDS = 300;                         // at most every 5 minutes
    private const PLAN = [600, 1800, 7200, 43200, 129600];   // seconds after the Pay: 10 min, 30 min, 2 h, 12 h, 36 h
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        self::$ready = true;
        Database::execute("CREATE TABLE IF NOT EXISTS payment_tries (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            attempt_id BIGINT UNSIGNED NOT NULL,
            gateway VARCHAR(20) NOT NULL,
            ref VARCHAR(120) NOT NULL,
            checks TINYINT UNSIGNED NOT NULL DEFAULT 0,
            next_check DATETIME NOT NULL,
            result VARCHAR(20) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id), UNIQUE KEY uq_ref (ref), KEY k_next (result, next_check)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /** A new payment id was made for a checkout (Checkout::place). Never throws. */
    public static function record(int $attemptId, string $gateway, string $ref): void
    {
        if ($ref === '' || !in_array($gateway, ['cashfree', 'phonepe'], true)) {
            return;
        }
        try {
            if (!Database::pdo()->inTransaction()) {          // a CREATE TABLE inside a transaction would end it
                self::ensure();
            }
            Database::execute('INSERT IGNORE INTO payment_tries (attempt_id, gateway, ref, next_check) VALUES (?, ?, ?, NOW() + INTERVAL ? SECOND)',
                [$attemptId, $gateway, mb_substr($ref, 0, 120), self::PLAN[0]]);
        } catch (\Throwable $e) {
            app_log('paywatch record: ' . $e->getMessage());
        }
    }

    /** Called at the end of requests: cheap (a file time) unless 5 minutes passed. */
    public static function tick(): void
    {
        $file = STORAGE_PATH . '/cache/paywatch.tick';
        if ((@filemtime($file) ?: 0) > time() - self::TICK_SECONDS) {
            return;
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @touch($file);
        if (function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') {
            @fastcgi_finish_request();
        }
        try {
            self::run(25);
        } catch (\Throwable $e) {
            app_log('paywatch tick: ' . $e->getMessage());
        }
    }

    /** Checks up to $max payment ids that are due. @return array{checked:int, found:int} */
    public static function run(int $max = 25): array
    {
        self::ensure();
        // the newest payment id of every online checkout of the last 2 days (also the ones made before this watch existed)
        Database::execute("INSERT IGNORE INTO payment_tries (attempt_id, gateway, ref, next_check, created_at)
            SELECT id, gateway, gateway_ref, created_at + INTERVAL 600 SECOND, created_at FROM checkout_attempts
            WHERE gateway IN ('cashfree', 'phonepe') AND gateway_ref IS NOT NULL AND gateway_ref <> '' AND created_at > NOW() - INTERVAL 2 DAY");
        $out = ['checked' => 0, 'found' => 0];
        $due = Database::all("SELECT t.*, a.status AS a_status FROM payment_tries t JOIN checkout_attempts a ON a.id = t.attempt_id
            WHERE t.result IS NULL AND t.next_check <= NOW() ORDER BY t.next_check LIMIT " . max(1, min(200, $max)));
        foreach ($due as $t) {
            $out['checked']++;
            $res = self::checkOne($t);
            if ($res === 'found') {
                $out['found']++;
            }
            $checks = (int) $t['checks'] + 1;
            if ($res === 'found' || $res === 'paid_known' || $res === 'closed' || $checks >= count(self::PLAN)) {
                Database::execute('UPDATE payment_tries SET checks = ?, result = ? WHERE id = ?', [$checks, $res === 'open' ? 'gave_up' : $res, (int) $t['id']]);
            } else {
                Database::execute('UPDATE payment_tries SET checks = ?, next_check = created_at + INTERVAL ? SECOND WHERE id = ?', [$checks, self::PLAN[$checks], (int) $t['id']]);
            }
        }
        return $out;
    }

    /** @return string found | paid_known | closed | open */
    private static function checkOne(array $t): string
    {
        $ref = (string) $t['ref'];
        try {
            if ($t['gateway'] === 'cashfree') {
                $s = Cashfree::status($ref);
                $paid = $s['state'] === 'PAID';
                $closed = in_array($s['state'], ['EXPIRED', 'TERMINATED'], true);
                $txn = $s['txn'] !== '' ? 'CF' . $s['txn'] : ($s['cf_order_id'] !== '' ? 'CF' . $s['cf_order_id'] : $ref);
            } else {
                $s = PhonePe::status($ref);
                $paid = $s['state'] === 'COMPLETED';
                $closed = $s['state'] === 'FAILED';
                $txn = $s['txn'] !== '' ? $s['txn'] : ($s['order_id'] !== '' ? $s['order_id'] : $ref);
            }
        } catch (\Throwable $e) {
            return 'open';                                    // gateway did not answer: ask again at the next step
        }
        if (!$paid) {
            return $closed ? 'closed' : 'open';
        }
        $a = Database::one('SELECT * FROM checkout_attempts WHERE id = ?', [(int) $t['attempt_id']]);
        if (!$a) {
            return 'closed';
        }
        $txn = mb_substr($txn, 0, 150);
        $orderId = (int) ($a['order_id'] ?? 0);
        if ((string) $a['status'] === 'paid' && $orderId > 0) {
            if ((int) Database::value('SELECT COUNT(*) FROM order_payments WHERE order_id = ? AND gateway_txn_id = ?', [$orderId, $txn]) > 0) {
                return 'paid_known';                          // this is the payment the order already has
            }
            Checkout::confirm((string) $a['token'], $txn, (int) $s['amount']);    // a second payment: written on the order as "refund it"
            self::found($orderId, (string) $t['gateway'], $ref, (int) $s['amount'], true);
            return 'found';
        }
        $r = $t['gateway'] === 'cashfree' ? Cashfree::reconcile($a, $ref) : PhonePe::reconcile($a, $ref);
        $orderId = (int) Database::value('SELECT order_id FROM checkout_attempts WHERE id = ?', [(int) $a['id']]);
        if ($r === 'paid' && $orderId > 0) {
            self::found($orderId, (string) $t['gateway'], $ref, (int) $s['amount'], false);
            return 'found';
        }
        app_log('paywatch: ' . $ref . ' is PAID at the gateway but could not be settled (' . $r . ')');
        return 'open';
    }

    /** A catch: on the order, in the log and in the list Admin > Home shows. */
    private static function found(int $orderId, string $gateway, string $ref, int $paise, bool $second): void
    {
        $num = (string) Database::value('SELECT order_number FROM orders WHERE id = ?', [$orderId]);
        $gw = $gateway === 'cashfree' ? 'Cashfree' : 'PhonePe';
        $rs = Orders::inr($paise / 100);
        Orders::event($orderId, 'note', $second
            ? 'Automatic payment check: a SECOND payment of ' . $rs . ' was found on ' . $gw . ' (' . $ref . ') for this order. Refund it.'
            : 'Automatic payment check: ' . $rs . ' was paid on ' . $gw . ' (' . $ref . ') but the page never confirmed it. The order was made automatically.', ['name' => 'Website']);
        app_log('paywatch: ' . ($second ? 'second payment' : 'paid without order') . ' ' . $ref . ' ' . $rs . ' -> ' . $num);
        $list = json_decode(Orders::get('paywatch.found', '[]'), true);
        $list = is_array($list) ? $list : [];
        array_unshift($list, ['at' => date('Y-m-d H:i'), 'order' => $num, 'amount' => $paise / 100, 'gateway' => $gw, 'second' => $second]);
        Orders::set('paywatch.found', (string) json_encode(array_slice($list, 0, 30)));
    }

    /** For Admin > Home: catches of the last 7 days. */
    public static function recent(): array
    {
        $list = json_decode(Orders::get('paywatch.found', '[]'), true);
        $since = date('Y-m-d H:i', strtotime('-7 days'));
        return array_values(array_filter(is_array($list) ? $list : [], static fn($x) => is_array($x) && (string) ($x['at'] ?? '') >= $since));
    }
}
