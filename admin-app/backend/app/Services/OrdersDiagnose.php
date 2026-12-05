<?php
/**
 * Orders > "🩺 Diagnose": one day's orders as plain text, straight from the shop database (not through /api/v1).
 * Made to be compared line by line with the same report from HRMS, to find why the two show different sales.
 * No customer names, phones, emails or addresses, no keys. Read only.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class OrdersDiagnose
{
    public static function text(string $day): string
    {
        Orders::ensure();
        if ($day === '') {
            $day = date('Y-m-d');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || strtotime($day) === false) {
            throw new ApiException('Choose a day like 2026-11-25.', 422);
        }
        $next = date('Y-m-d', strtotime($day . ' +1 day'));
        $tz = (string) (Database::value('SELECT @@session.time_zone') ?? '');

        // "paid at" = the first money row of the order (online payment or cash noted); there is no paid_at column
        $paidAt = "(SELECT MIN(p.created_at) FROM order_payments p WHERE p.order_id = o.id AND p.status IN ('success', 'collected'))";
        $rows = Database::all("SELECT o.id, o.order_number, o.placed_at, o.updated_at, o.total, o.amount_paid, o.payment_method, o.payment_status, o.pay_mode,
                o.fulfillment_status, o.source, o.awb, s.name AS salesperson, u.name AS made_by, $paidAt AS paid_at
            FROM orders o LEFT JOIN salespeople s ON s.id = o.salesperson_id LEFT JOIN admin_users u ON u.id = o.created_by
            WHERE o.is_draft = 0 AND ((o.placed_at >= ? AND o.placed_at < ?) OR o.id IN (
                SELECT p.order_id FROM order_payments p WHERE p.status IN ('success', 'collected') AND p.created_at >= ? AND p.created_at < ?))
            ORDER BY o.placed_at, o.id", [$day, $next, $day, $next]);

        $in = static fn(?string $t): bool => $t !== null && $t >= $day && $t < $next;
        $rs = static fn(float $v): string => number_format($v, 2, '.', '');
        $cnt = static function (array $list) use ($rs): string {
            return count($list) . ' / ' . $rs(array_sum(array_map(static fn($o) => (float) $o['total'], $list)));
        };

        $placed = array_values(array_filter($rows, static fn($o) => $in((string) $o['placed_at'])));
        $isLink = static fn($o): bool => str_starts_with((string) $o['order_number'], 'LINK-');
        $isCancel = static fn($o): bool => (string) $o['fulfillment_status'] === 'cancelled';
        $tm = array_values(array_filter($placed, static fn($o) => !$isLink($o) && !$isCancel($o)));
        $links = array_values(array_filter($placed, $isLink));
        $cancelled = array_values(array_filter($placed, static fn($o) => !$isLink($o) && $isCancel($o)));
        $full = array_filter($tm, static fn($o) => (string) $o['payment_status'] === 'paid');
        $part = array_filter($tm, static fn($o) => (string) $o['payment_status'] !== 'paid' && (float) $o['amount_paid'] > 0);
        $codNone = array_filter($tm, static fn($o) => (string) $o['payment_status'] !== 'paid' && (float) $o['amount_paid'] <= 0 && (string) $o['payment_method'] === 'cod');
        $notPaid = array_filter($tm, static fn($o) => (string) $o['payment_status'] !== 'paid' && (float) $o['amount_paid'] <= 0 && (string) $o['payment_method'] !== 'cod');
        $paidEarlier = array_values(array_filter($rows, static fn($o) => !$in((string) $o['placed_at']) && $in((string) $o['paid_at'])));

        $L = [];
        $L[] = 'WEBSITE ADMIN ORDERS DIAGNOSE';
        $L[] = 'day ' . $day . ' | made ' . date('Y-m-d H:i:s') . ' | timezone ' . date_default_timezone_get() . ' (database session ' . $tz . '; placed_at / updated_at are stored in this time)';
        $L[] = '';
        $L[] = 'ORDERS PLACED THIS DAY';
        $L[] = 'TM orders: ' . count($tm) . ' | value ' . $rs(array_sum(array_column($tm, 'total'))) . ' | money received ' . $rs(array_sum(array_column($tm, 'amount_paid')));
        $L[] = '  paid full: ' . $cnt($full) . ' | part paid: ' . $cnt($part) . ' | COD nothing paid: ' . $cnt($codNone) . ' | not paid (not COD): ' . $cnt($notPaid);
        $L[] = 'LINK (temporary): ' . $cnt($links) . ' | cancelled: ' . $cnt($cancelled);
        $L[] = 'ORDERS PAID THIS DAY BUT PLACED EARLIER: ' . $cnt($paidEarlier) . '   ("paid at" = first row in order_payments with status success or collected)';
        $by = static function (array $list, string $key) use ($cnt): string {
            $g = [];
            foreach ($list as $o) {
                $g[(string) ($o[$key] ?: '-')][] = $o;
            }
            ksort($g);
            return implode(' | ', array_map(static fn($k, $v) => $k . ' ' . str_replace(' / ', '/', $cnt($v)), array_keys($g), $g));
        };
        $L[] = 'by source (TM orders): ' . ($by($tm, 'source') ?: '-');
        $L[] = 'by salesperson (TM orders, salesperson chosen on the order): ' . ($by($tm, 'salesperson') ?: '-');
        $L[] = 'by made-by (TM orders, admin login that made the order or link; - = customer on the website): ' . ($by($tm, 'made_by') ?: '-');
        $L[] = '';
        $L[] = 'NOTES';
        $L[] = '- LINK -> TM: the SAME row is renumbered when the customer pays (LINK-<id> becomes the next TM number) and placed_at is set to the payment time.';
        $L[] = '  So a link made yesterday and paid today counts TODAY by placed_at, and "paid earlier" above is mostly COD money or late payments on a TM order.';
        $L[] = '- Unpaid links keep number LINK-<id> and placed_at = when the link was made. They are not sales.';
        $L[] = '- Orders the team creates as already paid (UPI/bank ref typed in the admin) have no payment row, so their paid-at is "-": they count by placed_at.';
        $L[] = '- There is no paid_at column. Use order_payments (here: "paid-at") or placed_at. There is no cancelled_at column either.';
        $L[] = '- Cancelled = fulfillment_status "cancelled" (set in the admin, or by HRMS through POST /orders/{n}/fulfillment). payment_status is never "cancelled".';
        $L[] = '- GET /api/v1/orders?since= filters by updated_at (not placed_at), newest id first, drafts left out. It DOES return LINK- rows and cancelled rows.';
        $L[] = '- updated_at changes on ANY change of the row (status, invoice number, courier/AWB, a note, the LINK -> TM renumbering...).';
        $L[] = '  Using "updated_at later than placed_at" as the paid time is not reliable: use placed_at for TM orders (it already is the payment time for links).';
        $L[] = '- payment_status values: paid, pending, failed, refunded, partially_refunded. COD orders: payment_method "cod"; amount_paid = advance already received.';
        $L[] = '';
        $L[] = 'ORDERS: ' . count($rows);
        foreach ($rows as $o) {
            $L[] = implode(' | ', [
                $o['order_number'],
                'placed ' . substr((string) $o['placed_at'], 5, 11),
                'paid-at ' . ($o['paid_at'] ? substr((string) $o['paid_at'], 5, 11) : '-'),
                'total ' . $rs((float) $o['total']),
                'got ' . $rs((float) $o['amount_paid']),
                $o['payment_method'] . '/' . $o['payment_status'],
                'src ' . $o['source'],
                'status ' . $o['fulfillment_status'] . ((string) $o['awb'] !== '' ? ' awb' : ''),
                'made-by ' . ($o['made_by'] ?: '-'),
            ]);
        }
        $L[] = 'END';
        return implode("\n", $L) . "\n";
    }
}
