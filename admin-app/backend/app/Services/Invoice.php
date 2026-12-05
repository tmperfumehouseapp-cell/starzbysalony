<?php
/**
 * Invoice: the GST tax invoice of an order (Orders > an order > Invoice).
 *
 *   Settings > Invoices: your legal name, GSTIN, address, state, invoice number format, terms.
 *   Invoice number: given the first time the invoice of an order is opened, never changes, one series per financial year
 *   (April-March): PREFIX/YYYY/0001, e.g. TMPH/2627/0001 (16 characters at most, as GST rules ask).
 *
 *   Money (all in paise, so the totals always match the order):
 *     each line = price x qty - its own discount - its share of the order discount (coupon), shared by value
 *     prices include GST:  taxable = line x 100 / (100 + rate), GST = line - taxable
 *     GST added on top:    taxable = line, GST = line x rate / 100
 *     shipping / COD charges: GST inside them at the rate of the main item (composite supply)
 *     same state as yours = CGST + SGST (half each), other state = IGST
 *     a round-off line makes the grand total exactly the order total
 *   Payment box: what was paid (online / link / UPI, with reference) and what is still due on delivery (COD).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class Invoice
{
    private const KEY = 'invoice.config';

    /** GST state codes. */
    public const STATES = [
        'Jammu and Kashmir' => '01', 'Himachal Pradesh' => '02', 'Punjab' => '03', 'Chandigarh' => '04', 'Uttarakhand' => '05',
        'Haryana' => '06', 'Delhi' => '07', 'Rajasthan' => '08', 'Uttar Pradesh' => '09', 'Bihar' => '10', 'Sikkim' => '11',
        'Arunachal Pradesh' => '12', 'Nagaland' => '13', 'Manipur' => '14', 'Mizoram' => '15', 'Tripura' => '16', 'Meghalaya' => '17',
        'Assam' => '18', 'West Bengal' => '19', 'Jharkhand' => '20', 'Odisha' => '21', 'Chhattisgarh' => '22', 'Madhya Pradesh' => '23',
        'Gujarat' => '24', 'Dadra and Nagar Haveli and Daman and Diu' => '26', 'Maharashtra' => '27', 'Karnataka' => '29', 'Goa' => '30',
        'Lakshadweep' => '31', 'Kerala' => '32', 'Tamil Nadu' => '33', 'Puducherry' => '34', 'Andaman and Nicobar Islands' => '35',
        'Telangana' => '36', 'Andhra Pradesh' => '37', 'Ladakh' => '38',
    ];

    public static function config(): array
    {
        $j = json_decode(Orders::get(self::KEY, ''), true);
        $j = is_array($j) ? $j : [];
        return [
            'legal_name' => (string) ($j['legal_name'] ?? 'TM Perfume House'),
            'gstin'      => (string) ($j['gstin'] ?? ''),
            'address'    => (string) ($j['address'] ?? ''),
            'state'      => (string) ($j['state'] ?? 'Gujarat'),
            'phone'      => (string) ($j['phone'] ?? ''),
            'email'      => (string) ($j['email'] ?? ''),
            'prefix'     => (string) ($j['prefix'] ?? 'TMPH'),
            'terms'      => (string) ($j['terms'] ?? 'Goods once sold can be exchanged as per our return policy. Subject to Surat jurisdiction.'),
            'signatory'  => (string) ($j['signatory'] ?? 'Authorised Signatory'),
        ];
    }

    public static function save(array $in): array
    {
        $t = static function (mixed $v, int $max, string $what): string {
            $v = trim(str_replace(["\r", '<', '>'], '', (string) $v));
            if (mb_strlen($v) > $max) {
                throw new ApiException($what . ' is too long (' . $max . ' characters at most).', 422);
            }
            return $v;
        };
        $gstin = strtoupper(preg_replace('/\s+/', '', (string) ($in['gstin'] ?? '')) ?? '');
        if ($gstin !== '' && !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $gstin)) {
            throw new ApiException('The GSTIN does not look right. It has 15 characters, like 24ABCDE1234F1Z5.', 422);
        }
        $state = (string) ($in['state'] ?? '');
        if (!isset(self::STATES[$state])) {
            throw new ApiException('Choose your state.', 422);
        }
        if ($gstin !== '' && substr($gstin, 0, 2) !== self::STATES[$state]) {
            throw new ApiException('The GSTIN starts with ' . substr($gstin, 0, 2) . ', but ' . $state . ' is ' . self::STATES[$state] . '. Check the state.', 422);
        }
        $prefix = strtoupper(trim((string) ($in['prefix'] ?? 'TMPH')));
        if (!preg_match('/^[A-Z0-9-]{1,6}$/', $prefix)) {
            throw new ApiException('Invoice prefix: 1 to 6 letters or numbers (for example TMPH).', 422);
        }
        $email = trim((string) ($in['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException('The email is not valid.', 422);
        }
        $cfg = [
            'legal_name' => $t($in['legal_name'] ?? '', 120, 'The business name') ?: 'TM Perfume House',
            'gstin' => $gstin, 'address' => $t($in['address'] ?? '', 400, 'The address'), 'state' => $state,
            'phone' => $t($in['phone'] ?? '', 40, 'The phone'), 'email' => $email, 'prefix' => $prefix,
            'terms' => $t($in['terms'] ?? '', 600, 'The terms'), 'signatory' => $t($in['signatory'] ?? '', 60, 'The signatory') ?: 'Authorised Signatory',
        ];
        Orders::set(self::KEY, json_encode($cfg, JSON_UNESCAPED_UNICODE));
        return self::config();
    }

    /** Financial year text for a date: April 2026 - March 2027 -> "2627". */
    private static function fy(int $ts): string
    {
        $y = (int) date('Y', $ts);
        $start = (int) date('n', $ts) >= 4 ? $y : $y - 1;
        return substr((string) $start, 2) . substr((string) ($start + 1), 2);
    }

    /** The order's invoice number (made once, in order, locked so two people never get the same one). */
    private static function number(int $orderId): array
    {
        Orders::ensure();
        foreach (['invoice_number' => 'VARCHAR(20) NULL', 'invoice_date' => 'DATETIME NULL'] as $col => $def) {
            if (!(int) Database::value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['orders', $col])) {
                Database::execute("ALTER TABLE orders ADD COLUMN `$col` $def");
            }
        }
        $o = Database::one('SELECT invoice_number, invoice_date FROM orders WHERE id = ?', [$orderId]);
        if ($o && $o['invoice_number']) {
            return [(string) $o['invoice_number'], (string) $o['invoice_date']];
        }
        return Database::transaction(function () use ($orderId): array {
            $o = Database::one('SELECT invoice_number, invoice_date FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($o && $o['invoice_number']) {
                return [(string) $o['invoice_number'], (string) $o['invoice_date']];
            }
            $now = time();
            $fy = self::fy($now);
            $key = 'invoice.counter.' . $fy;
            Database::execute("INSERT INTO site_settings (skey, svalue) VALUES (?, '0') ON DUPLICATE KEY UPDATE svalue = svalue", [$key]);
            $n = (int) Database::value('SELECT svalue FROM site_settings WHERE skey = ? FOR UPDATE', [$key]) + 1;
            Database::execute('UPDATE site_settings SET svalue = ? WHERE skey = ?', [(string) $n, $key]);
            $no = self::config()['prefix'] . '/' . $fy . '/' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $date = date('Y-m-d H:i:s', $now);
            Database::execute('UPDATE orders SET invoice_number = ?, invoice_date = ? WHERE id = ?', [$no, $date, $orderId]);
            Orders::event($orderId, 'invoice', 'Invoice ' . $no . ' made.', ['name' => 'Invoice']);
            return [$no, $date];
        });
    }

    /** Everything the invoice page shows. */
    public static function build(int $orderId): array
    {
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [$orderId]);
        if (!$o) {
            throw new ApiException('Order not found.', 404);
        }
        if ((int) $o['is_draft'] === 1) {
            throw new ApiException('A draft has no invoice. Create the order first.', 409);
        }
        $items = Database::all('SELECT * FROM order_items WHERE order_id = ? ORDER BY id', [$orderId]);
        if (!$items) {
            throw new ApiException('This order has no products saved, so an invoice cannot be made.', 409);
        }
        [$no, $date] = self::number($orderId);
        $cfg = self::config();
        $known = Gst::forProducts(array_map(static fn($i) => (int) $i['product_id'], $items));
        $gcfg = Gst::config();
        $included = (string) ($o['tax_included'] ?? '1') !== '0';

        $myState = $cfg['state'];
        $theirState = self::matchState((string) $o['ship_state']);
        $inter = $theirState !== '' && $theirState !== $myState;

        // order discount (coupon / admin discount) = total discount - what is already inside the lines
        $lineDisc = array_sum(array_map(static fn($i) => (int) round((float) $i['discount'] * 100), $items));
        $orderDisc = max(0, (int) round((float) $o['discount_total'] * 100) - $lineDisc);
        $gross = [];
        foreach ($items as $k => $i) {
            $gross[$k] = max(0, (int) round((float) $i['price'] * 100) * (int) $i['quantity'] - (int) round((float) $i['discount'] * 100));
        }
        $sumGross = array_sum($gross);
        $rows = [];
        $mainRate = 0.0;
        $mainAmt = -1;
        $shared = 0;
        $last = array_key_last($gross);
        foreach ($items as $k => $i) {
            $share = $sumGross > 0 ? ($k === $last ? $orderDisc - $shared : (int) round($orderDisc * $gross[$k] / $sumGross)) : 0;
            $shared += $share;
            $amt = max(0, $gross[$k] - $share);
            $rate = $i['gst_rate'] !== null ? (float) $i['gst_rate'] : (float) ($known[(int) $i['product_id']]['rate'] ?? $gcfg['rate']);
            $hsn = (string) ($i['hsn_code'] ?: ($known[(int) $i['product_id']]['hsn'] ?? $gcfg['hsn']));
            if (!$gcfg['on']) {
                $rate = 0.0;
            }
            [$taxable, $tax] = self::split($amt, $rate, $included);
            if ($amt > $mainAmt) {
                $mainAmt = $amt;
                $mainRate = $rate;
            }
            $qty = max(1, (int) $i['quantity']);
            $rows[] = [
                'title' => trim((string) preg_replace('/\s*\|\s*TMPerfumehouse\s*$/i', '', (string) $i['title'])) . ($i['variant_title'] ? ' (' . $i['variant_title'] . ')' : ''),
                'sku' => (string) $i['sku'], 'hsn' => $hsn, 'qty' => $qty,
                'mrp' => (int) round((float) $i['price'] * 100), 'discount' => (int) round((float) $i['discount'] * 100) + $share,
                'rate' => $rate, 'taxable' => $taxable, 'tax' => $tax, 'amount' => $taxable + $tax,
            ];
        }
        foreach ([['Shipping charges', (float) $o['shipping_total']], ['COD charges', (float) $o['cod_fee']]] as [$label, $rs]) {
            $amt = (int) round($rs * 100);
            if ($amt > 0) {
                [$taxable, $tax] = self::split($amt, $mainRate, true);   // charges are always the final amount
                $rows[] = ['title' => $label, 'sku' => '', 'hsn' => '9965', 'qty' => 1, 'mrp' => $amt, 'discount' => 0, 'rate' => $mainRate, 'taxable' => $taxable, 'tax' => $tax, 'amount' => $amt, 'charge' => true];
            }
        }
        $taxable = array_sum(array_column($rows, 'taxable'));
        $tax = array_sum(array_column($rows, 'tax'));
        $total = (int) round((float) $o['total'] * 100);
        $round = $total - $taxable - $tax;

        // GST summary by rate (what a CA needs)
        $byRate = [];
        foreach ($rows as $r) {
            $k = (string) $r['rate'];
            $byRate[$k] ??= ['rate' => $r['rate'], 'taxable' => 0, 'tax' => 0];
            $byRate[$k]['taxable'] += $r['taxable'];
            $byRate[$k]['tax'] += $r['tax'];
        }
        $summary = array_values(array_map(static function ($x) use ($inter) {
            $half = intdiv($x['tax'], 2);
            return $x + ($inter ? ['igst' => $x['tax'], 'cgst' => 0, 'sgst' => 0] : ['igst' => 0, 'cgst' => $half, 'sgst' => $x['tax'] - $half]);
        }, $byRate));
        usort($summary, static fn($a, $b) => $a['rate'] <=> $b['rate']);

        // payments
        $pays = [];
        foreach (Database::all("SELECT gateway, gateway_txn_id, amount, status, created_at FROM order_payments WHERE order_id = ? AND status IN ('success', 'collected') ORDER BY id", [$orderId]) as $p) {
            $pays[] = ['how' => self::payName((string) $p['gateway']), 'ref' => (string) $p['gateway_txn_id'], 'amount' => (int) round((float) $p['amount'] * 100), 'at' => (string) $p['created_at']];
        }
        $paid = (int) round((float) $o['amount_paid'] * 100);
        $listed = array_sum(array_column($pays, 'amount'));
        if ($paid > $listed) {          // money recorded on the order without a gateway line (UPI / bank typed in the admin)
            array_unshift($pays, ['how' => $o['pay_mode'] === 'paid' ? 'UPI / bank transfer' : 'Paid', 'ref' => (string) ($o['payment_ref'] ?? ''), 'amount' => $paid - $listed, 'at' => '']);
        }
        $due = max(0, $total - $paid);
        $cod = $o['payment_method'] === 'cod' || $o['pay_mode'] === 'cod';

        return [
            'seller' => $cfg + ['state_code' => self::STATES[$myState] ?? ''],
            'invoice' => ['number' => $no, 'date' => $date, 'order' => (string) $o['order_number'], 'order_date' => (string) $o['placed_at'],
                'place_of_supply' => $theirState !== '' ? $theirState . ' (' . self::STATES[$theirState] . ')' : (string) $o['ship_state'],
                'inter' => $inter, 'included' => $included, 'cancelled' => $o['fulfillment_status'] === 'cancelled'],
            'buyer' => [
                'name' => (string) $o['ship_name'], 'phone' => (string) $o['phone'], 'email' => (string) $o['email'],
                'address' => array_values(array_filter([(string) $o['ship_address1'], (string) $o['ship_address2'], trim($o['ship_city'] . ' - ' . $o['ship_pincode'], ' -'), (string) $o['ship_state']])),
            ],
            'rows' => $rows,
            'totals' => ['taxable' => $taxable, 'tax' => $tax, 'round' => $round, 'total' => $total, 'mismatch' => abs($round) > 100,
                'cgst' => $inter ? 0 : array_sum(array_column($summary, 'cgst')), 'sgst' => $inter ? 0 : array_sum(array_column($summary, 'sgst')), 'igst' => $inter ? $tax : 0,
                'words' => self::words($total)],
            'summary' => $summary,
            'payment' => ['lines' => $pays, 'paid' => $paid, 'due' => $due, 'cod' => $cod, 'status' => (string) $o['payment_status']],
        ];
    }

    /** [taxable, gst] of one amount (paise). */
    private static function split(int $amt, float $rate, bool $included): array
    {
        if ($rate <= 0) {
            return [$amt, 0];
        }
        if ($included) {
            $taxable = (int) round($amt * 100 / (100 + $rate));
            return [$taxable, $amt - $taxable];
        }
        return [$amt, (int) round($amt * $rate / 100)];
    }

    private static function matchState(string $s): string
    {
        $s = strtolower(trim($s));
        foreach (array_keys(self::STATES) as $name) {
            if (strtolower($name) === $s) {
                return $name;
            }
        }
        $alias = ['new delhi' => 'Delhi', 'nct of delhi' => 'Delhi', 'orissa' => 'Odisha', 'pondicherry' => 'Puducherry', 'uttaranchal' => 'Uttarakhand', 'j&k' => 'Jammu and Kashmir', 'jammu & kashmir' => 'Jammu and Kashmir', 'daman and diu' => 'Dadra and Nagar Haveli and Daman and Diu', 'dadra and nagar haveli' => 'Dadra and Nagar Haveli and Daman and Diu'];
        return $alias[$s] ?? '';
    }

    private static function payName(string $g): string
    {
        return ['easebuzz' => 'Online (Easebuzz)', 'phonepe' => 'Online (PhonePe)', 'test' => 'TEST payment (not real)', 'cod' => 'Cash on delivery (collected)'][$g] ?? ucfirst($g);
    }

    /** 152345 paise -> "Rupees One Thousand Five Hundred Twenty-Three and Forty-Five Paise Only" (Indian system: lakh, crore). */
    public static function words(int $paise): string
    {
        $r = intdiv($paise, 100);
        $p = $paise % 100;
        $t = 'Rupees ' . ($r === 0 ? 'Zero' : self::num($r)) . ($p > 0 ? ' and ' . self::num($p) . ' Paise' : '') . ' Only';
        return preg_replace('/\s+/', ' ', $t) ?? $t;
    }

    private static function num(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $two = static fn(int $x): string => $x < 20 ? $ones[$x] : $tens[intdiv($x, 10)] . ($x % 10 ? '-' . $ones[$x % 10] : '');
        $out = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand'], [100, 'Hundred']] as [$v, $w]) {
            if ($n >= $v) {
                $q = intdiv($n, $v);
                $out[] = ($q >= 100 ? self::num($q) : $two($q)) . ' ' . $w;
                $n %= $v;
            }
        }
        if ($n > 0) {
            $out[] = $two($n);
        }
        return implode(' ', $out);
    }
}
