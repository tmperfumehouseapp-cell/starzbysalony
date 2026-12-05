<?php
/**
 * "Who changed what": every save in the admin is written down with the person, time, device and,
 * for the main things (products, orders, bundle deals, offer pages, team), what was before and after.
 * Called by the API Dispatcher. Never stops a save: if writing the log fails, the save still works.
 * Kept 1 year.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

final class ActivityLog
{
    /** action => [area, words] */
    private const NAMES = [
        'auth.login' => ['Login', 'Logged in'], 'auth.logout' => ['Login', 'Logged out'], 'auth.setup' => ['Login', 'Created the owner account'],
        'orders.change_size' => ['Orders', 'Changed the size of a line'],
        'products.save' => ['Products', 'Edited product'], 'products.media_upload' => ['Products', 'Added a picture to product'], 'products.duplicate' => ['Products', 'Duplicated a product'],
        'products.import' => ['Products', 'Imported products from CSV'], 'collections.save_products' => ['Products', 'Changed products in collection'],
        'menu.save' => ['Online store', 'Changed the menu'], 'menu.upload' => ['Online store', 'Uploaded a menu picture'],
        'themes.import_start' => ['Online store', 'Started a theme import'], 'themes.import_step' => ['Online store', 'Theme import step'],
        'themes.publish' => ['Online store', 'Published a theme'], 'themes.duplicate' => ['Online store', 'Duplicated a theme'],
        'themes.rename' => ['Online store', 'Renamed a theme'], 'themes.delete' => ['Online store', 'Deleted a theme'],
        'themefiles.save' => ['Online store', 'Edited a theme file'], 'themefiles.create' => ['Online store', 'Created a theme file'],
        'themefiles.delete' => ['Online store', 'Deleted a theme file'], 'themefiles.restore' => ['Online store', 'Restored a theme file'],
        'facts.save' => ['Online store', 'Changed Facts & numbers'], 'facts.wa_save' => ['Online store', 'Changed WhatsApp numbers'],
        'filters.save' => ['Online store', 'Saved a collection filter'], 'filters.reorder' => ['Online store', 'Reordered filters'],
        'filters.toggle' => ['Online store', 'Turned a filter on/off'], 'filters.delete' => ['Online store', 'Deleted a filter'],
        'filters.reindex' => ['Online store', 'Rebuilt filters'], 'cartbuilder.save' => ['Online store', 'Changed the cart'],
        'cartbuilder.reset' => ['Online store', 'Reset the cart design'],
        'orders.save' => ['Orders', 'Saved order'], 'orders.delete_draft' => ['Orders', 'Deleted draft'],
        'orders.status' => ['Orders', 'Changed order status'], 'orders.delete' => ['Orders', 'Deleted order'],
        'orders.link_cancel' => ['Orders', 'Cancelled a payment link'], 'orders.link_extend' => ['Orders', 'Extended a payment link'],
        'orders.link_sent' => ['Orders', 'Sent a payment link'], 'orders.settings_save' => ['Settings', 'Changed order settings'],
        'bundles.save' => ['Discounts', 'Saved bundle deal'], 'bundles.toggle' => ['Discounts', 'Turned bundle deal on/off'],
        'bundles.delete' => ['Discounts', 'Deleted bundle deal'], 'bundles.settings_save' => ['Discounts', 'Changed bundle settings'],
        'offerpages.save' => ['Discounts', 'Saved offer page'], 'offerpages.delete' => ['Discounts', 'Deleted offer page'],
        'offers.save' => ['Discounts', 'Changed offer card settings'],
        'cards.save' => ['Online store', 'Saved a card'], 'cards.toggle' => ['Online store', 'Turned a card on/off'],
        'cards.duplicate' => ['Online store', 'Duplicated a card'], 'cards.delete' => ['Online store', 'Deleted a card'],
        'checkout.save' => ['Settings', 'Changed payments & checkout'], 'checkout.easebuzz_test' => ['Settings', 'Tested Easebuzz'],
        'checkout.phonepe_test' => ['Settings', 'Tested PhonePe'], 'checkout.cashfree_test' => ['Settings', 'Tested Cashfree'], 'pixel.save' => ['Marketing', 'Changed Meta Pixel'],
        'speed.save' => ['Online store', 'Changed speed settings'], 'speed.warm' => ['Online store', 'Warmed the page cache'],
        'team.save' => ['Team', 'Saved team member'], 'team.set_active' => ['Team', 'Switched a team member on/off'],
        'team.reset_password' => ['Team', 'Reset a password'],
        'auth.device_code' => ['Login', 'Used a backup code on a new device'],
        'devices.approve' => ['Team', 'Approved a device'], 'devices.block' => ['Team', 'Blocked a device'],
        'devices.remove' => ['Team', 'Removed a device'], 'devices.codes' => ['Team', 'Made new backup codes'],
        'apikeys.create' => ['Settings', 'Created an API key'], 'apikeys.update' => ['Settings', 'Changed an API key'],
        'apikeys.set_active' => ['Settings', 'Switched an API key on/off'], 'apikeys.delete' => ['Settings', 'Deleted an API key'],
        'customerlogin.save' => ['Settings', 'Changed customer login'], 'customerlogin.test' => ['Settings', 'Sent a test OTP'],
        'invoice.save' => ['Settings', 'Changed invoice settings'], 'taxes.save' => ['Settings', 'Changed taxes (GST)'],
        'shiprocket.connect' => ['Shipping', 'Connected Shiprocket'], 'shiprocket.disconnect' => ['Shipping', 'Disconnected Shiprocket'],
        'shiprocket.save' => ['Shipping', 'Changed Shiprocket settings'], 'shiprocket.pickups' => ['Shipping', 'Changed pickup addresses'],
        'shiprocket.sync' => ['Shipping', 'Synced with Shiprocket'], 'shiprocket.order_push' => ['Shipping', 'Sent order to Shiprocket'],
        'shiprocket.order_awb' => ['Shipping', 'Got AWB / courier'], 'shiprocket.order_pickup' => ['Shipping', 'Booked a pickup'],
        'shiprocket.order_cancel' => ['Shipping', 'Cancelled shipment'],
        'custom.save' => ['Products', 'Saved custom data'], 'custom.delete' => ['Products', 'Deleted custom data'],
        'custom.upload' => ['Products', 'Uploaded a custom data file'], 'custom.sync_start' => ['Products', 'Started custom data copy from Shopify'],
        'import.run' => ['Products', 'Ran the Shopify import'], 'import.reset' => ['Products', 'Reset the Shopify import'],
        'import.retry' => ['Products', 'Retried the Shopify import'],
        'import.sync_new' => ['Products', 'Copied new products, collections and menus from Shopify'],
    ];

    /** Not worth a line: they only read, print or check something. */
    private const SKIP = ['cartbuilder.sample', 'orders.preview', 'bundles.simulate', 'shiprocket.order_label', 'shiprocket.order_invoice',
        'shiprocket.order_track', 'themes.import_step', 'import.run', 'auth.device_wait'];

    /** action => [table, name column]: the row is read before and after, and the changed fields are written down. */
    private const SNAP = [
        'products.save' => ['products', 'title'], 'orders.save' => ['orders', 'order_number'], 'orders.status' => ['orders', 'order_number'],
        'orders.delete' => ['orders', 'order_number'], 'orders.delete_draft' => ['orders', 'order_number'],
        'bundles.save' => ['bundle_deals', 'name'], 'bundles.toggle' => ['bundle_deals', 'name'], 'bundles.delete' => ['bundle_deals', 'name'],
        'offerpages.save' => ['offer_pages', 'title'], 'offerpages.delete' => ['offer_pages', 'title'],
        'team.save' => ['admin_users', 'name'], 'team.set_active' => ['admin_users', 'name'], 'team.reset_password' => ['admin_users', 'name'],
    ];

    /** Fields never shown (secrets) or not useful. */
    private const HIDE = '/pass|hash|secret|token|key|otp|search_text|updated_at|created_at|last_login|draft_json/i';
    private const LONG = 300;

    private static bool $ensured = false;

    public static function ensure(): void
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        Database::execute("CREATE TABLE IF NOT EXISTS activity_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            user_id BIGINT UNSIGNED NULL,
            user_name VARCHAR(190) NOT NULL DEFAULT '',
            action VARCHAR(64) NOT NULL,
            area VARCHAR(40) NOT NULL DEFAULT '',
            summary VARCHAR(500) NOT NULL DEFAULT '',
            target_id BIGINT UNSIGNED NULL,
            changes_json MEDIUMTEXT NULL,
            ok TINYINT(1) NOT NULL DEFAULT 1,
            ip VARCHAR(45) NOT NULL DEFAULT '',
            device VARCHAR(120) NOT NULL DEFAULT '',
            PRIMARY KEY (id), KEY idx_al_time (created_at), KEY idx_al_user (user_id, created_at), KEY idx_al_area (area, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public static function wanted(string $action, array $in): bool
    {
        if (in_array($action, self::SKIP, true)) {
            return false;
        }
        if ($action === 'products.import' && empty($in['apply'])) {
            return false;                       // only a preview: nothing was saved
        }
        return true;
    }

    /** The row as it is before the save (null when this action is not tracked field by field). */
    public static function before(string $action, array $in): ?array
    {
        try {
            $s = self::SNAP[$action] ?? null;
            $id = (int) ($in['id'] ?? 0);
            $row = $s && $id > 0 ? Database::one('SELECT * FROM `' . $s[0] . '` WHERE id = ?', [$id]) : null;
            if ($row && $action === 'products.save') {
                $row['_sizes'] = self::sizes($id);          // sizes: added / removed / price / Website or Admin (owner, 2 Dec 2026)
            }
            return $row;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Writes one line. $error: the message shown to the person when the save was refused. */
    public static function record(string $action, array $in, mixed $result, ?array $before, ?string $error = null): void
    {
        try {
            self::ensure();
            $user = Auth::user();
            [$area, $words] = self::NAMES[$action] ?? [ucfirst(explode('.', $action)[0]), $action];
            $id = (int) ($in['id'] ?? 0);
            if ($id === 0 && is_array($result) && isset($result['id']) && is_numeric($result['id'])) {
                $id = (int) $result['id'];          // something new was made
                if (isset(self::SNAP[$action])) {
                    $words = str_replace(['Saved ', 'Edited '], 'Created ', $words);
                }
            }
            $changes = [];
            $name = '';
            $s = self::SNAP[$action] ?? null;
            if ($s && $id > 0) {
                $after = Database::one('SELECT * FROM `' . $s[0] . '` WHERE id = ?', [$id]);
                $name = (string) (($after ?? $before ?? [])[$s[1]] ?? '');
                if ($before && $after) {
                    $changes = self::diff($before, $after);
                    if (isset($before['_sizes'])) {
                        $changes = array_merge(self::sizeDiff($before['_sizes'], self::sizes($id)), $changes);
                    }
                }
            }
            if ($action === 'auth.login') {
                $words = $error === null ? 'Logged in' : 'Wrong login (' . mb_substr(strtolower(trim((string) ($in['email'] ?? ''))), 0, 120) . '): ' . $error;
                if (is_array($result) && !empty($result['pending'])) {
                    $words = 'Right password on a NEW device: waiting for the owner to approve';
                }
            }
            if ($name === '' && is_array($result) && isset($result['logName'])) {
                $name = (string) $result['logName'];
            }
            if ($action === 'products.import' && is_array($result['results'] ?? null)) {
                $c = array_count_values(array_column($result['results'], 'action'));
                $name = ($c['create'] ?? 0) . ' new, ' . ($c['update'] ?? 0) . ' updated';
                $changes = array_values(array_filter(array_map(static fn($r) => in_array($r['action'] ?? '', ['create', 'update'], true)
                    ? ['field' => (string) ($r['title'] ?: $r['handle']), 'from' => '', 'to' => implode('; ', array_slice((array) $r['changes'], 0, 10))] : null,
                    array_slice($result['results'], 0, 200))));
            }
            if ($action === 'orders.status' && isset($in['status'])) {
                $words = 'Changed order status to ' . mb_substr((string) $in['status'], 0, 40);
            }
            $summary = $words . ($name !== '' ? ': ' . $name : '') . ($error !== null && $action !== 'auth.login' ? ' (refused: ' . $error . ')' : '');
            Database::insert('activity_log', [
                'user_id'      => $user['id'] ?? null,
                'user_name'    => mb_substr((string) ($user['name'] ?? $user['email'] ?? (is_array($result) ? ($result['name'] ?? '') : '')), 0, 190),
                'action'       => $action,
                'area'         => $area,
                'summary'      => mb_substr($summary, 0, 500),
                'target_id'    => $id > 0 ? $id : null,
                'changes_json' => $changes ? json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
                'ok'           => $error === null ? 1 : 0,
                'ip'           => mb_substr(client_ip(), 0, 45),
                'device'       => self::device((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
            ]);
            if (random_int(1, 200) === 1) {
                Database::execute('DELETE FROM activity_log WHERE created_at < NOW() - INTERVAL 1 YEAR');
            }
        } catch (\Throwable $e) {
            app_log('activity log failed: ' . $e->getMessage());
        }
    }

    /** A product's sizes: variant id => [name, price, mrp, where]. */
    private static function sizes(int $pid): array
    {
        $out = [];
        foreach (Database::all('SELECT id, title, option1, option2, option3, price, compare_at_price, channel FROM product_variants WHERE product_id = ?', [$pid]) as $v) {
            $name = implode(' / ', array_filter([$v['option1'], $v['option2'], $v['option3']], static fn($x) => $x !== null && $x !== '')) ?: (string) $v['title'];
            $out[(int) $v['id']] = [
                'name' => $name === 'Default Title' ? 'Only size' : $name,
                'price' => $v['price'] === null ? '' : 'Rs ' . rtrim(rtrim(number_format((float) $v['price'], 2, '.', ''), '0'), '.'),
                'mrp' => $v['compare_at_price'] === null ? '' : 'Rs ' . rtrim(rtrim(number_format((float) $v['compare_at_price'], 2, '.', ''), '0'), '.'),
                'where' => ($v['channel'] ?? 'all') === 'admin' ? 'Admin only' : 'Website + Admin',
            ];
        }
        return $out;
    }

    /** What happened to the sizes, in words. */
    private static function sizeDiff(array $a, array $b): array
    {
        $out = [];
        foreach ($b as $id => $v) {
            $o = $a[$id] ?? null;
            if ($o === null) {
                $out[] = ['field' => 'Size added', 'from' => '', 'to' => $v['name'] . ' (' . $v['price'] . ', ' . $v['where'] . ')'];
                continue;
            }
            foreach (['price' => 'price', 'mrp' => 'MRP', 'where' => 'shown on'] as $k => $label) {
                if ($o[$k] !== $v[$k]) {
                    $out[] = ['field' => $v['name'] . ' ' . $label, 'from' => $o[$k], 'to' => $v[$k]];
                }
            }
        }
        foreach ($a as $id => $o) {
            if (!isset($b[$id])) {
                $out[] = ['field' => 'Size removed', 'from' => $o['name'] . ' (' . $o['price'] . ')', 'to' => '(removed)'];
            }
        }
        return $out;
    }

    /** "Important changes": prices, sizes, Website/Admin, product status, deletes, payment settings, team. As SQL (for the filter). */
    private const IMPORTANT_SQL = "(action LIKE '%.delete' OR action IN ('checkout.save', 'team.save', 'team.invite', 'products.import', 'orders.status', 'orders.change_size')
        OR changes_json REGEXP '\"field\":\"(Size added|Size removed|Status|Price min|Price max|[^\"]* price|[^\"]* MRP|[^\"]* shown on)\"')";

    private static function important(array $r): bool
    {
        if (str_ends_with((string) $r['action'], '.delete') || in_array($r['action'], ['checkout.save', 'team.save', 'team.invite', 'products.import', 'orders.status', 'orders.change_size'], true)) {
            return true;
        }
        return (bool) preg_match('/"field":"(Size added|Size removed|Status|Price min|Price max|[^"]* price|[^"]* MRP|[^"]* shown on)"/', (string) ($r['changes_json'] ?? ''));
    }

    /** @return array<int, array{field:string,from:string,to:string}> */
    public static function diff(array $a, array $b): array
    {
        $out = [];
        foreach ($b as $k => $v) {
            if (!array_key_exists($k, $a) || preg_match(self::HIDE, (string) $k)) {
                continue;
            }
            $x = $a[$k];
            if (is_numeric($x) && is_numeric($v) ? (float) $x == (float) $v : (string) $x === (string) $v) {
                continue;
            }
            $long = mb_strlen((string) $x) > self::LONG || mb_strlen((string) $v) > self::LONG;
            $out[] = ['field' => ucfirst(str_replace('_', ' ', (string) $k)),
                'from' => $long ? '(long text)' : (string) ($x ?? ''), 'to' => $long ? '(changed)' : (string) ($v ?? '')];
        }
        return $out;
    }

    /** "Chrome on Android" from the browser's description. */
    public static function device(string $ua): string
    {
        $os = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone', str_contains($ua, 'iPad') => 'iPad', str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Mac OS') => 'Mac', str_contains($ua, 'Linux') => 'Linux', default => 'unknown device',
        };
        $br = match (true) {
            str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') => 'Opera', str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome', str_contains($ua, 'Firefox') || str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'Safari/') => 'Safari', default => 'Browser',
        };
        return $br . ' on ' . $os;
    }

    /** Params: user (id), area, date (today|7d|30d), q, page */
    public static function list(array $in): array
    {
        self::ensure();
        $where = ['1=1'];
        $args = [];
        if ((int) ($in['user'] ?? 0) > 0) {
            $where[] = 'user_id = ?';
            $args[] = (int) $in['user'];
        }
        if (($in['area'] ?? '') !== '') {
            $where[] = 'area = ?';
            $args[] = mb_substr((string) $in['area'], 0, 40);
        }
        $days = ['today' => 0, '7d' => 6, '30d' => 29, '90d' => 89][(string) ($in['date'] ?? '')] ?? null;
        if ($days !== null) {
            $where[] = 'created_at >= ?';
            $args[] = date('Y-m-d 00:00:00', strtotime('-' . $days . ' days'));
        }
        if (($in['result'] ?? '') === 'refused') {
            $where[] = 'ok = 0';
        }
        if (($in['kind'] ?? '') === 'important') {
            $where[] = self::IMPORTANT_SQL;
        }
        $q = trim((string) ($in['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(summary LIKE ? OR changes_json LIKE ? OR user_name LIKE ?)';
            $like = '%' . addcslashes(mb_substr($q, 0, 80), '%_\\') . '%';
            array_push($args, $like, $like, $like);
        }
        $w = implode(' AND ', $where);
        $per = 50;
        $page = max(1, (int) ($in['page'] ?? 1));
        $total = (int) Database::value("SELECT COUNT(*) FROM activity_log WHERE $w", $args);
        $rows = Database::all("SELECT * FROM activity_log WHERE $w ORDER BY id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $args);
        return [
            'total' => $total, 'page' => $page, 'per' => $per,
            'rows' => array_map(static fn($r) => [
                'id' => (int) $r['id'], 'at' => (string) $r['created_at'], 'user' => (string) $r['user_name'], 'area' => (string) $r['area'],
                'action' => (string) $r['action'], 'summary' => (string) $r['summary'], 'target' => $r['target_id'] === null ? null : (int) $r['target_id'],
                'changes' => $r['changes_json'] ? (json_decode((string) $r['changes_json'], true) ?: []) : [],
                'ok' => (int) $r['ok'] === 1, 'ip' => (string) $r['ip'], 'device' => (string) $r['device'],
                'important' => self::important($r),
            ], $rows),
            'people' => array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) ($r['name'] ?: $r['email'])],
                Database::all('SELECT id, name, email FROM admin_users ORDER BY name')),
            'areas' => array_column(Database::all('SELECT DISTINCT area FROM activity_log ORDER BY area'), 'area'),
        ];
    }
}
