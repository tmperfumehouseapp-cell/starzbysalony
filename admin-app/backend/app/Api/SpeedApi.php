<?php
/** Online Store > Speed (owner only). */

declare(strict_types=1);

namespace App\Api;

use App\Theme\Speed;

final class SpeedApi
{
    public function get(array $in): array
    {
        return ['switches' => Speed::switches(), 'stats' => Speed::stats(), 'defaults' => Speed::DEFAULTS];
    }

    public function save(array $in): array
    {
        Speed::apply($in);
        app_log('speed settings saved');
        return ['switches' => Speed::switches(), 'stats' => Speed::stats()];
    }

    /** Saves every font and picture the theme uses on this server. Can take a minute or two. */
    public function warm(array $in): array
    {
        $report = Speed::warm();
        app_log('speed warm run');
        return ['report' => $report, 'stats' => Speed::stats()];
    }
}