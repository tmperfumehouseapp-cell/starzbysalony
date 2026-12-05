<?php
/** Analytics (owner only): visits, where visitors arrive from, WhatsApp taps by page. */

declare(strict_types=1);

namespace App\Api;

use App\Services\Analytics;

final class AnalyticsApi
{
    /** Params: range (today|yesterday|7d|30d|90d) or from + to */
    public function report(array $in): array
    {
        return Analytics::report($in);
    }

    /** Button "Put this top 30 first in All Perfume". Params: range or from + to (the dates chosen on the page). */
    public function top30(array $in): array
    {
        [$from, $to, $label] = Analytics::rangeOf($in);
        $s = \App\Services\AllTop30::apply($from, $to, 'button (' . $label . ', ' . (\App\Core\Auth::user()['name'] ?? 'admin') . ')');
        app_log('all perfume top 30 set from ' . $from . ' to ' . $to . ': ' . count($s['ids']) . ' products');
        return \App\Services\AllTop30::status();
    }
}
