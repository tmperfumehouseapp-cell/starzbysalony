<?php
/** Discounts > Offer pages (owner only): "Build your gift box" pages for festivals, stock clearance, new arrivals. */

declare(strict_types=1);

namespace App\Api;

use App\Services\OfferPages;

final class OfferPagesApi
{
    public function list(array $in): array
    {
        return ['items' => OfferPages::all()];
    }

    public function get(array $in): array
    {
        return ['page' => OfferPages::get((int) ($in['id'] ?? 0)), 'meta' => OfferPages::meta()];
    }

    public function save(array $in): array
    {
        $p = OfferPages::save($in);
        app_log('offer page saved: /pages/' . $p['handle']);
        return ['page' => $p];
    }

    public function delete(array $in): array
    {
        OfferPages::delete((int) ($in['id'] ?? 0));
        return ['deleted' => true];
    }
}
