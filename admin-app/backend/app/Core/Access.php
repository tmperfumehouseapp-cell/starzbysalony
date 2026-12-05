<?php
/**
 * Access: who may do what in the admin.
 *
 * The owner can do everything. Every other person has a list of permissions like "orders.create" or "products.edit".
 * People get a ready-made preset (Salesperson, Content team) or a custom list that the owner ticks.
 *
 * The Dispatcher calls Access::enforce() before every admin action, so a hidden menu item is never the only protection.
 * An action that is not listed in NEED below is owner-only (safe by default).
 */

declare(strict_types=1);

namespace App\Core;

use App\Api\ApiException;

final class Access
{
    /** area => [label, actions it has] */
    public const AREAS = [
        'orders'      => ['label' => 'Orders',      'actions' => ['view', 'create', 'edit', 'delete']],
        'products'    => ['label' => 'Products',    'actions' => ['view', 'edit']],      // adding new products comes with the product creator step
        'collections' => ['label' => 'Collections', 'actions' => ['view', 'edit']],
        'seo'         => ['label' => 'SEO Center',  'actions' => ['view', 'edit']],     // Marketing > SEO Center: see the numbers, mark tasks done
        'dashboard'   => ['label' => 'Home dashboard', 'actions' => ['view']],
        'analytics'   => ['label' => 'Analytics',   'actions' => ['view']],
        'customers'   => ['label' => 'Customers & segments (phone numbers, downloads)', 'actions' => ['view', 'edit']],
        'feedback'    => ['label' => 'Reviews & feedback (customer name + mobile, approve, hide, reply, call)', 'actions' => ['view', 'edit']],
        'discounts'   => ['label' => 'Discounts (bundle deals, offer pages)', 'actions' => ['view', 'edit']],
        'store'       => ['label' => 'Online store (themes, menu circles, search & filters, cart drawer, facts, offer lock, speed)', 'actions' => ['view', 'edit']],
        'marketing'   => ['label' => 'Marketing (Meta Pixel, Google Analytics)', 'actions' => ['view', 'edit']],
        'import'      => ['label' => 'Import from Shopify', 'actions' => ['view', 'edit']],
        'settings'    => ['label' => 'Settings (payments, shipping, WhatsApp, notifications, reviews, taxes, invoices, customer login, apps, activity log, custom data, order numbers)', 'actions' => ['view', 'edit']],
    ];

    /**
     * Owner-only admin sections the owner can now give to a person: API action prefix => area. "view" covers reading
     * (GET), "edit" covers saving (POST). Team & access, API keys and Devices are never given (whoever has them could
     * give themselves everything).
     */
    private const GROUPS = [
        'dashboard' => 'dashboard', 'analytics' => 'analytics', 'segments' => 'customers', 'feedback' => 'feedback',
        'bundles' => 'discounts', 'offerpages' => 'discounts', 'offers' => 'discounts',
        'themes' => 'store', 'themefiles' => 'store', 'menu' => 'store', 'filters' => 'store', 'cards' => 'store', 'cartbuilder' => 'store',
        'facts' => 'store', 'offerlock' => 'store', 'poptimes' => 'store', 'favicon' => 'store', 'iceimg' => 'store', 'storepage' => 'store', 'speed' => 'store',
        'pixel' => 'marketing', 'ga' => 'marketing', 'import' => 'import',
        'checkout' => 'settings', 'shiprocket' => 'settings', 'whatsapp' => 'settings', 'push' => 'settings', 'reviews' => 'settings',
        'taxes' => 'settings', 'invoice' => 'settings', 'customerlogin' => 'settings', 'integrations' => 'settings', 'activity' => 'settings',
        'custom' => 'settings', 'abandoned' => 'settings',
    ];
    /** Single owner-only actions that belong to a section (the rest of their prefix is decided elsewhere). */
    private const GROUP_ACTIONS = ['orders.settings' => 'settings', 'orders.settings_save' => 'settings'];

    /** The permissions of a ready-made role ("Full access" = every permission there is). */
    public static function presetPerms(string $key): array
    {
        $p = self::PRESETS[$key]['perms'] ?? [];
        return $p === ['*'] ? self::all() : $p;
    }

    /** May the owner give this owner-only action to someone? (Then enforce() decides with the person's permissions.) */
    public static function grantable(string $action): bool
    {
        return self::groupNeed($action) !== null;
    }

