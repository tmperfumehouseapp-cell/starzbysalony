<?php
/**
 * Admin > Reviews: every review (website, WhatsApp link, Judge.me) with the customer's name and mobile number,
 * approve / hide / reply / delete, and the "call this customer" list for 1-2 star reviews.
 * Access: Team & access > "Reviews & feedback" (view = see the list, edit = change reviews).
 */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;
use App\Services\Reviews;

final class FeedbackApi
{
    /** Params: filter (waiting|call|live|hidden|all), stars, photos, source, q, page. counts_only=1: just the numbers. */
    public function list(array $in): array
    {
        if (!empty($in['counts_only'])) {
            return ['counts' => Reviews::counts()];
        }
        return Reviews::adminList($in) + ['settings' => Reviews::settings()];
    }

    /** Params: id, status (published|pending|hidden) */
    public function status(array $in): array
    {
        return Reviews::setStatus((int) ($in['id'] ?? 0), (string) ($in['status'] ?? ''));
    }

    /** Params: id, text (empty = remove the reply) */
    public function reply(array $in): array
    {
        return Reviews::reply((int) ($in['id'] ?? 0), (string) ($in['text'] ?? ''));
    }

    /** Params: id, note, undo */
    public function called(array $in): array
    {
        $u = Auth::user() ?? [];
        return Reviews::called((int) ($in['id'] ?? 0), (string) ($u['name'] ?? $u['email'] ?? 'staff'), (string) ($in['note'] ?? ''), !empty($in['undo']));
    }

    /** Params: id */
    public function delete(array $in): array
    {
        return Reviews::delete((int) ($in['id'] ?? 0));
    }

    /** Params: order (TM12345 or the order id). The personal review link of that order, to send by WhatsApp. */
    public function link(array $in): array
    {
        $o = trim((string) ($in['order'] ?? ''));
        $id = ctype_digit($o) ? (int) $o : (int) \App\Core\Database::value('SELECT id FROM orders WHERE order_number = ? AND is_draft = 0', [strtoupper($o)]);
        if ($id <= 0) {
            throw new ApiException('Order not found. Type the order number, like TM10482.', 404);
        }
        return Reviews::linkFor($id);
    }

    /** Params: form, auto */
    public function settingsSave(array $in): array
    {
        return Reviews::saveSettings($in);
    }
}
