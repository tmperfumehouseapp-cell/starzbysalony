<?php
/** Settings > Activity log: who changed what (owner only). */

declare(strict_types=1);

namespace App\Api;

use App\Services\ActivityLog;

final class ActivityApi
{
    /** Params: user, area, date, result, q, page */
    public function list(array $in): array
    {
        return ActivityLog::list($in);
    }
}
