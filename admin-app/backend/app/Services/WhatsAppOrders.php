<?php
/**
 * WhatsAppOrders: sends the customer a WhatsApp message when a website order is placed and paid.
 *
 *   - Uses the WhatsApp Cloud API (Meta) with the shop's own number: Phone number ID + a permanent token
 *     (System user token) + an approved message template. The token is saved encrypted (Core\Secret).
 *   - Template body variables, in this order: {{1}} customer name, {{2}} order number, then (if the template has them)
 *     {{3}} amount (e.g. 1,999) and {{4}} items (e.g. "Oud Wood 20ml x 2, Aqua 50ml x 1"). Setting wa.vars = 2, 3 or 4
 *     says how many the approved template has (Meta refuses a message with a different number).
 *   - One message per order (unique row). It is sent after the page reached the customer, so checkout is never
 *     slower. A failed message is tried again up to 3 times (5 minutes apart). The result is written on the order.
 *   - Incoming replies are not handled here: the number's webhook stays where it is (e.g. the HRMS).
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;
use App\Core\Secret;

final class WhatsAppOrders
{
    private const TICK_SECONDS = 60;
    private const MAX_TRIES = 3;

    private static bool $kick = false;
    private static bool $ready = false;

    /** Tests can put a function here instead of really calling Meta: fn(string $url, array $headers, string $body): array{status:int, body:string} */
    public static $http = null;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Database::execute("CREATE TABLE IF NOT EXISTS whatsapp_messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'queued',
            tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
            wa_id VARCHAR(150) NULL,
            error VARCHAR(300) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_wa_order (order_id),
            KEY idx_wa_status (status, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    // ------------------------------------------------------------------ settings

    /** How many body variables the template has: 2 (name, order), 3 (+ amount) or 4 (+ items). */
    public static function vars(): int
    {
        $v = (int) Orders::get('wa.vars', '0');
        if ($v >= 2 && $v <= 4) {
            return $v;
        }
        return Orders::get('wa.items', '0') === '1' ? 4 : 3;        // pages saved before this setting existed
    }

    /** @return array{on:bool, phone_id:string, template:string, lang:string, items:bool, vars:int, version:string, token_saved:bool} */
    public static function settings(): array
    {
        return [
            'on'          => Orders::get('wa.on', '0') === '1',
            'phone_id'    => Orders::get('wa.phone_id', ''),
            'template'    => Orders::get('wa.template', ''),
            'lang'        => Orders::get('wa.lang', 'en'),
            'items'       => self::vars() === 4,
            'vars'        => self::vars(),
            'version'     => Orders::get('wa.version', 'v23.0'),
            'token_saved' => self::token() !== '',
        ];
    }

    private static function token(): string
    {
        $box = Orders::get('wa.token', '');
        return $box === '' ? '' : Secret::decrypt($box);
    }

    public static function ready(): bool
    {
        $s = self::settings();
        return $s['phone_id'] !== '' && $s['template'] !== '' && $s['token_saved'];
    }

    public static function save(array $in): array
    {
        self::ensure();
        $phoneId = preg_replace('/\D/', '', (string) ($in['phone_id'] ?? '')) ?? '';
        if ($phoneId !== '' && (strlen($phoneId) < 5 || strlen($phoneId) > 30)) {
            throw new ApiException('The Phone number ID looks wrong. It is only digits, from Meta > WhatsApp > API setup.', 422);
        }
        $template = strtolower(trim((string) ($in['template'] ?? '')));
        if ($template !== '' && !preg_match('/^[a-z0-9_]{1,512}$/', $template)) {
            throw new ApiException('The template name is the short Meta name with small letters, digits and _ only, like order_received_thank_you (not the title shown in HRMS). Find it in WhatsApp Manager > Message templates, Name column.', 422);
        }
        $lang = trim((string) ($in['lang'] ?? 'en'));
        if (!preg_match('/^[A-Za-z]{2,3}(_[A-Za-z]{2,4})?$/', $lang)) {
            throw new ApiException('The language code looks wrong. Examples: en, en_US, hi, gu.', 422);
        }
        $version = trim((string) ($in['version'] ?? 'v23.0'));
        if (!preg_match('/^v\d{1,2}\.\d$/', $version)) {
            throw new ApiException('The API version looks wrong. Example: v23.0', 422);
        }
        $token = preg_replace('/\s+/', '', (string) ($in['token'] ?? '')) ?? '';
        if ($token !== '' && !preg_match('/^[A-Za-z0-9_\-.|]{20,1000}$/', $token)) {
            throw new ApiException('The token looks wrong. Paste the whole permanent token from Meta (System user).', 422);
        }

        Orders::set('wa.phone_id', $phoneId);
        Orders::set('wa.template', $template);
        Orders::set('wa.lang', $lang);
        Orders::set('wa.version', $version);
        $vars = isset($in['vars']) ? (int) $in['vars'] : (!empty($in['items']) ? 4 : 3);
        if ($vars < 2 || $vars > 4) {
            throw new ApiException('Choose how many variables your template has (2, 3 or 4).', 422);
        }
        Orders::set('wa.vars', (string) $vars);
        Orders::set('wa.items', $vars === 4 ? '1' : '0');
        if (!empty($in['token_clear'])) {
            Orders::set('wa.token', '');
        } elseif ($token !== '') {
            Orders::set('wa.token', Secret::encrypt($token));
        }
        $on = !empty($in['on']);
        if ($on && !self::ready()) {
            Orders::set('wa.on', '0');
            throw new ApiException('Saved, but it is still OFF: fill in the Phone number ID, the token and the template name first.', 422);
        }
        Orders::set('wa.on', $on ? '1' : '0');
        return self::settings();
    }

    /** The last messages, newest first, for the settings page. */
    public static function recent(int $n = 15): array
    {
        self::ensure();
        return array_map(static fn($r) => [
            'number' => (string) $r['order_number'], 'status' => (string) $r['status'], 'tries' => (int) $r['tries'],
            'error' => (string) ($r['error'] ?? ''), 'at' => (string) $r['updated_at'],
        ], Database::all('SELECT m.*, o.order_number FROM whatsapp_messages m JOIN orders o ON o.id = m.order_id ORDER BY m.id DESC LIMIT ' . max(1, min(50, $n))));
    }

    // ------------------------------------------------------------------ the message

    /** A website order was placed and paid: remember to send its message (once). */
    public static function queue(int $orderId): void
    {
        if (Orders::get('wa.on', '0') !== '1') {
            return;
        }
        self::ensure();
        Database::execute("INSERT IGNORE INTO whatsapp_messages (order_id, status) VALUES (?, 'queued')", [$orderId]);
        self::$kick = true;
    }

    /** Called at the end of requests. Cheap: does nothing unless an order was just queued or a minute has passed. */
    public static function tick(): void
    {
        $file = STORAGE_PATH . '/cache/whatsapp.tick';
        $last = @filemtime($file) ?: 0;
        if (!self::$kick && $last > time() - self::TICK_SECONDS) {
            return;
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @touch($file);
        if (Orders::get('wa.on', '0') !== '1') {
            return;
        }
        if (function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') {
            @fastcgi_finish_request();         // the customer already has the page; the message is sent after
        }
        try {
            self::run(10);
        } catch (\Throwable $e) {
            app_log('WhatsApp tick: ' . $e->getMessage());
        }
    }

    /** Sends the waiting messages (and tries failed ones again). @return array{sent:int, failed:int} */
    public static function run(int $limit = 10): array
    {
        $out = ['sent' => 0, 'failed' => 0];
        self::ensure();
        $rows = Database::all("SELECT * FROM whatsapp_messages
            WHERE status = 'queued'
               OR (status = 'failed' AND tries < ? AND updated_at < NOW() - INTERVAL 5 MINUTE)
               OR (status = 'sending' AND tries < ? AND updated_at < NOW() - INTERVAL 10 MINUTE)
            ORDER BY id LIMIT " . max(1, $limit), [self::MAX_TRIES, self::MAX_TRIES]);
        foreach ($rows as $m) {
            // take the row first, so two requests at the same moment cannot both send it
            $took = Database::execute("UPDATE whatsapp_messages SET status = 'sending', tries = tries + 1 WHERE id = ? AND status = ? AND updated_at = ?", [(int) $m['id'], (string) $m['status'], (string) $m['updated_at']]);
            if ($took === 0) {
                continue;
            }
            $oid = (int) $m['order_id'];
            $o = Database::one('SELECT * FROM orders WHERE id = ?', [$oid]);
            if (!$o) {
                Database::execute("UPDATE whatsapp_messages SET status = 'failed', tries = ?, error = 'order not found' WHERE id = ?", [self::MAX_TRIES, (int) $m['id']]);
                continue;
            }
            $tries = (int) $m['tries'] + 1;
            try {
                $waId = self::send((string) $o['phone'], self::params($o));
                Database::execute("UPDATE whatsapp_messages SET status = 'sent', wa_id = ?, error = NULL WHERE id = ?", [mb_substr($waId, 0, 150), (int) $m['id']]);
                Orders::event($oid, 'note', 'WhatsApp order message sent to the customer.', ['name' => 'WhatsApp']);
                $out['sent']++;
            } catch (\Throwable $e) {
                $err = mb_substr($e->getMessage(), 0, 300);
                Database::execute("UPDATE whatsapp_messages SET status = 'failed', error = ? WHERE id = ?", [$err, (int) $m['id']]);
                Orders::event($oid, 'note', 'WhatsApp order message not sent: ' . $err . ($tries < self::MAX_TRIES ? ' (will try again)' : ' (gave up after ' . self::MAX_TRIES . ' tries)'), ['name' => 'WhatsApp']);
                app_log('whatsapp send failed for order ' . $o['order_number'] . ': ' . $err);
                $out['failed']++;
            }
        }
        return $out;
    }

    /** The template variables for an order: name, order number, amount (+ items). */
    public static function params(array $o): array
    {
        $first = trim((string) strtok(trim((string) ($o['ship_name'] ?? '')), ' '));
        $p = [
            self::clean($first !== '' ? $first : 'Customer', 60),
            self::clean((string) $o['order_number'], 60),
        ];
        $n = self::vars();
        if ($n >= 3) {
            $p[] = self::amount((float) $o['total']);
        }
        if ($n >= 4) {
            $items = array_map(static fn($i) => trim($i['title'] . ($i['variant_title'] ? ' ' . $i['variant_title'] : '')) . ' x ' . (int) $i['quantity'],
                Database::all('SELECT title, variant_title, quantity FROM order_items WHERE order_id = ? ORDER BY id', [(int) $o['id']]));
            $p[] = self::clean($items ? implode(', ', $items) : 'your perfumes', 500);
        }
        return $p;
    }

    /** "1,999" or "1,999.50" (the template has the ₹ sign itself) */
    private static function amount(float $v): string
    {
        return preg_replace('/^Rs\.\s*/', '', Orders::inr($v)) ?? (string) $v;
    }

    /** WhatsApp refuses new lines, tabs and 4+ spaces inside a variable. */
    public static function clean(string $s, int $max): string
    {
        $s = preg_replace('/[\r\n\t]+/', ' ', $s) ?? '';
        $s = preg_replace('/ {2,}/', ' ', $s) ?? '';
        $s = trim($s);
        return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
    }

    /** Sends the template to a 10-digit Indian mobile. @return string the message id from Meta */
    public static function send(string $phone, array $params): string
    {
        $s = self::settings();
        return self::sendTemplate($phone, $s['template'], $s['lang'], $params);
    }

    /** Is the number set up (Phone number ID + token)? The abandoned-checkout reminder uses the same number. */
    public static function numberReady(): bool
    {
        return self::settings()['phone_id'] !== '' && self::token() !== '';
    }

    /**
     * Any approved template from the shop's number. $button = the dynamic part of a "Visit website" URL button (index 0), if the template has one.
     * @return string the message id from Meta
     */
    public static function sendTemplate(string $phone, string $template, string $lang, array $params, ?string $button = null): string
    {
        $to = Orders::phone10($phone);
        if (!preg_match('/^[6-9][0-9]{9}$/', $to)) {
            throw new ApiException('the customer mobile number is not a valid 10-digit number', 422);
        }
        $s = self::settings();
        $token = self::token();
        if ($s['phone_id'] === '' || $template === '' || $token === '') {
            throw new ApiException('WhatsApp is not set up (Phone number ID, token or template missing)', 422);
        }
        $components = [];
        if ($params) {
            $components[] = ['type' => 'body', 'parameters' => array_map(static fn($t) => ['type' => 'text', 'text' => (string) $t], array_values($params))];
        }
        if ($button !== null) {
            $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $button]]];
        }
        $body = json_encode([
            'messaging_product' => 'whatsapp',
            'to' => '91' . $to,
            'type' => 'template',
            'template' => ['name' => $template, 'language' => ['code' => $lang !== '' ? $lang : $s['lang']], 'components' => $components],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $url = 'https://graph.facebook.com/' . $s['version'] . '/' . rawurlencode($s['phone_id']) . '/messages';
        $r = self::http($url, ['Authorization: Bearer ' . $token, 'Content-Type: application/json'], (string) $body);
        $j = json_decode($r['body'], true);
        $id = is_array($j) ? (string) ($j['messages'][0]['id'] ?? '') : '';
        if ($r['status'] >= 200 && $r['status'] < 300 && $id !== '') {
            return $id;
        }
        $why = is_array($j) ? (string) ($j['error']['error_data']['details'] ?? $j['error']['message'] ?? '') : '';
        throw new ApiException('Meta said ' . ($r['status'] ?: 'no answer') . ($why !== '' ? ': ' . $why : ''), 502);
    }

    /** "Send test": the template with sample values to the given mobile. */
    public static function test(string $phone): array
    {
        $sample = array_slice(['Test', 'TEST-1001', '1,999', 'Sample perfume 20ml x 1'], 0, self::vars());
        $id = self::send($phone, $sample);
        return ['ok' => true, 'id' => $id];
    }

    private static function http(string $url, array $headers, string $body): array
    {
        if (is_callable(self::$http)) {
            return (self::$http)($url, $headers, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new ApiException('could not reach Meta (' . $err . ')', 502);
        }
        return ['status' => $code, 'body' => (string) $raw];
    }
}
