<?php
/** "Login to check" offer lock (owner): settings + the Offer logins report. */

declare(strict_types=1);

namespace App\Api;

use App\Core\Database;
use App\Services\OfferLock;

final class OfferLockApi
{
    public function get(array $in): array
    {
        $s = OfferLock::settings();
        $names = [];
        if ($s['products']) {
            $ph = implode(',', array_fill(0, count($s['products']), '?'));
            foreach (Database::all("SELECT handle, title FROM products WHERE handle IN ($ph)", $s['products']) as $r) {
                $names[] = ['handle' => (string) $r['handle'], 'title' => (string) $r['title']];
            }
        }
        return ['settings' => $s, 'chosen' => $names, 'pct' => OfferLock::pct(), 'sms_ready' => \App\Services\Sms::ready()];
    }

    /** Params: mode (off|some|all), products [handles] */
    public function save(array $in): array
    {
        OfferLock::save($in);
        app_log('offer lock saved by ' . (\App\Core\Auth::user()['email'] ?? '?'));
        return $this->get([]);
    }

    /** Params: days (1..90) */
    public function report(array $in): array
    {
        return OfferLock::report((int) ($in['days'] ?? 7));
    }

    /** Product search for the picker. Params: q */
    public function products(array $in): array
    {
        $q = '%' . addcslashes(mb_substr(trim((string) ($in['q'] ?? '')), 0, 80), '%_\\') . '%';
        return ['products' => array_map(static fn($r) => ['handle' => (string) $r['handle'], 'title' => (string) $r['title']],
            Database::all("SELECT handle, title FROM products WHERE status = 'active' AND (title LIKE ? OR handle LIKE ?) ORDER BY units_sold DESC, id LIMIT 15", [$q, $q]))];
    }
}
