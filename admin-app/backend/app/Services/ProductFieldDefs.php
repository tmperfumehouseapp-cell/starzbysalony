<?php
/**
 * ProductFieldDefs: the list of product fields (metafield definitions), like Shopify's "Product metafields" box.
 *
 *   - Copied from Shopify during "Copy custom data from Shopify" (name, type, pinned order, which entry type a
 *     notes field links to). Fields that are not filled on any product are known too.
 *   - Fields that exist on products but have no Shopify definition are added from the values themselves.
 * The admin product page uses this to show every field, empty ones with an "Add" box.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class ProductFieldDefs
{
    private static bool $ok = false;

    /** Makes the table. Never call this inside a transaction (a table change ends it). */
    public static function ensure(): void
    {
        if (self::$ok) {
            return;
        }
        Database::execute('CREATE TABLE IF NOT EXISTS product_metafield_defs (
            namespace   VARCHAR(100) NOT NULL,
            mkey        VARCHAR(100) NOT NULL,
            name        VARCHAR(255) NOT NULL,
            description VARCHAR(500) NULL,
            type        VARCHAR(100) NOT NULL,
            otype       VARCHAR(100) NULL,
            pinned      INT NULL,
            updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (namespace, mkey)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        self::$ok = true;
    }

    /**
     * Copy the product field definitions from Shopify. $graphql(query) returns the "data" part.
     * @return int how many definitions were saved
     */
    public static function importFromShopify(callable $graphql): int
    {
        self::ensure();
        // entry types by id, to know which entries a notes field links to
        $types = [];
        $d = $graphql('{ metaobjectDefinitions(first: 100) { nodes { id type } } }');
        foreach ($d['metaobjectDefinitions']['nodes'] ?? [] as $n) {
            $types[(string) $n['id']] = (string) $n['type'];
        }
        $d = $graphql('{ metafieldDefinitions(first: 250, ownerType: PRODUCT) { nodes { namespace key name description type { name } pinnedPosition validations { name value } } } }');
        $nodes = $d['metafieldDefinitions']['nodes'] ?? [];
        $saved = 0;
        foreach ($nodes as $n) {
            $otype = null;
            foreach ($n['validations'] ?? [] as $v) {
                if (($v['name'] ?? '') === 'metaobject_definition_id' && isset($types[(string) ($v['value'] ?? '')])) {
                    $otype = $types[(string) $v['value']];
                }
            }
            Database::execute(
                'INSERT INTO product_metafield_defs (namespace, mkey, name, description, type, otype, pinned) VALUES (?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), type = VALUES(type), otype = VALUES(otype), pinned = VALUES(pinned)',
                [
                    mb_substr((string) $n['namespace'], 0, 100), mb_substr((string) $n['key'], 0, 100),
                    mb_substr((string) ($n['name'] ?? $n['key']), 0, 255), mb_substr((string) ($n['description'] ?? ''), 0, 500) ?: null,
                    mb_substr((string) ($n['type']['name'] ?? ''), 0, 100), $otype,
                    isset($n['pinnedPosition']) ? (int) $n['pinnedPosition'] : null,
                ]
            );
            $saved++;
        }
        return $saved;
    }

    /**
     * Every known product field: Shopify definitions first (pinned order like Shopify), then fields only found in values.
     * @return array<string,array{key:string,name:string,type:string,otype:string,pinned:?int,description:string}> by "namespace.key"
     */
    public static function all(): array
    {
        // no CREATE TABLE here: this runs inside the product save (a table change would end that save's transaction)
        $out = [];
        $rows = Database::value("SHOW TABLES LIKE 'product_metafield_defs'") ? Database::all('SELECT namespace, mkey, name, description, type, otype, pinned FROM product_metafield_defs ORDER BY pinned IS NULL, pinned, name') : [];
        foreach ($rows as $r) {
            $k = $r['namespace'] . '.' . $r['mkey'];
            $out[$k] = ['key' => $k, 'name' => (string) $r['name'], 'type' => (string) $r['type'], 'otype' => (string) ($r['otype'] ?? ''),
                'pinned' => $r['pinned'] === null ? null : (int) $r['pinned'], 'description' => (string) ($r['description'] ?? '')];
        }
        foreach (Database::all('SELECT namespace, mkey, MIN(type) type FROM product_metafields GROUP BY namespace, mkey ORDER BY namespace, mkey') as $r) {
            $k = $r['namespace'] . '.' . $r['mkey'];
            if (!isset($out[$k])) {
                $out[$k] = ['key' => $k, 'name' => self::niceName((string) $r['mkey']), 'type' => (string) $r['type'], 'otype' => '', 'pinned' => null, 'description' => ''];
            }
        }
        return $out;
    }

    /** Which entry type (e.g. perfume_note) a field links to, found from a value on any product. */
    public static function entryTypeFromValues(string $key): string
    {
        [$ns, $mk] = explode('.', $key, 2) + ['', ''];
        $raw = (string) (Database::value("SELECT value FROM product_metafields WHERE namespace = ? AND mkey = ? AND value LIKE '%gid:%' LIMIT 1", [$ns, $mk]) ?: '');
        foreach (CustomData::gidsIn($raw) as $g) {
            $t = Database::value('SELECT type FROM metaobjects WHERE shopify_gid = ? LIMIT 1', [$g]);
            if ($t) {
                return (string) $t;
            }
        }
        return '';
    }

    private static function niceName(string $k): string
    {
        $n = trim(preg_replace('/[_-]+/', ' ', $k) ?? $k);
        return mb_strtoupper(mb_substr($n, 0, 1)) . mb_substr($n, 1);
    }
}
