<?php
/**
 * WhatsAppApi: Settings > WhatsApp order message (owner only).
 *   whatsapp.get   settings (the token itself is never sent back, only "saved: yes/no") + the last messages
 *   whatsapp.save  {on, phone_id, token?, token_clear?, template, lang, items, version}
 *   whatsapp.test  {phone}  sends the template with sample values to that mobile
 */

declare(strict_types=1);

namespace App\Api;

use App\Services\WhatsAppOrders;

final class WhatsAppApi
{
    public function get(array $in): array
    {
        return ['settings' => WhatsAppOrders::settings(), 'recent' => WhatsAppOrders::recent(15)];
    }

    public function save(array $in): array
    {
        $s = WhatsAppOrders::save($in);
        app_log('whatsapp settings saved by ' . (\App\Core\Auth::user()['email'] ?? '?') . ' (on=' . ($s['on'] ? '1' : '0') . ')');
        return ['settings' => $s];
    }

    public function test(array $in): array
    {
        $phone = (string) ($in['phone'] ?? '');
        try {
            return WhatsAppOrders::test($phone);
        } catch (ApiException $e) {
            throw new ApiException('Not sent: ' . $e->getMessage(), 422);
        }
    }
}
