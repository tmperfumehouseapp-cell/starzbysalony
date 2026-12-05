<?php
/**
 * Abandoned checkouts: people who verified their mobile number at checkout (OTP) or went to the payment screen,
 * but did not place an order afterwards. Newest first, last 30 days, one row per mobile number.
 */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;
use App\Services\Checkout;

final class AbandonedApi
{
    /**
     * Params: days (1..90, default 30) or day = today | yesterday (calendar day), all = 1 (every row, for the download)
     */
    public function list(array $in): array
    {
        Checkout::ensure();
        Checkout::lead('');          // makes sure the table exists (an empty number is not saved)
        $days = max(1, min(90, (int) ($in['days'] ?? 30)));
        $since = date('Y-m-d H:i:s', time() - $days * 86400);
        $until = date('Y-m-d H:i:s', time() + 60);
        $day = (string) ($in['day'] ?? '');
        if ($day === 'today') {
            $since = date('Y-m-d 00:00:00');
        } elseif ($day === 'yesterday') {
            $since = date('Y-m-d 00:00:00', strtotime('yesterday'));
            $until = date('Y-m-d 00:00:00');
        }
        $all = !empty($in['all']);
        $max = $all ? 5000 : 400;
        $ordered = static fn(string $phone, string $at): bool => (bool) Database::value(
            "SELECT 1 FROM orders WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? AND is_draft = 0 AND placed_at >= ? LIMIT 1", [$phone, $at]);
        $rows = [];
        // 1. went to the payment screen and did not pay
        foreach (Database::all("SELECT phone, name, method, total, snapshot, status, created_at FROM checkout_attempts
                WHERE created_at >= ? AND created_at < ? AND created_at < NOW() - INTERVAL 20 MINUTE AND status IN ('awaiting_payment', 'abandoned', 'failed') AND phone IS NOT NULL
                ORDER BY id DESC LIMIT $max", [$since, $until]) as $a) {
            $p = substr(preg_replace('/\D/', '', (string) $a['phone']) ?? '', -10);
            if (strlen($p) !== 10 || isset($rows[$p])) {
                continue;
            }
            $snap = json_decode((string) $a['snapshot'], true) ?: [];
            $rows[$p] = ['phone' => $p, 'name' => (string) $a['name'], 'at' => (string) $a['created_at'], 'step' => $a['status'] === 'failed' ? 'Payment failed' : 'Left at payment',
                'method' => (string) $a['method'], 'total' => (int) $a['total'],
                'items' => array_map(static fn($l) => ['title' => (string) ($l['title'] ?? ''), 'variant' => (string) ($l['variant'] ?? ''), 'qty' => (int) ($l['qty'] ?? 1)], (array) ($snap['lines'] ?? [])),
                'city' => (string) ($snap['address']['city'] ?? ''), 'state' => (string) ($snap['address']['state'] ?? ''), 'pincode' => (string) ($snap['address']['pincode'] ?? ''),
                'address' => trim((string) ($snap['address']['line1'] ?? '') . ((string) ($snap['address']['landmark'] ?? '') !== '' ? ', ' . $snap['address']['landmark'] : '')),
                'email' => (string) ($snap['email'] ?? '')];
        }
        // 2. verified the number by OTP and stopped before the payment screen
        foreach (Database::all("SELECT phone, items, total, updated_at FROM checkout_leads WHERE updated_at >= ? AND updated_at < ? AND updated_at < NOW() - INTERVAL 20 MINUTE ORDER BY updated_at DESC LIMIT $max", [$since, $until]) as $l) {
            $p = (string) $l['phone'];
            if (isset($rows[$p]) && $rows[$p]['at'] >= (string) $l['updated_at']) {
                continue;
            }
            $name = (string) (Database::value("SELECT ship_name FROM orders WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? ORDER BY id DESC LIMIT 1", [$p]) ?: '');
            $rows[$p] = ['phone' => $p, 'name' => $name, 'at' => (string) $l['updated_at'], 'step' => 'Verified number, no address yet', 'method' => '', 'total' => (int) $l['total'],
                'items' => json_decode((string) $l['items'], true) ?: [], 'city' => '', 'state' => '', 'pincode' => '', 'address' => '', 'email' => ''];
        }
        $out = [];
        foreach ($rows as $r) {
            if (!$ordered($r['phone'], $r['at'])) {
                $out[] = $r;
            }
        }
        usort($out, static fn($a, $b) => strcmp($b['at'], $a['at']));
        $value = array_sum(array_map(static fn($r) => $r['total'], $out));
        if ($all) {
            app_log('abandoned.download ' . count($out) . ' rows by ' . (\App\Core\Auth::user()['email'] ?? '?'));
        }
        return ['rows' => $all ? $out : array_slice($out, 0, 300), 'count' => count($out), 'value' => $value, 'days' => $days, 'day' => $day];
    }

    // ---- automatic WhatsApp reminder (Services/AbandonedWa.php)

    public function waGet(array $in): array
    {
        return \App\Services\AbandonedWa::status();
    }

    /** Params: on, template, template2, lang, link (body|button), delay (minutes), second */
    public function waSave(array $in): array
    {
        return \App\Services\AbandonedWa::save($in);
    }

    /** Params: phone (10 digits) */
    public function waTest(array $in): array
    {
        return \App\Services\AbandonedWa::test((string) ($in['phone'] ?? ''));
    }
}
