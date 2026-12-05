<?php
/** The GST invoice of an order (staff with order rights) and Settings > Invoices (owner). */

declare(strict_types=1);

namespace App\Api;

use App\Services\Invoice;

final class InvoiceApi
{
    /** Params: id (order id). Makes the invoice number the first time. */
    public function get(array $in): array
    {
        return Invoice::build((int) ($in['id'] ?? 0));
    }

    public function settings(array $in): array
    {
        return ['config' => Invoice::config(), 'states' => array_keys(Invoice::STATES)];
    }

    public function save(array $in): array
    {
        Invoice::save($in);
        return $this->settings([]);
    }
}