    /** area.view / area.edit for an action of a section that can be given, else null. */
    private static function groupNeed(string $action): ?string
    {
        $area = self::GROUP_ACTIONS[$action] ?? (self::GROUPS[explode('.', $action)[0]] ?? null);
        if ($area === null) {
            return null;
        }
        $post = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
        return $area . '.' . ($post && in_array('edit', self::AREAS[$area]['actions'], true) ? 'edit' : 'view');
    }

    public const ACTION_LABELS = ['view' => 'View', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete'];

    /** Ready-made roles. "custom" uses whatever the owner ticks. */
    public const PRESETS = [
        'admin'   => ['label' => 'Full access',  'note' => 'Everything except Team & access, API keys and Devices',
                      'perms' => ['*']],
        'sales'   => ['label' => 'Salesperson',  'note' => 'Orders only: create, view, manage and delete',
                      'perms' => ['orders.view', 'orders.create', 'orders.edit', 'orders.delete']],
        'content' => ['label' => 'Content team', 'note' => 'Products only: edit details, upload photos',
                      'perms' => ['products.view', 'products.edit']],
        'seo'     => ['label' => 'SEO team',     'note' => 'SEO Center + edit product and collection texts / photos',
                      'perms' => ['seo.view', 'seo.edit', 'products.view', 'products.edit', 'collections.view', 'collections.edit']],
        'custom'  => ['label' => 'Custom',       'note' => 'Pick exactly what this person may do', 'perms' => []],
    ];

    /**
     * API action => permission needed. "a|b" means either one is enough. 'any' = any logged-in person.
     * "orders.save" and "products.save" are decided in enforce(): create when there is no id, edit when there is.
     * Anything not listed here (and not marked owner-only in the Dispatcher) is owner-only.
     */
    private const NEED = [
        'orders.meta'          => 'orders.view|orders.create|orders.edit',
        'orders.products'      => 'orders.create|orders.edit',
        'orders.customer'      => 'orders.create|orders.edit',
        'orders.preview'       => 'orders.create|orders.edit',
        'orders.checkout_preview' => 'orders.create',
        'orders.checkout_link'    => 'orders.create',
        'orders.list'          => 'orders.view',
        // phone notifications: every team member with orders can turn them on for their own phone ("tap OK to send the AWB")
        'push.get'             => 'orders.view|settings.view',
        'push.subscribe'       => 'orders.view|settings.view',
        'push.unsubscribe'     => 'orders.view|settings.view',
        'push.test'            => 'orders.view|settings.view',
        'orders.abandoned'     => 'orders.view',
        'orders.export'        => 'orders.view',
        'orders.ids'           => 'orders.view',
        'orders.diagnose'      => 'orders.view',
        'orders.get'           => 'orders.view',
        'orders.rto'           => 'orders.view',
        'orders.rto_report'    => 'orders.view',
        'orders.link'          => 'orders.view',
        'orders.delete_draft'  => 'orders.delete',
        'orders.delete'        => 'orders.delete',
        'orders.status'        => 'orders.edit',
        'orders.change_size'   => 'orders.edit',
        'orders.link_cancel'   => 'orders.edit',
        'orders.link_extend'   => 'orders.edit',
        'orders.link_sent'     => 'orders.edit',
        'invoice.get'               => 'orders.view',
        'shiprocket.order'          => 'orders.view',
        'shiprocket.order_couriers' => 'orders.edit',
        'shiprocket.order_push'     => 'orders.edit',
        'shiprocket.bulk_push'      => 'orders.edit',
        'shiprocket.order_awb'      => 'orders.edit',
        'shiprocket.order_pickup'   => 'orders.edit',
        'shiprocket.order_label'    => 'orders.view',
        'shiprocket.order_invoice'  => 'orders.view',
        'shiprocket.order_track'    => 'orders.view',
        'shiprocket.order_cancel'   => 'orders.edit',
        'products.list'        => 'products.view',
        'products.get'         => 'products.view',
        'products.media_upload' => 'products.edit',
        'products.export'      => 'products.view',
        'products.import'      => 'products.edit',
        'products.duplicate'   => 'products.edit',
        'products.create'      => 'products.edit',
        'collections.create'   => 'collections.edit',
        'training.cards'       => 'any',
        'seo.dashboard'        => 'seo.view',
        'seo.tasks'            => 'seo.view',
        'seo.diagnose'         => 'seo.view',
        'seo.gsc'              => 'seo.view',
        'seo.task_save'        => 'seo.edit',
        'seo.redirects'        => 'seo.view',
        'seo.redirect_save'    => 'seo.edit',
        'seo.redirect_delete'  => 'seo.edit',
        'seo.redirect_auto'    => 'seo.edit',
        'training.score'       => 'any',
        'custom.overview'      => 'products.view',
        'custom.entries'       => 'products.view',
        'custom.entry'         => 'products.view',
        'custom.pick'          => 'products.view',
        'custom.upload'        => 'products.edit',
        'collections.list'     => 'collections.view',
        'collections.get'      => 'collections.view',
        'collections.save_products' => 'collections.edit',
    ];

    private static bool $ensured = false;

    // ------------------------------------------------------------ the list of all valid permissions

    /** @return string[] e.g. ['orders.view', 'orders.create', ...] */
    public static function all(): array
    {
        $out = [];
        foreach (self::AREAS as $area => $a) {
            foreach ($a['actions'] as $act) {
                $out[] = $area . '.' . $act;
            }
        }
        return $out;
    }

    /**
     * Cleans a list of permissions: unknown ones dropped, duplicates removed, and "view" added to any area
     * that has another permission (you cannot edit what you cannot see).
     * @param mixed $perms
     * @return string[]
     */
    public static function clean(mixed $perms): array
    {
        $valid = self::all();
        $have  = [];
        foreach ((array) $perms as $p) {
            if (is_string($p) && in_array($p, $valid, true)) {
                $have[$p] = true;
            }
        }
        foreach (array_keys($have) as $p) {
            $have[explode('.', $p)[0] . '.view'] = true;
        }
        $out = array_keys($have);
        sort($out);
        return $out;
    }

    // ------------------------------------------------------------------ checks

    public static function isOwner(?array $user = null): bool
    {
        $user ??= Auth::user();
        return $user !== null && ($user['role'] ?? '') === 'owner';
    }

    /** Does the logged-in person have this permission? ("a|b" = either) */
    public static function can(string $need, ?array $user = null): bool
    {
        $user ??= Auth::user();
        if ($user === null) {
            return false;
        }
        if (self::isOwner($user)) {
            return true;
        }
        $have = (array) ($user['permissions'] ?? []);
        foreach (explode('|', $need) as $one) {
            if (in_array($one, $have, true)) {
                return true;
            }
        }
        return false;
    }

    /** Called by the Dispatcher before running an action the person is logged in for. Throws 403 when not allowed. */
    public static function enforce(string $action, array $in): void
    {
        if (self::isOwner()) {
            return;
        }
        if ($action === 'orders.save') {
            $need = (int) ($in['id'] ?? 0) > 0 ? 'orders.edit' : 'orders.create';
        } elseif ($action === 'products.save') {
            $need = (int) ($in['id'] ?? 0) > 0 ? 'products.edit' : 'products.create';
        } else {
            $need = self::NEED[$action] ?? (self::groupNeed($action) ?? 'owner');
        }
        if ($need === 'any') {
            return;
        }
        if ($need === 'owner' || !self::can($need)) {
            throw new ApiException('You do not have access to this. Ask the owner to change your access.', 403);
        }
    }

    // -------------------------------------------------------------------- storage

    /** Adds the access columns to admin_users once (safe to call many times). */
    public static function ensure(): void
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        try {
            if (Database::one("SHOW COLUMNS FROM admin_users LIKE 'permissions'") === null) {
                Database::pdo()->exec("ALTER TABLE admin_users ADD COLUMN permissions TEXT NULL AFTER role");
            }
            if (Database::one("SHOW COLUMNS FROM admin_users LIKE 'preset'") === null) {
                Database::pdo()->exec("ALTER TABLE admin_users ADD COLUMN preset VARCHAR(20) NOT NULL DEFAULT '' AFTER permissions");
            }
            if (Database::one("SHOW COLUMNS FROM admin_users LIKE 'active'") === null) {
                Database::pdo()->exec("ALTER TABLE admin_users ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1 AFTER preset");
            }
        } catch (\Throwable $e) {
            app_log('Access::ensure: ' . $e->getMessage());
        }
    }

    /** Turns a database row into the user array the rest of the app sees. */
    public static function shape(array $row): array
    {
        $owner = ($row['role'] ?? '') === 'owner';
        $perms = $owner ? self::all() : self::clean(json_decode((string) ($row['permissions'] ?? '[]'), true) ?: []);
        return [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'email'       => (string) $row['email'],
            'role'        => $owner ? 'owner' : 'staff',
            'preset'      => $owner ? 'owner' : (string) ($row['preset'] ?? ''),
            'permissions' => $perms,
            'active'      => (int) ($row['active'] ?? 1) === 1,
        ];
    }
}