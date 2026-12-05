<?php
/**
 * Abandoned checkout reminder on WhatsApp (Orders > Abandoned checkouts > Automatic WhatsApp reminder).
 *
 *   - Who: people who reached the payment screen and did not pay ("Left at payment"), with a valid mobile.
 *   - When: 5 minutes after they left (setting ab.delay), only if that mobile has not ordered since. One message per
 *     mobile per 24 hours, even when they tried several times.
 *   - What: the shop's approved WhatsApp template (Meta Cloud API, same number + key as the order message), with
 *     {{1}} first name and a one-tap link back to their cart: a checkout link (/o/TOKEN, works 72 hours) holding exactly
 *     the perfumes they left. The link goes in body {{2}} or in a "Visit website" button (setting ab.link).
 *   - Second reminder: 24 hours after the first, only if they still have not ordered (setting ab.second).
 * Runs after the page reached the visitor (store.php), at most once a minute; a failed message is tried again
 * twice, 5 minutes apart.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;
use App\Core\Database;

final class AbandonedWa
{
    private const TICK = 60;
    private const MAX_TRIES = 3;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        Orders::ensure();
        Checkout::ensure();
        if (Orders::get('ab.schema', '') !== '1') {
            Database::execute("CREATE TABLE IF NOT EXISTS abandoned_wa (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                attempt_id BIGINT UNSIGNED NOT NULL,
                phone CHAR(10) NOT NULL,
                name VARCHAR(150) NULL,
                link_token VARCHAR(20) NULL,
                total INT UNSIGNED NOT NULL DEFAULT 0,
                left_at DATETIME NOT NULL,
                first_status VARCHAR(10) NOT NULL DEFAULT 'queued',
                first_at DATETIME NULL,
                first_tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
                second_status VARCHAR(10) NULL,
                second_at DATETIME NULL,
                second_tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
                error VARCHAR(400) NULL,
                ordered TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id), UNIQUE KEY uq_ab_attempt (attempt_id), KEY idx_ab_phone (phone, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            Orders::set('ab.schema', '1');
        }
        self::$ready = true;
    }

    public static function settings(): array
    {
        return [
            'on' => Orders::get('ab.on', '0') === '1',
            'template' => Orders::get('ab.template', ''), 'template2' => Orders::get('ab.template2', ''),
            'lang' => Orders::get('ab.lang', '') ?: 'en',
            'link' => Orders::get('ab.link', 'body') === 'button' ? 'button' : 'body',
            'delay' => max(1, min(120, (int) (Orders::get('ab.delay', '') ?: '5'))),
            'second' => (Orders::get('ab.second', '') ?: '1') === '1',
            'number_ready' => WhatsAppOrders::numberReady(),
        ];
    }

    public static function save(array $in): array
    {
        $tpl = static function ($v): string {
            $v = trim(preg_replace('/[\s-]+/', '_', strtolower(trim((string) $v))) ?? '', '_');      // "cart reminder" (title in HRMS) -> cart_reminder
            if ($v !== '' && !preg_match('/^[a-z0-9_]{1,512}$/', $v)) {
                throw new ApiException('The template name is the short Meta name with small letters, digits and _ only, like cart_reminder.', 422);
            }
            return $v;
        };
        $t1 = $tpl($in['template'] ?? '');
        $t2 = $tpl($in['template2'] ?? '');
        $lang = trim((string) ($in['lang'] ?? '')) ?: 'en';
        if (!preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $lang)) {
            throw new ApiException('Language code like en, en_US or hi.', 422);
        }
        $on = !empty($in['on']);
        if ($on && ($t1 === '' || !WhatsAppOrders::numberReady())) {
            throw new ApiException(!WhatsAppOrders::numberReady()
                ? 'Set up the WhatsApp number first (Settings > WhatsApp order message: Phone number ID + key).'
                : 'Type the template name first.', 422);
        }
        Orders::set('ab.template', $t1);
        Orders::set('ab.template2', $t2);
        Orders::set('ab.lang', $lang);
        Orders::set('ab.link', ($in['link'] ?? '') === 'button' ? 'button' : 'body');
        Orders::set('ab.delay', (string) max(1, min(120, (int) ($in['delay'] ?? 5))));
        Orders::set('ab.second', !empty($in['second']) ? '1' : '0');
        if ($on && Orders::get('ab.on', '0') !== '1') {
            Orders::set('ab.since', date('Y-m-d H:i:s'));          // never message people who left before it was switched on
        }
        Orders::set('ab.on', $on ? '1' : '0');
        return self::status();
    }

    /** Settings + what happened lately (for the admin card). */
    public static function status(): array
    {
        self::ensure();
        $c = Database::one("SELECT SUM(first_status = 'sent' AND first_at >= CURDATE()) s1, SUM(second_status = 'sent' AND second_at >= CURDATE()) s2,
            SUM(ordered = 1 AND first_status = 'sent' AND created_at >= CURDATE() - INTERVAL 7 DAY) won, SUM(first_status = 'sent' AND created_at >= CURDATE() - INTERVAL 7 DAY) sent7 FROM abandoned_wa") ?? [];
        $recent = array_map(static fn($r) => [
            'phone' => substr((string) $r['phone'], 0, 5) . ' •••' . substr((string) $r['phone'], -2), 'name' => (string) $r['name'], 'total' => (int) $r['total'],
            'first' => (string) $r['first_status'], 'first_at' => (string) $r['first_at'], 'second' => (string) $r['second_status'], 'ordered' => (bool) $r['ordered'],
            'error' => (string) $r['error'],
        ], Database::all('SELECT * FROM abandoned_wa ORDER BY id DESC LIMIT 15'));
        // the orders that came after a reminder (7 days): which order, how much, how long after the message
        $won = [];
        foreach (Database::all("SELECT * FROM abandoned_wa WHERE ordered = 1 AND first_status = 'sent' AND created_at >= CURDATE() - INTERVAL 7 DAY ORDER BY id DESC LIMIT 50") as $r) {
            $o = Database::one("SELECT id, order_number, total, placed_at, payment_method FROM orders WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? AND is_draft = 0 AND placed_at >= ? ORDER BY id LIMIT 1", [(string) $r['phone'], (string) $r['left_at']]);
            if ($o) {
                $won[] = ['id' => (int) $o['id'], 'number' => (string) $o['order_number'], 'total' => (float) $o['total'], 'cod' => (string) $o['payment_method'] === 'cod',
                    'placed_at' => (string) $o['placed_at'], 'sent_at' => (string) $r['first_at'], 'name' => (string) $r['name'],
                    'after_second' => (string) $r['second_status'] === 'sent' && (string) $r['second_at'] !== '' && (string) $o['placed_at'] >= (string) $r['second_at']];
            }
        }
        return self::settings() + ['won' => $won, 'today' => (int) ($c['s1'] ?? 0), 'today2' => (int) ($c['s2'] ?? 0), 'won7' => (int) ($c['won'] ?? 0), 'sent7' => (int) ($c['sent7'] ?? 0), 'recent' => $recent];
    }

    /** The template's variables: {{1}} first name (+ {{2}} the link when it goes in the text). */
    private static function params(array $r, string $url): array
    {
        $first = trim((string) strtok(trim((string) ($r['name'] ?? '')), ' '));
        $p = [WhatsAppOrders::clean($first !== '' ? ucfirst(mb_strtolower($first)) : 'there', 60)];
        if (self::settings()['link'] === 'body') {
            $p[] = $url;
        }
        return $p;
    }

    private static function send(array $r, string $template): string
    {
        $s = self::settings();
        $url = CheckoutLinks::url((string) $r['link_token']);
        return WhatsAppOrders::sendTemplate((string) $r['phone'], $template, $s['lang'], self::params($r, $url), $s['link'] === 'button' ? (string) $r['link_token'] : null);
    }

    /** Has this mobile ordered since $at? */
    private static function ordered(string $phone, string $at): bool
    {
        return (bool) Database::value("SELECT 1 FROM orders WHERE RIGHT(REPLACE(REPLACE(phone, ' ', ''), '+', ''), 10) = ? AND is_draft = 0 AND placed_at >= ? LIMIT 1", [$phone, $at]);
    }

    public static function tick(): void
    {
        $file = STORAGE_PATH . '/cache/abandoned-wa.tick';
        if ((@filemtime($file) ?: 0) > time() - self::TICK) {
            return;
        }
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @touch($file);
        if (Orders::get('ab.on', '0') !== '1') {
            return;
        }
        if (function_exists('fastcgi_finish_request') && PHP_SAPI !== 'cli') {
            @fastcgi_finish_request();
        }
        try {
            self::run();
        } catch (\Throwable $e) {
            app_log('abandoned WhatsApp: ' . $e->getMessage());
        }
    }

    /** One round: pick up new abandoned checkouts, send first messages, then second reminders. @return array counts */
    public static function run(int $limit = 10): array
    {
        self::ensure();
        $s = self::settings();
        $out = ['queued' => 0, 'sent' => 0, 'second' => 0, 'failed' => 0, 'skipped' => 0];
        if (!$s['on'] || $s['template'] === '') {
            return $out;
        }
        // one run at a time: two visitors' requests ending together must not both make the same cart link
        if ((int) Database::value("SELECT GET_LOCK('tm_abandoned_wa', 0)") !== 1) {
            return $out;
        }
        try {
            return self::runLocked($s, $out, $limit);
        } finally {
            Database::value("SELECT RELEASE_LOCK('tm_abandoned_wa')");
        }
    }

    private static function runLocked(array $s, array $out, int $limit): array
    {
        $since = max(Orders::get('ab.since', '2000-01-01 00:00:00'), date('Y-m-d H:i:s', time() - 86400));

        // 1. new: left at payment at least N minutes ago, the newest try per mobile, not messaged in the last 24 hours
        foreach (Database::all("SELECT a.* FROM checkout_attempts a LEFT JOIN abandoned_wa w ON w.attempt_id = a.id
                WHERE a.status IN ('awaiting_payment', 'abandoned', 'failed') AND a.phone IS NOT NULL AND w.id IS NULL
                  AND a.cart_token NOT LIKE 'paylink:%'
                  AND a.created_at >= ? AND a.created_at < NOW() - INTERVAL " . (int) $s['delay'] . " MINUTE
                ORDER BY a.id DESC LIMIT 40", [$since]) as $a) {
            $p = Orders::phone10((string) $a['phone']);
            if (!preg_match('/^[6-9]\d{9}$/', $p)) {
                continue;
            }
            $newer = (int) Database::value("SELECT COUNT(*) FROM checkout_attempts WHERE RIGHT(REPLACE(phone, '+', ''), 10) = ? AND id > ?", [$p, (int) $a['id']]);
            $recent = (int) Database::value('SELECT COUNT(*) FROM abandoned_wa WHERE phone = ? AND created_at > NOW() - INTERVAL 24 HOUR', [$p]);
            if ($newer > 0 || $recent > 0 || self::ordered($p, (string) $a['created_at'])) {
                // a newer try (that one is used), already messaged today, or already ordered: remember it so it is not checked again
                Database::execute("INSERT IGNORE INTO abandoned_wa (attempt_id, phone, name, left_at, first_status, ordered) VALUES (?, ?, ?, ?, 'skipped', ?)",
                    [(int) $a['id'], $p, mb_substr((string) $a['name'], 0, 150), (string) $a['created_at'], self::ordered($p, (string) $a['created_at']) ? 1 : 0]);
                $out['skipped']++;
                continue;
            }
            $snap = json_decode((string) $a['snapshot'], true) ?: [];
            $lines = array_values(array_filter(array_map(static fn($l) => ['variant_id' => (int) ($l['variant_id'] ?? 0), 'qty' => (int) ($l['qty'] ?? 1)], (array) ($snap['lines'] ?? [])), static fn($l) => $l['variant_id'] > 0));
            $token = null;
            $err = null;
            try {
                $link = CheckoutLinks::create($lines, [], $p, (string) $a['name'], 0, 'ab-' . (int) $a['id'], 0);
                $token = (string) $link['token'];
            } catch (\Throwable $e) {
                $err = 'no cart link: ' . $e->getMessage();
            }
            Database::execute('INSERT IGNORE INTO abandoned_wa (attempt_id, phone, name, link_token, total, left_at, first_status, error) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [(int) $a['id'], $p, mb_substr((string) $a['name'], 0, 150), $token, (int) $a['total'], (string) $a['created_at'], $token ? 'queued' : 'skipped', $err !== null ? mb_substr($err, 0, 400) : null]);
            $out['queued'] += $token ? 1 : 0;
        }

        // 2. first messages (and tries again after a failure)
        foreach (Database::all("SELECT * FROM abandoned_wa WHERE (first_status = 'queued' OR (first_status = 'failed' AND first_tries < ? AND updated_at < NOW() - INTERVAL 5 MINUTE))
                AND created_at > NOW() - INTERVAL 24 HOUR ORDER BY id LIMIT " . max(1, $limit), [self::MAX_TRIES]) as $r) {
            if (self::ordered((string) $r['phone'], (string) $r['left_at'])) {
                Database::execute("UPDATE abandoned_wa SET first_status = 'skipped', ordered = 1 WHERE id = ?", [(int) $r['id']]);
                continue;
            }
            if (Database::execute("UPDATE abandoned_wa SET first_status = 'sending', first_tries = first_tries + 1 WHERE id = ? AND first_status = ?", [(int) $r['id'], (string) $r['first_status']]) !== 1) {
                continue;
            }
            try {
                self::send($r, $s['template']);
                Database::execute("UPDATE abandoned_wa SET first_status = 'sent', first_at = NOW(), error = NULL WHERE id = ?", [(int) $r['id']]);
                $out['sent']++;
            } catch (\Throwable $e) {
                Database::execute("UPDATE abandoned_wa SET first_status = 'failed', error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 400), (int) $r['id']]);
                $out['failed']++;
            }
        }

        // 3. second reminder 24 hours after the first, while the cart link still works
        if ($s['second']) {
            $t2 = $s['template2'] !== '' ? $s['template2'] : $s['template'];
            foreach (Database::all("SELECT * FROM abandoned_wa WHERE first_status = 'sent' AND ordered = 0
                    AND (second_status IS NULL OR (second_status = 'failed' AND second_tries < ? AND updated_at < NOW() - INTERVAL 5 MINUTE))
                    AND first_at < NOW() - INTERVAL 24 HOUR AND first_at > NOW() - INTERVAL 48 HOUR ORDER BY id LIMIT " . max(1, $limit), [self::MAX_TRIES]) as $r) {
                if (self::ordered((string) $r['phone'], (string) $r['left_at'])) {
                    Database::execute("UPDATE abandoned_wa SET second_status = 'skipped', ordered = 1 WHERE id = ?", [(int) $r['id']]);
                    continue;
                }
                if (Database::execute("UPDATE abandoned_wa SET second_status = 'sending', second_tries = second_tries + 1 WHERE id = ? AND (second_status IS NULL OR second_status = 'failed')", [(int) $r['id']]) !== 1) {
                    continue;
                }
                try {
                    self::send($r, $t2);
                    Database::execute("UPDATE abandoned_wa SET second_status = 'sent', second_at = NOW(), error = NULL WHERE id = ?", [(int) $r['id']]);
                    $out['second']++;
                } catch (\Throwable $e) {
                    Database::execute("UPDATE abandoned_wa SET second_status = 'failed', error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 400), (int) $r['id']]);
                    $out['failed']++;
                }
            }
        }

        // 4. note who came back and ordered (for "won back" on the admin card)
        foreach (Database::all("SELECT id, phone, left_at FROM abandoned_wa WHERE ordered = 0 AND first_status = 'sent' AND created_at > NOW() - INTERVAL 7 DAY LIMIT 50") as $r) {
            if (self::ordered((string) $r['phone'], (string) $r['left_at'])) {
                Database::execute('UPDATE abandoned_wa SET ordered = 1 WHERE id = ?', [(int) $r['id']]);
            }
        }
        return $out;
    }

    /** "Send a test" to the owner's mobile with a sample cart link. */
    public static function test(string $phone): array
    {
        $s = self::settings();
        if ($s['template'] === '') {
            throw new ApiException('Type the template name first.', 422);
        }
        $v = (int) Database::value("SELECT v.id FROM product_variants v JOIN products p ON p.id = v.product_id WHERE p.status = 'active' ORDER BY p.units_sold DESC LIMIT 1");
        $link = CheckoutLinks::create([['variant_id' => $v, 'qty' => 1]], [], Orders::phone10($phone), 'Test', 0, '', 0);
        $id = self::send(['phone' => $phone, 'name' => 'Test', 'link_token' => $link['token']], $s['template']);
        return ['ok' => true, 'id' => $id, 'link' => CheckoutLinks::url((string) $link['token'])];
    }
}
