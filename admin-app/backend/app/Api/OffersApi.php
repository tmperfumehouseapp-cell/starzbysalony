<?php
/** Bundle deals page: the website offer cards' settings (offer name for WhatsApp, offer under "Add to cart"). Owner only. */

declare(strict_types=1);

namespace App\Api;

use App\Services\Offers;

final class OffersApi
{
    public function get(array $in): array
    {
        return Offers::settings();
    }

    public function save(array $in): array
    {
        $d = Offers::saveSettings((string) ($in['title'] ?? ''), (int) ($in['featured'] ?? 0), isset($in['msg']) ? (string) $in['msg'] : null, isset($in['msgs']) && is_array($in['msgs']) ? $in['msgs'] : null);
        app_log('offer card settings saved');
        return $d;
    }
}
