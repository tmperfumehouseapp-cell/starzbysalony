<?php
/** Marketing > Google Analytics (owner only). */

declare(strict_types=1);

namespace App\Api;

use App\Services\GoogleAnalytics;

final class GoogleAnalyticsApi
{
    public function get(array $in): array
    {
        return ['ga' => GoogleAnalytics::get()];
    }

    /** Params: id (G-XXXXXXXXXX), on */
    public function save(array $in): array
    {
        $c = GoogleAnalytics::save($in);
        app_log('google analytics settings saved (' . ($c['on'] ? 'on ' . $c['id'] : 'off') . ')');
        return ['ga' => $c];
    }
}
