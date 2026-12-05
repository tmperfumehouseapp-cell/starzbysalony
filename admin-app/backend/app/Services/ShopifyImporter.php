<?php
/**
 * ShopifyImporter: copies products, variants, images, tags, metafields, metaobjects,
 * collections (with product order) and related products from Shopify into our database.
 *
 * Safe to run again and again: every record is matched by its Shopify id and UPDATED,
 * never duplicated. It only READS from Shopify.
 *
 * Usage: call run() repeatedly (browser page or bin/import.php do this) until it
 * returns ['finished' => true]. Each call does one small slice of work (a few seconds),
 * so it works on shared hosting with time limits, and can be stopped and resumed.
 *
 * Stages:  schema -> metaobjects -> products -> collections -> relations -> files -> images -> done
 *
 * "Custom data only" (startCustom): metaobjects (+ their definitions) -> product metafields -> linked files -> files
 * download. It never changes products, prices, stock, collections or orders: only custom fields and the files they use.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class ShopifyImporter
{
    private const PRODUCTS_PER_STEP    = 40;
    private const COLLECTIONS_PER_STEP = 10;
    private const RELATIONS_PER_STEP   = 300;

    private const STAGES = ['metaobjects', 'products', 'collections', 'relations', 'files', 'images'];
    private const CUSTOM_STAGES = ['metaobjects', 'metafields', 'files', 'images'];
    private const METAFIELDS_PER_STEP = 150;

    /** Custom data only: every product's metafields (nothing else). */
    private const BULK_META = <<<'GQL'
{
  products {
    edges { node {
      id
      metafields { edges { node { namespace key type value } } }
    } }
  }
}
GQL;

    private const BULK_PRODUCTS = <<<'GQL'
{
  products {
    edges { node {
      id handle title descriptionHtml vendor productType status tags templateSuffix
      publishedAt createdAt updatedAt
      seo { title description }
      options { name position values }
      media { edges { node {
        id alt mediaContentType
        ... on MediaImage { image { url width height altText } }
      } } }
      variants { edges { node {
        id title sku price compareAtPrice position inventoryPolicy taxable inventoryQuantity
        selectedOptions { name value }
        barcodes { edges { node { value } } }
        inventoryItem { tracked requiresShipping unitCost { amount } measurement { weight { value unit } } }
      } } }
      metafields { edges { node { namespace key type value } } }
    } }
  }
}
GQL;

    private const BULK_COLLECTIONS = <<<'GQL'
{
  collections {
    edges { node {
      id handle title descriptionHtml sortOrder templateSuffix updatedAt
      image { url }
      seo { title description }
      metafields { edges { node { namespace key type value } } }
      products { edges { node { id } } }
    } }
  }
}
GQL;

    private ShopifyClient $api;
    private string $dir;
    private array $state;

    /** @var array<int,int>|null shopify product id => our product id */
    private ?array $productMap = null;

    public function __construct(?ShopifyClient $api = null)
    {
        $this->api = $api ?? new ShopifyClient();
        $this->dir = STORAGE_PATH . '/import';
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
    }

    // ------------------------------------------------------------------
    // Public API
    // ------------------------------------------------------------------

    /** Forget progress and start from the beginning (data already imported stays). */
    public function reset(): void
    {
        $this->withLock(function (): void {
            $this->state = $this->freshState();
            $this->save();
            foreach (['products', 'collections'] as $k) {
                @unlink($this->dir . '/' . $k . '.jsonl');
            }
        });
    }

    /**
     * Start "custom data only": copies metaobjects, product metafields and their files again from Shopify.
     * Products, prices, stock, collections and orders are not touched.
     */
    public function startCustom(): void
    {
        $this->withLock(function (): void {
            $this->state = $this->freshState();
            $this->state['mode'] = 'custom';
            $this->state['stage'] = 'metaobjects';
            $this->log('Custom data copy started (metaobjects, product metafields, linked files). Products, prices and orders are not changed.');
            Database::execute("UPDATE media_files SET path = '' WHERE path = '!failed'");     // try files that failed before again (voice notes ...)
            @unlink(STORAGE_PATH . '/cache/shopify_token.json');      // new login, so permissions just added in Shopify count at once
            $this->save();
            @unlink($this->dir . '/products.jsonl');
        });
    }

    /** Current progress without doing any work. */
    public function status(): array
    {
        $this->load();
        return $this->report();
    }

    /** Put images that failed back in the queue. */
    public function retryFailedImages(): int
    {
        $n  = Database::execute("UPDATE product_images SET src_local = NULL WHERE src_local = ''");
        $n += Database::execute("UPDATE media_files SET path = '' WHERE path = '!failed'");
        $n += Database::execute("UPDATE collections SET image_local = NULL WHERE image_local = '' AND image_original IS NOT NULL AND image_original <> ''");
        if ($n > 0) {
            $this->load();
            if ($this->state['stage'] === 'done') {
                $this->state['stage'] = 'images';   // finished before: open the images stage again
                $this->save();
            }
        }
        return $n;
    }

    /**
     * Do one slice of work. Returns the progress report (see report()).
     * Never throws: errors come back as ['error' => '...'] and the run can be retried.
     */
    public function run(): array
    {
        try {
            $result = $this->withLock(function (): array {
                $this->load();
                if ($this->state['stage'] === 'done') {
                    return $this->report();
                }
                $this->ensureSchema();
                $this->slice();
                $this->save();
                return $this->report();
            });
            return $result ?? ['busy' => true, 'message' => 'Another import step is still running. Wait a few seconds.'] + $this->safeReport();
        } catch (\Throwable $e) {
            app_log('IMPORT ERROR: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            $this->load();
            $this->log('ERROR: ' . $e->getMessage());
            $this->save();
            return ['error' => $e->getMessage()] + $this->report();
        }
    }

    // ------------------------------------------------------------------
    // Pipeline
    // ------------------------------------------------------------------

    private function slice(): void
    {
        $stage = $this->state['stage'];

        if ($stage === 'start') {
            $this->log('Import started.');
            $this->state['stage'] = 'metaobjects';
            return;
        }

        match ($stage) {
            'metaobjects' => $this->stepMetaobjects(),
            'products'    => $this->stepBulk('products', self::BULK_PRODUCTS, fn(array $g) => $this->importProduct($g), self::PRODUCTS_PER_STEP),
            'metafields'  => $this->stepBulk('products', self::BULK_META, fn(array $g) => $this->importMeta($g), self::METAFIELDS_PER_STEP),
            'collections' => $this->stepBulk('collections', self::BULK_COLLECTIONS, fn(array $g) => $this->importCollection($g), self::COLLECTIONS_PER_STEP),
            'relations'   => $this->stepRelations(),
            'files'       => $this->stepFiles(),
            'images'      => $this->stepImages(),
            default       => throw new \RuntimeException('Unknown stage: ' . $stage),
        };
    }

    private function nextStage(): void
    {
        $list = ($this->state['mode'] ?? 'full') === 'custom' ? self::CUSTOM_STAGES : self::STAGES;
        $i = array_search($this->state['stage'], $list, true);
        $this->state['stage'] = $i === false ? 'done' : ($list[$i + 1] ?? 'done');
        if ($this->state['stage'] === 'done') {
            $this->log('All done.');
        }
    }

    // ------------------------------------------------------------------
    // Stage: metaobjects (perfume notes, fragrance, occasion ... ~300 rows, plain paging)
    // ------------------------------------------------------------------

    private function stepMetaobjects(): void
    {
        $s = &$this->state['metaobjects'];

        if ($s['types'] === null) {
            $data = $this->api->graphql('{ metaobjectDefinitions(first: 100) { nodes { type name displayNameKey fieldDefinitions { key name type { name } } } } }');
            $nodes = $data['metaobjectDefinitions']['nodes'] ?? [];
            $s['types'] = array_values(array_map(static fn($n) => (string) $n['type'], $nodes));
            foreach ($nodes as $n) {      // the field list of each type (the admin shows and edits entries with it)
                $fields = array_map(static fn($f) => ['key' => (string) $f['key'], 'name' => (string) ($f['name'] ?? $f['key']), 'type' => (string) ($f['type']['name'] ?? '')], $n['fieldDefinitions'] ?? []);
                Database::execute(
                    'INSERT INTO metaobject_definitions (type, name, display_key, fields_json) VALUES (?,?,?,?)
                     ON DUPLICATE KEY UPDATE name = VALUES(name), display_key = VALUES(display_key), fields_json = VALUES(fields_json)',
                    [mb_substr((string) $n['type'], 0, 100), mb_substr((string) ($n['name'] ?? $n['type']), 0, 255), $n['displayNameKey'] ?? null, json_encode($fields, JSON_UNESCAPED_UNICODE)]
                );
            }
            $s['index'] = 0;
            $s['count'] = 0;
            $this->log('Found ' . count($s['types']) . ' metaobject types.');
            if (count($s['types']) === 0) {
                $this->log('WARNING: 0 types. If your store has metaobjects (perfume notes, fragrance...), the Shopify app is missing the read_metaobject_definitions and read_metaobjects permissions. Add them, release the app version, then press "Copy custom data from Shopify" again.');
            }
            // the product field list (names, types, pinned order), so the admin shows every field, also empty ones
            try {
                $n = ProductFieldDefs::importFromShopify(fn(string $q): array => $this->api->graphql($q));
                $this->log('Product field list: ' . $n . ' fields.');
            } catch (\Throwable $e) {
                $this->log('Product field list not copied: ' . $e->getMessage());
            }
            return;
        }

        if ($s['index'] >= count($s['types'])) {
            $this->log('Metaobjects done: ' . $s['count'] . ' entries.');
            $this->nextStage();
            return;
        }

        $type  = $s['types'][$s['index']];
        $after = null;
        $q = 'query($t:String!,$after:String){ metaobjects(type:$t, first:50, after:$after){
                 nodes{ id handle type displayName fields{ key value type } }
                 pageInfo{ hasNextPage endCursor } } }';
        do {
            $data = $this->api->graphql($q, ['t' => $type, 'after' => $after]);
            $page = $data['metaobjects'] ?? ['nodes' => [], 'pageInfo' => ['hasNextPage' => false]];
            foreach ($page['nodes'] as $n) {
                $fields = [];
                foreach ($n['fields'] ?? [] as $f) {
                    $fields[$f['key']] = ['type' => $f['type'], 'value' => $f['value']];
                }
                Database::execute(
                    'INSERT INTO metaobjects (shopify_gid, type, handle, display, fields_json) VALUES (?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE shopify_gid = VALUES(shopify_gid), display = VALUES(display), fields_json = VALUES(fields_json)',
                    [$n['id'], $n['type'], $n['handle'], $n['displayName'] ?? null, json_encode($fields, JSON_UNESCAPED_UNICODE)]
                );
                $s['count']++;
            }
            $after = $page['pageInfo']['endCursor'] ?? null;
        } while (!empty($page['pageInfo']['hasNextPage']));

        $s['index']++;
    }

    // ------------------------------------------------------------------
    // Generic bulk stage: start export -> wait -> download -> import in slices
    // ------------------------------------------------------------------

    private function stepBulk(string $name, string $query, callable $importGroup, int $perStep): void
    {
        $s = &$this->state[$name];
        $file = $this->dir . '/' . $name . '.jsonl';

        // 1) ask Shopify to prepare the export
        if ($s['phase'] === 'new') {
            $cnt = $this->api->graphql('{ productsCount { count } collectionsCount { count } }');
            $s['total'] = (int) ($cnt[$name . 'Count']['count'] ?? 0);
            $s['op'] = $this->startBulk($query);
            $s['phase'] = 'wait';
            $s['waited'] = 0;
            $this->log('Asked Shopify to prepare the ' . $name . ' export.');
            return;
        }

        // 2) wait until it is ready
        if ($s['phase'] === 'wait') {
            $op = $this->api->graphql('query($id:ID!){ node(id:$id){ ... on BulkOperation { id status errorCode objectCount url } } }', ['id' => $s['op']])['node'] ?? null;
            if (!$op) {
                throw new \RuntimeException('Shopify lost the export job. Press Reset and start again.');
            }
            $s['status'] = $op['status'];
            $s['objects'] = (int) ($op['objectCount'] ?? 0);
            if ($op['status'] === 'COMPLETED') {
                $s['url'] = $op['url'] ?? null;
                $s['phase'] = 'download';
                return;
            }
            if (in_array($op['status'], ['FAILED', 'CANCELED', 'EXPIRED'], true)) {
                throw new \RuntimeException('Shopify export ' . strtolower((string) $op['status']) . ' (' . ($op['errorCode'] ?? 'no reason given') . ').');
            }
            $s['waited']++;
            sleep(3);   // be gentle; the browser/cli calls again
            return;
        }

        // 3) download the file
        if ($s['phase'] === 'download') {
            if (empty($s['url'])) {       // Shopify returns no file when there is nothing to export
                file_put_contents($file, '');
            } else {
                $this->api->download((string) $s['url'], $file);
            }
            $s['size']   = (int) filesize($file);
            $s['offset'] = 0;
            $s['done']   = 0;
            $s['phase']  = 'import';
            $this->log('Downloaded ' . $name . ' export (' . round($s['size'] / 1048576, 1) . ' MB, ' . $s['objects'] . ' records).');
            return;
        }

        // 4) import a slice
        if ($s['phase'] === 'import') {
            [$groups, $newOffset, $eof] = $this->readGroups($file, (int) $s['offset'], $perStep);
            foreach ($groups as $g) {
                $importGroup($g);
                $s['done']++;
            }
            $s['offset'] = $newOffset;
            if ($eof) {
                $this->log(($this->state['stage'] === 'metafields' ? 'Product custom fields copied for ' . $s['done'] . ' products' : ucfirst($name) . ' imported: ' . $s['done']) . '.');
                @unlink($file);
                $this->nextStage();
            }
        }
    }

    private function startBulk(string $query): string
    {
        $m = 'mutation($q:String!){ bulkOperationRunQuery(query:$q){ bulkOperation{ id status } userErrors{ message } } }';
        $d = $this->api->graphql($m, ['q' => $query])['bulkOperationRunQuery'] ?? [];
        if (!empty($d['userErrors'])) {
            $msg = (string) ($d['userErrors'][0]['message'] ?? 'unknown');
            if (stripos($msg, 'already') !== false) {
                $cur = $this->api->graphql('{ currentBulkOperation(type: QUERY) { id status } }')['currentBulkOperation'] ?? null;
                if ($cur && in_array($cur['status'], ['CREATED', 'RUNNING'], true)) {
                    return (string) $cur['id'];     // another export is running; wait for it, then re-run
                }
            }
            throw new \RuntimeException('Shopify would not start the export: ' . $msg);
        }
        return (string) $d['bulkOperation']['id'];
    }

    /**
     * Read up to $max top-level records (with all their child lines) starting at $offset.
     * @return array{0: array<int, array{top: array, kids: array}>, 1: int, 2: bool}
     */
    private function readGroups(string $file, int $offset, int $max): array
    {
        $fh = fopen($file, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('Export file is missing. Press Reset and start again.');
        }
        fseek($fh, $offset);
        $groups = [];
        $cur = null;
        $eof = true;

        while (true) {
            $pos  = ftell($fh);
            $line = fgets($fh);
            if ($line === false) {
                break;
            }
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (!is_array($row)) {
                continue;
            }
            if (!isset($row['__parentId'])) {
                if (count($groups) >= $max) {
                    fseek($fh, $pos);
                    $offset = $pos;
                    $eof = false;
                    break;
                }
                $groups[] = ['top' => $row, 'kids' => []];
                $cur = array_key_last($groups);
            } elseif ($cur !== null) {
                $groups[$cur]['kids'][] = $row;
            }
        }
        if ($eof) {
            $offset = (int) ftell($fh);
        }
        fclose($fh);
        return [$groups, $offset, $eof];
    }

    // ------------------------------------------------------------------
    // Import one product (everything inside one transaction)
    // ------------------------------------------------------------------

    private function importProduct(array $g): void
    {
        $p   = $g['top'];
        $sid = $this->numId($p['id']);

        $media = $variants = $metas = $barcodes = [];
        foreach ($g['kids'] as $k) {
            $id = (string) ($k['id'] ?? '');
            if (str_contains($id, '/ProductVariant/')) {
                $variants[$id] = $k;
            } elseif (isset($k['namespace'], $k['key'])) {
                $metas[] = $k;
            } elseif (str_contains($id, '/MediaImage/') || str_contains($id, '/Video/') || str_contains($id, '/ExternalVideo/') || str_contains($id, '/Model3d/')) {
                $media[] = $k;
            } elseif (array_key_exists('value', $k) && isset($k['__parentId'])) {
                $barcodes[(string) $k['__parentId']][] = (string) $k['value'];
            }
        }

        // variants in shopify order
        $variants = array_values($variants);
        usort($variants, static fn($a, $b) => ((int) ($a['position'] ?? 0)) <=> ((int) ($b['position'] ?? 0)));

        $prices = array_map(static fn($v) => (float) $v['price'], $variants);
        $compare = array_filter(array_map(static fn($v) => $v['compareAtPrice'] !== null ? (float) $v['compareAtPrice'] : null, $variants));
        $tags = array_values(array_unique(array_map('strval', $p['tags'] ?? [])));

        $meta = [];
        foreach ($metas as $m) {
            $meta[$m['namespace'] . '.' . $m['key']] = $m;
        }
        $rating = null;
        $ratingCount = 0;
        if (isset($meta['reviews.rating']['value'])) {
            $rj = json_decode((string) $meta['reviews.rating']['value'], true);
            $rating = is_array($rj) && isset($rj['value']) ? round((float) $rj['value'], 2) : null;
        }
        if (isset($meta['reviews.rating_count']['value'])) {
            $ratingCount = (int) $meta['reviews.rating_count']['value'];
        }
        $unitsSold = 0;
        foreach ($meta as $full => $m) {
            if (str_ends_with($full, '.units_sold')) {
                $unitsSold = max(0, (int) $m['value']);
            }
        }

        $searchBits = [(string) $p['title'], (string) ($p['vendor'] ?? ''), (string) ($p['productType'] ?? ''), implode(' ', $tags)];
        foreach (['custom.inspiredby', 'custom.perfumename', 'custom.brand_name'] as $mk) {
            if (isset($meta[$mk]['value'])) {
                $searchBits[] = (string) $meta[$mk]['value'];
            }
        }
        foreach (['custom.inspired_brand', 'custom.niche_name'] as $mk) {
            if (isset($meta[$mk]['value'])) {
                $list = json_decode((string) $meta[$mk]['value'], true);
                $searchBits[] = is_array($list) ? implode(' ', array_map('strval', $list)) : (string) $meta[$mk]['value'];
            }
        }
        $searchText = mb_substr(trim(preg_replace('/\s+/u', ' ', implode(' ', $searchBits))), 0, 20000);

        $handle = $this->uniqueHandle('products', (string) $p['handle'], $sid);

        Database::transaction(function () use ($p, $sid, $handle, $variants, $barcodes, $prices, $compare, $tags, $metas, $media, $rating, $ratingCount, $unitsSold, $searchText): void {
            $existing = Database::one('SELECT id FROM products WHERE shopify_id = ?', [$sid]);
            $row = [
                $handle,
                (string) $p['title'],
                $p['descriptionHtml'] ?? null,
                $p['vendor'] ?? null,
                $p['productType'] ?? null,
                strtolower((string) ($p['status'] ?? 'active')),
                $p['seo']['title'] ?? null,
                $p['seo']['description'] ?? null,
                ($p['templateSuffix'] ?? '') !== '' ? $p['templateSuffix'] : null,
                $prices ? min($prices) : 0,
                $prices ? max($prices) : 0,
                $compare ? max($compare) : null,
                $unitsSold,
                $rating,
                $ratingCount,
                $searchText,
                $this->dt($p['publishedAt'] ?? null),
                $this->dt($p['createdAt'] ?? null) ?? date('Y-m-d H:i:s'),
            ];

            if ($existing) {
                $pid = (int) $existing['id'];
                Database::execute(
                    'UPDATE products SET handle=?, title=?, description_html=?, vendor=?, product_type=?, status=?, seo_title=?, seo_description=?,
                       template_suffix=?, price_min=?, price_max=?, compare_at_max=?, units_sold=GREATEST(units_sold, ?), rating=?, rating_count=?,
                       search_text=?, published_at=?, created_at=? WHERE id=?',
                    [...$row, $pid]
                );
            } else {
                Database::execute(
                    'INSERT INTO products (handle, title, description_html, vendor, product_type, status, seo_title, seo_description,
                       template_suffix, price_min, price_max, compare_at_max, units_sold, rating, rating_count, search_text, published_at, created_at, shopify_id)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [...$row, $sid]
                );
                $pid = (int) Database::pdo()->lastInsertId();
            }

            $this->saveOptions($pid, $p['options'] ?? []);
            $this->saveVariants($pid, $variants, $barcodes);
            $this->saveImages($pid, $media);
            $this->linkSizePhotos($pid, $variants);

            Database::execute('DELETE FROM product_tags WHERE product_id = ?', [$pid]);
            foreach (array_chunk($tags, 200) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '(?,?)'));
                $args = [];
                foreach ($chunk as $t) {
                    $args[] = $pid;
                    $args[] = mb_substr($t, 0, 255);
                }
                Database::execute('INSERT IGNORE INTO product_tags (product_id, tag) VALUES ' . $ph, $args);
            }

            $this->saveMetafields($pid, $metas);

            if ($this->productMap !== null) {
                $this->productMap[$sid] = $pid;
            }
        });
    }

    private function saveOptions(int $pid, array $options): void
    {
        Database::execute('DELETE FROM product_options WHERE product_id = ?', [$pid]);   // values cascade
        foreach ($options as $o) {
            if (($o['name'] ?? '') === 'Title' && ($o['values'][0] ?? '') === 'Default Title') {
                continue;       // Shopify's placeholder for products with no real options
            }
            $oid = Database::insert('product_options', [
                'product_id' => $pid,
                'position'   => min(3, max(1, (int) ($o['position'] ?? 1))),
                'name'       => mb_substr((string) $o['name'], 0, 255),
            ]);
            foreach (array_values($o['values'] ?? []) as $i => $val) {
                Database::insert('product_option_values', [
                    'option_id' => $oid,
                    'position'  => $i,
                    'value'     => mb_substr((string) $val, 0, 255),
                ]);
            }
        }
    }

    private function saveVariants(int $pid, array $variants, array $barcodes): void
    {
        $keep = [];
        foreach ($variants as $i => $v) {
            $vid  = $this->numId($v['id']);
            $keep[] = $vid;
            $opts = array_values($v['selectedOptions'] ?? []);
            $inv  = $v['inventoryItem'] ?? [];
            $w    = $inv['measurement']['weight'] ?? null;
            $grams = null;
            if ($w && isset($w['value'])) {
                $mult = ['KILOGRAMS' => 1000, 'GRAMS' => 1, 'POUNDS' => 453.592, 'OUNCES' => 28.3495][$w['unit'] ?? 'GRAMS'] ?? 1;
                $grams = (int) round((float) $w['value'] * $mult);
            }
            $title = (string) ($v['title'] ?? '');
            $data = [
                'product_id'        => $pid,
                'position'          => (int) ($v['position'] ?? ($i + 1)),
                'title'             => mb_substr($title, 0, 500),
                'option1'           => isset($opts[0]) ? mb_substr((string) $opts[0]['value'], 0, 255) : null,
                'option2'           => isset($opts[1]) ? mb_substr((string) $opts[1]['value'], 0, 255) : null,
                'option3'           => isset($opts[2]) ? mb_substr((string) $opts[2]['value'], 0, 255) : null,
                'sku'               => ($v['sku'] ?? '') !== '' ? mb_substr((string) $v['sku'], 0, 100) : null,
                'barcode'           => isset($barcodes[$v['id']][0]) ? mb_substr($barcodes[$v['id']][0], 0, 100) : null,
                'price'             => (float) $v['price'],
                'compare_at_price'  => $v['compareAtPrice'] !== null ? (float) $v['compareAtPrice'] : null,
                'cost'              => isset($inv['unitCost']['amount']) ? (float) $inv['unitCost']['amount'] : null,
                'inventory_qty'     => (int) ($v['inventoryQuantity'] ?? 0),
                'inventory_policy'  => strtolower((string) ($v['inventoryPolicy'] ?? 'continue')) === 'deny' ? 'deny' : 'continue',
                'track_inventory'   => !empty($inv['tracked']) ? 1 : 0,
                'weight_grams'      => $grams,
                'taxable'           => !empty($v['taxable']) ? 1 : 0,
                'requires_shipping' => ($inv['requiresShipping'] ?? true) ? 1 : 0,
            ];
            $existing = Database::value('SELECT id FROM product_variants WHERE shopify_id = ?', [$vid]);
            if ($existing) {
                $set = implode(', ', array_map(static fn($c) => "`$c` = ?", array_keys($data)));
                Database::execute("UPDATE product_variants SET $set WHERE id = ?", [...array_values($data), (int) $existing]);
            } else {
                Database::insert('product_variants', $data + ['shopify_id' => $vid, 'channel' => ProductVariantsEditor::sizeChannel($data['option1'])]);   // new 10 ml: admin only
            }
        }

        // variants deleted in Shopify
        if ($keep) {
            $ph = implode(',', array_fill(0, count($keep), '?'));
            Database::execute("DELETE FROM product_variants WHERE product_id = ? AND shopify_id NOT IN ($ph)", [$pid, ...$keep]);
        } else {
            Database::execute('DELETE FROM product_variants WHERE product_id = ?', [$pid]);
        }
    }

    private function saveImages(int $pid, array $media): void
    {
        $have = [];
        foreach (Database::all('SELECT id, src_original FROM product_images WHERE product_id = ?', [$pid]) as $r) {
            $have[$this->imgKey((string) $r['src_original'])] = (int) $r['id'];
        }

        $pos = 0;
        $keepIds = [];
        foreach ($media as $m) {
            $url = $m['image']['url'] ?? null;
            if (($m['mediaContentType'] ?? '') !== 'IMAGE' || !$url) {
                continue;           // videos / 3D models are not imported yet
            }
            $alt = (string) ($m['image']['altText'] ?? $m['alt'] ?? '');
            $key = $this->imgKey($url);
            if (isset($have[$key])) {
                Database::execute('UPDATE product_images SET position=?, src_original=?, alt=?, width=?, height=? WHERE id=?',
                    [$pos, mb_substr($url, 0, 1000), $alt !== '' ? mb_substr($alt, 0, 500) : null, $m['image']['width'] ?? null, $m['image']['height'] ?? null, $have[$key]]);
                $keepIds[] = $have[$key];
            } else {
                $keepIds[] = Database::insert('product_images', [
                    'product_id'   => $pid,
                    'position'     => $pos,
                    'src_original' => mb_substr($url, 0, 1000),
                    'alt'          => $alt !== '' ? mb_substr($alt, 0, 500) : null,
                    'width'        => $m['image']['width'] ?? null,
                    'height'       => $m['image']['height'] ?? null,
                    'media_type'   => 'image',
                ]);
            }
            $pos++;
        }

        if ($keepIds) {
            $ph = implode(',', array_fill(0, count($keepIds), '?'));
            Database::execute("DELETE FROM product_images WHERE product_id = ? AND id NOT IN ($ph)", [$pid, ...$keepIds]);
        } else {
            Database::execute('DELETE FROM product_images WHERE product_id = ?', [$pid]);
        }
    }

    private function saveMetafields(int $pid, array $metas): void
    {
        $keep = [];
        foreach ($metas as $m) {
            $val = $m['value'] ?? null;
            if ($val === null || $val === '') {
                continue;
            }
            $ns = mb_substr((string) $m['namespace'], 0, 100);
            $k  = mb_substr((string) $m['key'], 0, 100);
            Database::execute(
                'INSERT INTO product_metafields (product_id, namespace, mkey, type, value) VALUES (?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE type = VALUES(type), value = VALUES(value)',
                [$pid, $ns, $k, mb_substr((string) $m['type'], 0, 100), (string) $val]
            );
            $keep[$ns . "\0" . $k] = true;
        }
        foreach (Database::all('SELECT id, namespace, mkey FROM product_metafields WHERE product_id = ?', [$pid]) as $r) {
            if (!isset($keep[$r['namespace'] . "\0" . $r['mkey']])) {
                Database::execute('DELETE FROM product_metafields WHERE id = ?', [(int) $r['id']]);
            }
        }
    }

    /** Custom data only: one product's metafields (+ the numbers kept on the product: rating, reviews, units sold). */
    private function importMeta(array $g): void
    {
        $pid = $this->productMap()[$this->numId((string) ($g['top']['id'] ?? ''))] ?? null;
        if ($pid === null) {
            return;       // a product this shop does not have (yet): the full import brings it
        }
        $metas = [];
        foreach ($g['kids'] as $k) {
            if (isset($k['namespace'], $k['key'])) {
                $metas[] = $k;
            }
        }
        Database::transaction(function () use ($pid, $metas): void {
            $this->saveMetafields($pid, $metas);
            $set = [];
            $par = [];
            foreach ($metas as $m) {
                $full = $m['namespace'] . '.' . $m['key'];
                if ($full === 'reviews.rating') {
                    $rj = json_decode((string) $m['value'], true);
                    if (is_array($rj) && isset($rj['value'])) {
                        $set[] = 'rating = ?';
                        $par[] = round((float) $rj['value'], 2);
                    }
                } elseif ($full === 'reviews.rating_count') {
                    $set[] = 'rating_count = ?';
                    $par[] = max(0, (int) $m['value']);
                } elseif ($full === 'custom.units_sold') {
                    $set[] = 'units_sold = ?';
                    $par[] = max(0, (int) $m['value']);
                }
            }
            if ($set) {
                Database::execute('UPDATE products SET ' . implode(', ', $set) . ' WHERE id = ?', [...$par, $pid]);
            }
        });
    }

    // ------------------------------------------------------------------
    // Copy only what is NEW in Shopify: new collections (with their products when we do not have them yet)
    // and the navigation menus we do not have. Nothing that already exists here is changed.
    // ------------------------------------------------------------------

    private const SYNC_PRODUCT = <<<'GQL'
query($id: ID!) { product(id: $id) {
  id handle title descriptionHtml vendor productType status tags templateSuffix publishedAt createdAt updatedAt
  seo { title description }
  options { name position values }
  media(first: 50) { nodes { id alt mediaContentType ... on MediaImage { image { url width height altText } } } }
  variants(first: 100) { nodes {
    id title sku price compareAtPrice position inventoryPolicy taxable inventoryQuantity barcode
    media(first: 1) { nodes { ... on MediaImage { image { url } } } }
    selectedOptions { name value }
    inventoryItem { tracked requiresShipping unitCost { amount } measurement { weight { value unit } } }
  } }
  metafields(first: 100) { nodes { namespace key type value } }
} }
GQL;

    /** @return array{collections:string[],products:int,menus:string[],skipped:string[],errors:string[]} */
    public function syncNew(int $maxProducts = 150): array
    {
        $out = ['collections' => [], 'renamed' => [], 'products' => 0, 'product_names' => [], 'menus' => [], 'skipped' => [], 'errors' => [], 'more' => false];
        // the admin waits 45 s per call: stop after ~25 s and say "more", the page then calls again and carries on
        $deadline = microtime(true) + 25;
        // 1. collections we do not have yet (and ones renamed in Shopify since the first copy)
        $have = [];
        foreach (Database::all('SELECT id, shopify_id, handle FROM collections WHERE shopify_id IS NOT NULL') as $r) {
            $have[(int) $r['shopify_id']] = $r;
        }
        $haveHandle = array_flip(array_column(Database::all('SELECT handle FROM collections'), 'handle'));
        $new = [];
        $after = null;
        do {
            $d = $this->api->graphql('query($a: String) { collections(first: 100, after: $a) { pageInfo { hasNextPage endCursor } nodes { id handle } } }', ['a' => $after]);
            foreach ($d['collections']['nodes'] ?? [] as $n) {
                $sid = $this->numId((string) $n['id']);
                $h = mb_substr((string) $n['handle'], 0, 255);
                if (isset($have[$sid])) {
                    // renamed in Shopify: take the new address, the old one keeps working (301)
                    $mine = $have[$sid];
                    if ($h !== '' && $mine['handle'] !== $h && !isset($haveHandle[$h])) {
                        Database::transaction(static function () use ($mine, $h): void {
                            Database::execute('UPDATE collections SET handle = ? WHERE id = ?', [$h, (int) $mine['id']]);
                            Database::execute('DELETE FROM redirects WHERE from_path = ?', ['/collections/' . $h]);
                            Database::execute('INSERT INTO redirects (from_path, to_path, code) VALUES (?, ?, 301) ON DUPLICATE KEY UPDATE to_path = VALUES(to_path), code = 301',
                                ['/collections/' . $mine['handle'], '/collections/' . $h]);
                        });
                        unset($haveHandle[$mine['handle']]);
                        $haveHandle[$h] = true;
                        $out['renamed'][] = $mine['handle'] . ' → ' . $h;
                    }
                } elseif (!isset($haveHandle[$h])) {
                    $new[] = (string) $n['id'];
                }
            }
            $after = ($d['collections']['pageInfo']['hasNextPage'] ?? false) ? $d['collections']['pageInfo']['endCursor'] : null;
        } while ($after !== null);

        foreach (array_slice($new, 0, 50) as $gid) {
            if (microtime(true) > $deadline) {
                $out['more'] = true;
                break;
            }
            try {
                $c = $this->api->graphql('query($id: ID!) { collection(id: $id) { id handle title descriptionHtml sortOrder templateSuffix updatedAt
                    image { url } seo { title description } metafields(first: 50) { nodes { namespace key type value } } } }', ['id' => $gid])['collection'] ?? null;
                if (!$c) {
                    continue;
                }
                $members = [];
                $pa = null;
                do {
                    $pp = $this->api->graphql('query($id: ID!, $a: String) { collection(id: $id) { products(first: 250, after: $a) { pageInfo { hasNextPage endCursor } nodes { id } } } }', ['id' => $gid, 'a' => $pa]);
                    foreach ($pp['collection']['products']['nodes'] ?? [] as $p) {
                        $members[] = (string) $p['id'];
                    }
                    $pa = ($pp['collection']['products']['pageInfo']['hasNextPage'] ?? false) ? $pp['collection']['products']['pageInfo']['endCursor'] : null;
                } while ($pa !== null);
                // its products we do not have yet: copy them first (existing products are never touched)
                $map = $this->productMap();
                foreach ($members as $pg) {
                    if (isset($map[$this->numId($pg)])) {
                        continue;
                    }
                    if ($out['products'] >= $maxProducts) {
                        $out['skipped'][] = 'more new products (press the button again)';
                        break;
                    }
                    $this->syncProduct($pg);
                    $out['products']++;
                }
                $this->productMap = null;
                $kids = array_merge($c['metafields']['nodes'] ?? [], array_map(static fn($id) => ['id' => $id], $members));
                unset($c['metafields']);
                $this->importCollection(['top' => $c, 'kids' => $kids]);
                $out['collections'][] = (string) $c['handle'];
            } catch (\Throwable $e) {
                $out['errors'][] = 'collection ' . $gid . ': ' . $e->getMessage();
            }
        }
        if (count($new) > 50) {
            $out['skipped'][] = (count($new) - 50) . ' more new collections (press the button again)';
        }

        // 1b. new products in Shopify that sit only in collections we already have (step 1 only sees new collections)
        try {
            $map = $this->productMap();
            $haveHandle = array_flip(array_column(Database::all('SELECT handle FROM products'), 'handle'));
            $cols = [];
            foreach (Database::all('SELECT id, shopify_id FROM collections WHERE shopify_id IS NOT NULL') as $r) {
                $cols[(int) $r['shopify_id']] = (int) $r['id'];
            }
            $added = [];
            $after = null;
            do {
                $d = $this->api->graphql('query($a: String) { products(first: 50, after: $a) { pageInfo { hasNextPage endCursor } nodes { id handle title collections(first: 10) { nodes { id } } } } }', ['a' => $after]);
                foreach ($d['products']['nodes'] ?? [] as $n) {
                    $sid = $this->numId((string) $n['id']);
                    if (isset($map[$sid])) {
                        continue;
                    }
                    if (isset($haveHandle[(string) $n['handle']])) {
                        $out['skipped'][] = 'product "' . $n['title'] . '": a product with the address ' . $n['handle'] . ' already exists here';
                        continue;
                    }
                    if ($out['more'] || microtime(true) > $deadline) {
                        $out['more'] = true;
                        break 2;
                    }
                    $this->syncProduct((string) $n['id']);
                    $pid = (int) (Database::value('SELECT id FROM products WHERE shopify_id = ?', [$sid]) ?: 0);
                    if ($pid <= 0) {
                        continue;
                    }
                    foreach ($n['collections']['nodes'] ?? [] as $c) {
                        $cid = $cols[$this->numId((string) $c['id'])] ?? 0;
                        if ($cid > 0) {
                            Database::execute('INSERT IGNORE INTO collection_products (collection_id, product_id, position) VALUES (?, ?, (SELECT n FROM (SELECT COALESCE(MAX(position), 0) + 1 n FROM collection_products WHERE collection_id = ?) x))',
                                [$cid, $pid, $cid]);
                        }
                    }
                    $added[] = $pid;
                    $this->downloadFor([$pid]);
                    $out['products']++;
                    $out['product_names'][] = (string) $n['title'];
                }
                $after = ($d['products']['pageInfo']['hasNextPage'] ?? false) ? $d['products']['pageInfo']['endCursor'] : null;
            } while ($after !== null);
            $this->productMap = null;
            if ($added) {
                \App\Core\Cache::flush('pages');
                \App\Core\Cache::flush('data');
                \App\Services\Varnish::purge();
            }
        } catch (\Throwable $e) {
            $out['errors'][] = 'products: ' . $e->getMessage();
        }

        // 2. menus we do not have yet (needs the read_online_store_navigation permission on the Shopify app), on the last call
        if ($out['more']) {
            app_log('shopify sync-new (part): ' . json_encode($out, JSON_UNESCAPED_UNICODE));
            return $out;
        }
        try {
            $d = $this->api->graphql('{ menus(first: 50) { nodes { handle title items { title url items { title url items { title url } } } } } }');
            foreach ($d['menus']['nodes'] ?? [] as $m) {
                $h = mb_substr((string) $m['handle'], 0, 100);
                if ($h === '' || Database::value('SELECT 1 FROM menus WHERE handle = ?', [$h])) {
                    continue;
                }
                Database::transaction(function () use ($m, $h): void {
                    $mid = Database::insert('menus', ['handle' => $h, 'title' => mb_substr((string) $m['title'], 0, 255)]);
                    $add = function (array $items, ?int $parent) use (&$add, $mid): void {
                        foreach (array_values($items) as $pos => $it) {
                            $iid = Database::insert('menu_items', ['menu_id' => $mid, 'parent_id' => $parent, 'position' => $pos,
                                'title' => mb_substr((string) ($it['title'] ?? ''), 0, 255), 'url' => mb_substr(self::localUrl((string) ($it['url'] ?? '')), 0, 1000)]);
                            if (!empty($it['items'])) {
                                $add($it['items'], $iid);
                            }
                        }
                    };
                    $add($m['items'] ?? [], null);
                });
                $out['menus'][] = $h;
            }
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            $out['errors'][] = stripos($msg, 'access') !== false || stripos($msg, 'scope') !== false || stripos($msg, 'refused') !== false
                ? 'Menus: the Shopify app needs the permission "read_online_store_navigation" (Shopify admin > Apps > your app > Configuration > Admin API scopes), then press again.'
                : 'Menus: ' . $msg;
        }
        app_log('shopify sync-new: ' . json_encode($out, JSON_UNESCAPED_UNICODE));
        return $out;
    }

    /** One product by id, shaped like a bulk-export group, then saved with the normal product import. */
    private function syncProduct(string $gid): void
    {
        $p = $this->api->graphql(self::SYNC_PRODUCT, ['id' => $gid])['product'] ?? null;
        if (!$p) {
            return;
        }
        $kids = [];
        foreach ($p['variants']['nodes'] ?? [] as $v) {
            $bc = $v['barcode'] ?? null;
            unset($v['barcode']);
            $kids[] = $v;
            if ($bc !== null && $bc !== '') {
                $kids[] = ['value' => (string) $bc, '__parentId' => $v['id']];
            }
        }
        foreach ($p['media']['nodes'] ?? [] as $m) {
            $kids[] = $m;
        }
        foreach ($p['metafields']['nodes'] ?? [] as $m) {
            $kids[] = $m;
        }
        unset($p['variants'], $p['media'], $p['metafields']);
        $this->importProduct(['top' => $p, 'kids' => $kids]);
    }

    // ------------------------------------------------------------------
    // "Update photos from Shopify" (Import page): one collection, a few products per call
    // ------------------------------------------------------------------

    private const PHOTOS_PAGE = <<<'GQL'
query($id: ID!, $a: String) { collection(id: $id) { productsCount { count } products(first: 2, after: $a) { pageInfo { hasNextPage endCursor }
  nodes { id title media(first: 50) { nodes { mediaContentType ... on MediaImage { image { url width height altText } } } }
  variants(first: 100) { nodes { id media(first: 1) { nodes { ... on MediaImage { image { url } } } } } } } } } }
GQL;

    private const PRODUCT_PHOTOS = <<<'GQL'
query($id: ID!) { product(id: $id) { id title media(first: 50) { nodes { mediaContentType ... on MediaImage { image { url width height altText } } } }
  variants(first: 100) { nodes { id media(first: 1) { nodes { ... on MediaImage { image { url } } } } } } } }
GQL;

    /**
     * One product (its page in the admin): Shopify's photos only, exactly like the collection update. Photos uploaded in
     * this admin (e.g. 10 ml), sizes, prices, stock and texts are not touched.
     * @return array{new_photos:int,removed:int,sizes:int,failed:int,shopify:int}
     */
    public function photosOne(int $pid): array
    {
        $sid = (int) (Database::value('SELECT shopify_id FROM products WHERE id = ?', [$pid]) ?: 0);
        if ($sid <= 0) {
            throw new \RuntimeException('This product was made on this website, not in Shopify: there are no Shopify photos to fetch.');
        }
        $p = $this->api->graphql(self::PRODUCT_PHOTOS, ['id' => 'gid://shopify/Product/' . $sid])['product'] ?? null;
        if (!$p) {
            throw new \RuntimeException('Shopify does not have this product any more.');
        }
        $media = (array) ($p['media']['nodes'] ?? []);
        [$new, $gone] = $this->refreshPhotos($pid, $media);
        $sizes = $this->linkSizePhotos($pid, (array) ($p['variants']['nodes'] ?? []));
        $failed = 0;
        if ($new || $gone || $sizes) {
            $failed = $this->downloadFor([$pid]);
            \App\Core\Cache::flush('pages');
            \App\Core\Cache::flush('data');
            \App\Services\Varnish::purge();
        }
        $shopify = count(array_filter($media, static fn($m) => ($m['mediaContentType'] ?? '') === 'IMAGE'));
        return ['new_photos' => $new, 'removed' => $gone, 'sizes' => $sizes, 'failed' => $failed, 'shopify' => $shopify];
    }

    /**
     * Next few products of a Shopify collection: products this site has get Shopify's photos (only the photos:
     * names, prices, stock and offers stay as they are here, photos uploaded in this admin are kept); products this site
     * does not have yet are copied in full and put in the collection. New photos are downloaded at once.
     * @return array{total:int,done:int,updated:int,added:int,new_photos:int,removed:int,failed:int,next:?string,names:array}
     */
    public function photosStep(int $collectionId, ?string $after): array
    {
        $c = Database::one('SELECT id, shopify_id FROM collections WHERE id = ?', [$collectionId]);
        if (!$c || !$c['shopify_id']) {
            throw new \RuntimeException('This collection did not come from Shopify.');
        }
        $d = $this->api->graphql(self::PHOTOS_PAGE, ['id' => 'gid://shopify/Collection/' . (int) $c['shopify_id'], 'a' => $after])['collection'] ?? null;
        if (!$d) {
            throw new \RuntimeException('Shopify does not have this collection any more.');
        }
        $out = ['total' => (int) ($d['productsCount']['count'] ?? 0), 'done' => 0, 'updated' => 0, 'added' => 0, 'new_photos' => 0, 'removed' => 0, 'sizes' => 0, 'failed' => 0,
            'next' => !empty($d['products']['pageInfo']['hasNextPage']) ? (string) $d['products']['pageInfo']['endCursor'] : null, 'names' => []];
        $touched = [];
        foreach ($d['products']['nodes'] ?? [] as $p) {
            $out['done']++;
            $sid = $this->numId((string) $p['id']);
            $pid = (int) (Database::value('SELECT id FROM products WHERE shopify_id = ?', [$sid]) ?: 0);
            if ($pid === 0) {
                $this->syncProduct((string) $p['id']);              // new in Shopify: copy it in full
                $pid = (int) (Database::value('SELECT id FROM products WHERE shopify_id = ?', [$sid]) ?: 0);
                if ($pid > 0) {
                    Database::execute('INSERT IGNORE INTO collection_products (collection_id, product_id, position) VALUES (?, ?, (SELECT n FROM (SELECT COALESCE(MAX(position), 0) + 1 n FROM collection_products WHERE collection_id = ?) x))',
                        [$collectionId, $pid, $collectionId]);
                    $out['added']++;
                    $out['names'][] = '+ ' . (string) $p['title'];
                    $touched[$pid] = true;
                }
                continue;
            }
            [$new, $gone] = $this->refreshPhotos($pid, (array) ($p['media']['nodes'] ?? []));
            $sizes = $this->linkSizePhotos($pid, (array) ($p['variants']['nodes'] ?? []));
            if ($new || $gone || $sizes) {
                $out['updated']++;
                $out['new_photos'] += $new;
                $out['removed'] += $gone;
                $out['sizes'] += $sizes;
                $out['names'][] = (string) $p['title'] . ': ' . $new . ' new photo' . ($new === 1 ? '' : 's') . ($gone ? ', ' . $gone . ' removed' : '') . ($sizes ? ', ' . $sizes . ' size photo' . ($sizes === 1 ? '' : 's') . ' linked' : '');
                $touched[$pid] = true;
            }
        }
        if ($touched) {
            $out['failed'] = $this->downloadFor(array_keys($touched));
            \App\Core\Cache::flush('pages');
            \App\Core\Cache::flush('data');
            \App\Services\Varnish::purge();
        }
        return $out;
    }

    /**
     * Each size gets the photo Shopify shows for it (tap 100 ml -> the 100 ml photo). Only sizes that came from Shopify,
     * and only when Shopify has a photo for that size: sizes made on this website (e.g. 10 ml) and sizes without a
     * Shopify photo keep what they have. Must run after the product's photos are saved. @return int sizes changed
     */
    private function linkSizePhotos(int $pid, array $variants): int
    {
        $byKey = [];
        foreach (Database::all("SELECT id, src_original FROM product_images WHERE product_id = ? AND src_original IS NOT NULL AND src_original <> ''", [$pid]) as $r) {
            $byKey[$this->imgKey((string) $r['src_original'])] = (int) $r['id'];
        }
        $changed = 0;
        foreach ($variants as $v) {
            $url = (string) ($v['media']['nodes'][0]['image']['url'] ?? '');
            $img = $url !== '' ? ($byKey[$this->imgKey($url)] ?? 0) : 0;
            $vid = $this->numId((string) ($v['id'] ?? ''));
            if ($img <= 0 || $vid <= 0) {
                continue;
            }
            $changed += Database::execute('UPDATE product_variants SET image_id = ? WHERE product_id = ? AND shopify_id = ? AND (image_id IS NULL OR image_id <> ?)', [$img, $pid, $vid, $img]);
        }
        return $changed;
    }

    /**
     * Make a product's Shopify photos the same as in Shopify (order too). Photos uploaded in this admin (no Shopify
     * address) stay, after the Shopify ones. A photo Shopify replaced under the same name is downloaded again.
     * @return array{0:int,1:int} new photos, removed photos
     */
    private function refreshPhotos(int $pid, array $media): array
    {
        $have = [];
        foreach (Database::all('SELECT id, src_original, src_local FROM product_images WHERE product_id = ? AND src_original IS NOT NULL AND src_original <> \'\'', [$pid]) as $r) {
            $have[$this->imgKey((string) $r['src_original'])] = $r;
        }
        $pos = 0;
        $keep = [];
        $new = 0;
        Database::transaction(function () use ($pid, $media, $have, &$pos, &$keep, &$new): void {
            foreach ($media as $m) {
                $url = (string) ($m['image']['url'] ?? '');
                if (($m['mediaContentType'] ?? '') !== 'IMAGE' || $url === '') {
                    continue;
                }
                $alt = (string) ($m['image']['altText'] ?? '');
                $key = $this->imgKey($url);
                if (isset($have[$key])) {
                    $r = $have[$key];
                    $changed = (string) $r['src_original'] !== mb_substr($url, 0, 1000);      // same name, new version: download again
                    Database::execute('UPDATE product_images SET position = ?, src_original = ?, alt = ?, width = ?, height = ?' . ($changed ? ', src_local = NULL' : '') . ' WHERE id = ?',
                        [$pos, mb_substr($url, 0, 1000), $alt !== '' ? mb_substr($alt, 0, 500) : null, $m['image']['width'] ?? null, $m['image']['height'] ?? null, (int) $r['id']]);
                    $keep[] = (int) $r['id'];
                    $new += $changed ? 1 : 0;
                } else {
                    $keep[] = Database::insert('product_images', ['product_id' => $pid, 'position' => $pos, 'src_original' => mb_substr($url, 0, 1000),
                        'alt' => $alt !== '' ? mb_substr($alt, 0, 500) : null, 'width' => $m['image']['width'] ?? null, 'height' => $m['image']['height'] ?? null, 'media_type' => 'image']);
                    $new++;
                }
                $pos++;
            }
            // photos uploaded in this admin keep their order, after Shopify's
            foreach (Database::all("SELECT id FROM product_images WHERE product_id = ? AND (src_original IS NULL OR src_original = '') ORDER BY position, id", [$pid]) as $r) {
                Database::execute('UPDATE product_images SET position = ? WHERE id = ?', [$pos++, (int) $r['id']]);
            }
        });
        $gone = 0;
        if ($media && $keep) {        // Shopify sent no photo at all: change nothing (never empty a product by mistake)
            $ph = implode(',', array_fill(0, count($keep), '?'));
            $old = array_map('intval', array_column(Database::all("SELECT id FROM product_images WHERE product_id = ? AND src_original IS NOT NULL AND src_original <> '' AND id NOT IN ($ph)", [$pid, ...$keep]), 'id'));
            if ($old) {
                $in = implode(',', $old);
                Database::execute("UPDATE product_variants SET image_id = NULL WHERE image_id IN ($in)");
                Database::execute("DELETE FROM product_images WHERE id IN ($in)");
                $gone = count($old);
            }
        }
        return [$new, $gone];
    }

    /** Download the waiting photos of these products now (WebP), then set each product's main photo. @return int failed */
    private function downloadFor(array $pids): int
    {
        $failed = 0;
        $in = implode(',', array_map('intval', $pids));
        $store = new ImageStore();
        for ($round = 0; $round < 10; $round++) {
            $pending = Database::all("SELECT id, product_id, src_original FROM product_images WHERE product_id IN ($in) AND src_local IS NULL AND src_original IS NOT NULL ORDER BY id LIMIT 12");
            if (!$pending) {
                break;
            }
            $urls = [];
            foreach ($pending as $r) {
                $urls[(int) $r['id']] = (string) $r['src_original'];
            }
            Database::execute("UPDATE product_images SET src_local = '' WHERE id IN (" . implode(',', array_keys($urls)) . ')');
            $results = $store->fetchMany($urls);
            foreach ($pending as $r) {
                $raw = $results[(int) $r['id']] ?? null;
                $rel = $raw !== null ? $store->saveWebp($raw, 'products/' . (int) $r['product_id'], $this->imgKey((string) $r['src_original']) . '-' . substr(md5((string) $r['src_original']), 0, 6)) : null;
                if ($rel !== null) {
                    Database::execute('UPDATE product_images SET src_local = ? WHERE id = ?', [$rel, (int) $r['id']]);
                } else {
                    $failed++;
                }
            }
        }
        foreach ($pids as $pid) {
            Database::execute("UPDATE products SET featured_image = (SELECT src_local FROM product_images WHERE product_id = ? AND src_local IS NOT NULL AND src_local <> '' ORDER BY position LIMIT 1), updated_at = NOW() WHERE id = ?", [(int) $pid, (int) $pid]);
        }
        return $failed;
    }

    /** Shopify menu links -> addresses on this site (full links to the shop's own domains become /path). */
    private static function localUrl(string $u): string
    {
        $host = strtolower((string) parse_url($u, PHP_URL_HOST));
        if ($host !== '' && (str_ends_with($host, '.myshopify.com') || str_contains($host, 'tmperfumehouse'))) {
            $path = (string) parse_url($u, PHP_URL_PATH);
            $q = parse_url($u, PHP_URL_QUERY);
            $f = parse_url($u, PHP_URL_FRAGMENT);
            return ($path !== '' ? $path : '/') . ($q ? '?' . $q : '') . ($f ? '#' . $f : '');
        }
        return $u;
    }

    // ------------------------------------------------------------------
    // Import one collection
    // ------------------------------------------------------------------

    private function importCollection(array $g): void
    {
        $c   = $g['top'];
        $sid = $this->numId($c['id']);
        $map = $this->productMap();

        $metas = [];
        $memberGids = [];
        foreach ($g['kids'] as $k) {
            $id = (string) ($k['id'] ?? '');
            if (str_contains($id, '/Product/')) {
                $memberGids[] = $id;
            } elseif (isset($k['namespace'], $k['key'])) {
                $metas[$k['namespace'] . '.' . $k['key']] = ['type' => $k['type'], 'value' => $k['value']];
            }
        }

        $sort = [
            'MANUAL' => 'manual', 'BEST_SELLING' => 'best_selling', 'ALPHA_ASC' => 'title_asc', 'ALPHA_DESC' => 'title_desc',
            'PRICE_ASC' => 'price_asc', 'PRICE_DESC' => 'price_desc', 'CREATED' => 'created_asc', 'CREATED_DESC' => 'created_desc',
        ][$c['sortOrder'] ?? 'MANUAL'] ?? 'manual';

        $handle = $this->uniqueHandle('collections', (string) $c['handle'], $sid);
        $banner = $metas['custom.banner_image']['value'] ?? null;

        Database::transaction(function () use ($c, $sid, $handle, $sort, $banner, $metas, $memberGids, $map): void {
            $vals = [
                $handle, (string) $c['title'], $c['descriptionHtml'] ?? null, $c['image']['url'] ?? null, $sort,
                $c['seo']['title'] ?? null, $c['seo']['description'] ?? null,
                ($c['templateSuffix'] ?? '') !== '' ? $c['templateSuffix'] : null,
                $banner !== null ? mb_substr((string) $banner, 0, 1000) : null,
                json_encode($metas, JSON_UNESCAPED_UNICODE),
            ];
            $existing = Database::value('SELECT id FROM collections WHERE shopify_id = ?', [$sid]);
            if ($existing) {
                $cid = (int) $existing;
                Database::execute(
                    'UPDATE collections SET handle=?, title=?, description_html=?, image_original=?, sort_order=?, seo_title=?, seo_description=?,
                       template_suffix=?, banner_image=?, metafields_json=? WHERE id=?', [...$vals, $cid]);
            } else {
                Database::execute(
                    'INSERT INTO collections (handle, title, description_html, image_original, sort_order, seo_title, seo_description,
                       template_suffix, banner_image, metafields_json, shopify_id, collection_type, is_published) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)',
                    [...$vals, $sid, 'manual']);
                $cid = (int) Database::pdo()->lastInsertId();
            }

            // product membership + drag order (Shopify's own order is kept)
            Database::execute('DELETE FROM collection_products WHERE collection_id = ?', [$cid]);
            $rows = [];
            $pos = 0;
            foreach ($memberGids as $gid) {
                $pid = $map[$this->numId($gid)] ?? null;
                if ($pid === null) {
                    continue;
                }
                $rows[$pid] = [$cid, $pid, $pos++];
            }
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '(?,?,?)'));
                Database::execute('INSERT INTO collection_products (collection_id, product_id, position) VALUES ' . $ph, array_merge(...$chunk));
            }
            Database::execute('UPDATE collections SET products_count = ? WHERE id = ?', [count($rows), $cid]);
        });
    }

    // ------------------------------------------------------------------
    // Stage: related / complementary products (needs all products to exist first)
    // ------------------------------------------------------------------

    private function stepRelations(): void
    {
        $s   = &$this->state['relations'];
        $map = $this->productMap();

        $rows = Database::all(
            "SELECT product_id, mkey, value FROM product_metafields
              WHERE namespace = 'shopify--discovery--product_recommendation' AND mkey IN ('related_products','complementary_products')
                AND product_id > ? ORDER BY product_id LIMIT " . self::RELATIONS_PER_STEP,
            [(int) $s['last']]
        );

        if (!$rows) {
            $this->log('Related products linked: ' . $s['links'] . '.');
            $this->nextStage();
            return;
        }

        Database::transaction(function () use ($rows, $map, &$s): void {
            foreach ($rows as $r) {
                $rel  = $r['mkey'] === 'related_products' ? 'related' : 'complementary';
                $pid  = (int) $r['product_id'];
                Database::execute('DELETE FROM product_relations WHERE product_id = ? AND relation = ?', [$pid, $rel]);
                $gids = json_decode((string) $r['value'], true);
                if (!is_array($gids)) {
                    continue;
                }
                $pos = 0;
                foreach ($gids as $gid) {
                    $rid = $map[$this->numId((string) $gid)] ?? null;
                    if ($rid === null || $rid === $pid) {
                        continue;
                    }
                    Database::execute('INSERT IGNORE INTO product_relations (product_id, related_product_id, relation, position) VALUES (?,?,?,?)', [$pid, $rid, $rel, $pos++]);
                    $s['links']++;
                }
                $s['last'] = max((int) $s['last'], $pid);
            }
        });
    }

    // ------------------------------------------------------------------
    // Stage: files (file_reference metafields -> real image URLs)
    // ------------------------------------------------------------------

    private function stepFiles(): void
    {
        $s = &$this->state['files'];

        if ($s['gids'] === null) {
            $gids = [];
            $collect = static function (string $v) use (&$gids): void {
                $list = json_decode($v, true);
                foreach (is_array($list) ? $list : [$v] as $x) {
                    if (is_string($x) && preg_match('#^gid://shopify/(MediaImage|GenericFile|Video)/\d+$#', $x)) {
                        $gids[$x] = true;
                    }
                }
            };
            foreach (Database::all("SELECT value FROM product_metafields WHERE type LIKE '%file_reference%'") as $r) {
                $collect((string) $r['value']);
            }
            foreach (Database::all("SELECT fields_json FROM metaobjects WHERE fields_json LIKE '%file_reference%'") as $r) {
                foreach (json_decode((string) $r['fields_json'], true) ?: [] as $f) {
                    if (str_contains((string) ($f['type'] ?? ''), 'file_reference') && !empty($f['value'])) {
                        $collect((string) $f['value']);
                    }
                }
            }
            $s['gids']  = array_keys($gids);
            $s['index'] = 0;
            $this->log('Found ' . count($s['gids']) . ' linked files (chart / side images, note images).');
            return;
        }

        if ($s['index'] >= count($s['gids'])) {
            $this->nextStage();
            return;
        }

        $batch = array_slice($s['gids'], (int) $s['index'], 50);
        $data = $this->api->graphql(
            'query($ids:[ID!]!){ nodes(ids:$ids){ __typename ... on MediaImage { id image { url width height altText } } ... on GenericFile { id url } } }',
            ['ids' => $batch]
        );
        foreach ($data['nodes'] ?? [] as $n) {
            if (!$n || empty($n['id'])) {
                continue;
            }
            $url = $n['image']['url'] ?? $n['url'] ?? null;
            if (!$url) {
                continue;
            }
            $name = basename((string) parse_url($url, PHP_URL_PATH));
            Database::execute(
                'INSERT INTO media_files (shopify_gid, filename, path, original_url, width, height, alt) VALUES (?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE original_url = VALUES(original_url), width = VALUES(width), height = VALUES(height), alt = VALUES(alt)',
                [$n['id'], mb_substr($name, 0, 500), '', mb_substr($url, 0, 1000), $n['image']['width'] ?? null, $n['image']['height'] ?? null,
                 isset($n['image']['altText']) ? mb_substr((string) $n['image']['altText'], 0, 500) : null]
            );
        }
        $s['index'] += count($batch);
    }

    // ------------------------------------------------------------------
    // Stage: images (download from Shopify CDN, convert to WebP)
    // ------------------------------------------------------------------

    private function stepImages(): void
    {
        $s        = &$this->state['images'];
        $store    = new ImageStore();
        $deadline = microtime(true) + 12;       // short slices: the web server / Varnish give up on a slow answer

        // If PHP dies in the middle of a picture (out of memory, killed), say which one in the log.
        $this->current = null;
        register_shutdown_function(function (): void {
            $e = error_get_last();
            if ($this->current !== null && $e !== null && in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                app_log('IMPORT FATAL on picture ' . $this->current . ': ' . $e['message']);
            }
        });

        do {
            $didWork = $this->imageBatch($store, $s);
        } while ($didWork && microtime(true) < $deadline);
        $this->current = null;

        if (!$didWork) {
            $this->log('Images finished: ' . $s['done'] . ' saved, ' . $s['failed'] . ' failed.');
            $this->nextStage();
        }
    }

    /** What the picture in work is (for the fatal error log). */
    private ?string $current = null;

    /** Count of failure reasons written to the log in this run (keeps the log short). */
    private int $failLogged = 0;

    private function noteFailure(string $what, int $id, string $url, string $why): void
    {
        if ($this->failLogged < 5) {
            $this->failLogged++;
            $this->log('Picture failed (' . $what . ' #' . $id . '): ' . ($why !== '' ? $why : 'unknown') . ' - ' . preg_replace('~\?.*$~', '', $url));
        }
        app_log('import.image.fail ' . $what . ' #' . $id . ' ' . $why . ' ' . $url);
    }

    /**
     * Download + convert one batch. Returns false when nothing is waiting any more.
     * Each row is marked "failed" BEFORE it is worked on and turned into "done" afterwards, so a picture that makes PHP
     * crash can never block the queue: the next call simply goes on with the next picture.
     */
    private function imageBatch(ImageStore $store, array &$s): bool
    {
        $batch = 8;

        $pending = Database::all(
            'SELECT id, product_id, src_original FROM product_images WHERE src_local IS NULL AND src_original IS NOT NULL ORDER BY id LIMIT ' . $batch
        );
        if ($pending) {
            $urls = [];
            foreach ($pending as $r) {
                $urls[(int) $r['id']] = (string) $r['src_original'];
            }
            Database::execute("UPDATE product_images SET src_local = '' WHERE id IN (" . implode(',', array_keys($urls)) . ')');
            $store->errors = [];
            $results = $store->fetchMany($urls);
            $touched = [];
            foreach ($pending as $r) {
                $id  = (int) $r['id'];
                $this->current = 'product_images #' . $id . ' ' . $r['src_original'];
                $raw = $results[$id] ?? null;
                unset($results[$id]);
                $rel = null;
                if ($raw !== null) {
                    $rel = $store->saveWebp($raw, 'products/' . (int) $r['product_id'], $this->imgKey((string) $r['src_original']));
                    unset($raw);
                }
                if ($rel !== null) {
                    Database::execute('UPDATE product_images SET src_local = ? WHERE id = ?', [$rel, $id]);
                    $s['done']++;
                } else {
                    $s['failed']++;
                    $this->noteFailure('product image', $id, (string) $r['src_original'], $raw === null && !isset($store->errors[$id]) ? 'download failed' : ($store->errors[$id] ?? $store->lastError));
                }
                $touched[(int) $r['product_id']] = true;
            }
            foreach (array_keys($touched) as $pid) {
                Database::execute(
                    "UPDATE products SET featured_image = (SELECT src_local FROM product_images WHERE product_id = ? AND src_local IS NOT NULL AND src_local <> '' ORDER BY position LIMIT 1) WHERE id = ?",
                    [$pid, $pid]
                );
            }
            return true;
        }

        // collection pictures
        $cols = Database::all("SELECT id, image_original FROM collections WHERE image_local IS NULL AND image_original IS NOT NULL AND image_original <> '' ORDER BY id LIMIT " . $batch);
        if ($cols) {
            $urls = [];
            foreach ($cols as $r) {
                $urls[(int) $r['id']] = (string) $r['image_original'];
            }
            Database::execute("UPDATE collections SET image_local = '' WHERE id IN (" . implode(',', array_keys($urls)) . ')');
            $store->errors = [];
            $results = $store->fetchMany($urls);
            foreach ($cols as $r) {
                $id  = (int) $r['id'];
                $this->current = 'collection #' . $id . ' ' . $r['image_original'];
                $raw = $results[$id] ?? null;
                unset($results[$id]);
                $rel = $raw !== null ? $store->saveWebp($raw, 'collections/' . $id, $this->imgKey((string) $r['image_original'])) : null;
                unset($raw);
                if ($rel !== null) {
                    Database::execute('UPDATE collections SET image_local = ? WHERE id = ?', [$rel, $id]);
                    $s['done']++;
                } else {
                    $s['failed']++;
                    $this->noteFailure('collection', $id, (string) $r['image_original'], $store->errors[$id] ?? $store->lastError);
                }
            }
            return true;
        }

        // linked files (chart / side images, perfume-note images)
        $files = Database::all("SELECT id, original_url FROM media_files WHERE path = '' AND original_url IS NOT NULL ORDER BY id LIMIT " . $batch);
        if ($files) {
            $urls = [];
            foreach ($files as $r) {
                $urls[(int) $r['id']] = (string) $r['original_url'];
            }
            Database::execute("UPDATE media_files SET path = '!failed' WHERE id IN (" . implode(',', array_keys($urls)) . ')');
            $store->errors = [];
            $results = $store->fetchMany($urls);
            foreach ($files as $r) {
                $id  = (int) $r['id'];
                $this->current = 'media_files #' . $id . ' ' . $r['original_url'];
                $raw = $results[$id] ?? null;
                unset($results[$id]);
                // voice notes, videos, PDFs: kept as they are; pictures: WebP
                $ext = strtolower(pathinfo((string) parse_url((string) $r['original_url'], PHP_URL_PATH), PATHINFO_EXTENSION));
                $isRaw = isset(ImageStore::RAW_EXT[$ext]);
                $rel = $raw === null ? null : ($isRaw ? $store->saveRaw($raw, 'files', $this->imgKey((string) $r['original_url']), $ext) : $store->saveWebp($raw, 'files', $this->imgKey((string) $r['original_url'])));
                unset($raw);
                if ($rel !== null) {
                    Database::execute('UPDATE media_files SET path = ?, mime_type = ?, size_bytes = ? WHERE id = ?', [$rel, $isRaw ? ImageStore::RAW_EXT[$ext] : 'image/webp', (int) @filesize(PUBLIC_PATH . $rel), $id]);
                    $s['done']++;
                } else {
                    $s['failed']++;
                    $this->noteFailure('file', $id, (string) $r['original_url'], $store->errors[$id] ?? $store->lastError);
                }
            }
            return true;
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Schema additions (safe to run every time)
    // ------------------------------------------------------------------

    private function ensureSchema(): void
    {
        if (!empty($this->state['schema_ok'])) {
            return;
        }
        $has = static fn(string $t, string $c): bool => (bool) Database::value(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c]);

        if (!$has('collections', 'banner_image')) {
            Database::execute('ALTER TABLE collections ADD COLUMN banner_image VARCHAR(1000) NULL AFTER image_local');
        }
        if (!$has('collections', 'metafields_json')) {
            Database::execute('ALTER TABLE collections ADD COLUMN metafields_json MEDIUMTEXT NULL AFTER banner_image');
        }
        if (!$has('media_files', 'shopify_gid')) {
            Database::execute('ALTER TABLE media_files ADD COLUMN shopify_gid VARCHAR(100) NULL, ADD UNIQUE KEY uq_media_gid (shopify_gid)');
        }
        CustomData::ensureSchema();
        $this->state['schema_ok'] = true;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function numId(string $gid): int
    {
        $pos = strrpos($gid, '/');
        return (int) ($pos === false ? $gid : substr($gid, $pos + 1));
    }

    /** Shopify date (UTC) -> store time zone, or null. */
    private function dt(?string $iso): ?string
    {
        if ($iso === null || $iso === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone((string) config('app.timezone', 'Asia/Kolkata')))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /** Image identity = URL without ?v=... so a re-uploaded edit keeps its place. */
    private function imgKey(string $url): string
    {
        return (string) strtok($url, '?');
    }

    /** If another row already uses this handle, make ours unique. */
    private function uniqueHandle(string $table, string $handle, int $shopifyId): string
    {
        $other = Database::value("SELECT shopify_id FROM `$table` WHERE handle = ?", [$handle]);
        if ($other === null || (int) $other === $shopifyId) {
            return mb_substr($handle, 0, 255);
        }
        return mb_substr($handle, 0, 240) . '-' . $shopifyId;
    }

    /** @return array<int,int> shopify product id => our product id */
    private function productMap(): array
    {
        if ($this->productMap === null) {
            $this->productMap = [];
            foreach (Database::all('SELECT id, shopify_id FROM products WHERE shopify_id IS NOT NULL') as $r) {
                $this->productMap[(int) $r['shopify_id']] = (int) $r['id'];
            }
        }
        return $this->productMap;
    }

    // ------------------------------------------------------------------
    // State (small JSON file) + lock
    // ------------------------------------------------------------------

    private function freshState(): array
    {
        return [
            'stage'       => 'start',
            'mode'        => 'full',
            'started'     => date('Y-m-d H:i:s'),
            'log'         => [],
            'schema_ok'   => false,
            'metaobjects' => ['types' => null, 'index' => 0, 'count' => 0],
            'products'    => ['phase' => 'new', 'op' => null, 'url' => null, 'objects' => 0, 'offset' => 0, 'done' => 0, 'size' => 0, 'total' => 0],
            'collections' => ['phase' => 'new', 'op' => null, 'url' => null, 'objects' => 0, 'offset' => 0, 'done' => 0, 'size' => 0, 'total' => 0],
            'relations'   => ['last' => 0, 'links' => 0],
            'files'       => ['gids' => null, 'index' => 0],
            'images'      => ['done' => 0, 'failed' => 0],
        ];
    }

    private function load(): void
    {
        $file = $this->dir . '/state.json';
        $st = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $this->state = is_array($st) ? array_replace_recursive($this->freshState(), $st) : $this->freshState();
        // array_replace_recursive would merge lists oddly; restore exact lists
        if (is_array($st)) {
            foreach (['metaobjects' => 'types', 'files' => 'gids'] as $k => $f) {
                $this->state[$k][$f] = $st[$k][$f] ?? null;
            }
            $this->state['log'] = $st['log'] ?? [];
        }
    }

    private function save(): void
    {
        $this->state['log'] = array_slice($this->state['log'], -60);
        $tmp = $this->dir . '/state.json.tmp';
        file_put_contents($tmp, json_encode($this->state, JSON_UNESCAPED_UNICODE));
        rename($tmp, $this->dir . '/state.json');
    }

    private function log(string $msg): void
    {
        $this->state['log'][] = date('H:i:s') . ' ' . $msg;
    }

    /** @return mixed result of $fn, or null when another step holds the lock */
    private function withLock(callable $fn): mixed
    {
        $fh = fopen($this->dir . '/lock', 'c');
        if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
            return null;
        }
        try {
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function safeReport(): array
    {
        $this->load();
        return $this->report();
    }

    /** Numbers + text the screen/cli shows. */
    private function report(): array
    {
        $st = $this->state;
        $stage = $st['stage'];

        $labels = [
            'start' => 'Starting', 'metaobjects' => 'Perfume notes & attributes', 'products' => 'Products', 'metafields' => 'Product custom fields',
            'collections' => 'Collections', 'relations' => 'Related products', 'files' => 'Linked files', 'images' => 'Images', 'done' => 'Finished',
        ];

        $detail = '';
        switch ($stage) {
            case 'metaobjects':
                $detail = $st['metaobjects']['types'] === null ? 'reading list' : ($st['metaobjects']['index'] . ' / ' . count($st['metaobjects']['types']) . ' types');
                break;
            case 'products':
            case 'metafields':
            case 'collections':
                $s = $st[$stage === 'metafields' ? 'products' : $stage];
                $detail = match ($s['phase']) {
                    'new'      => 'asking Shopify to prepare the export',
                    'wait'     => 'Shopify is preparing the export (' . ($s['status'] ?? '...') . ($s['objects'] ? ', ' . $s['objects'] . ' records so far' : '') . ')',
                    'download' => 'downloading export',
                    default    => $s['done'] . ' imported' . ($s['total'] ? ' of ' . $s['total'] : ''),
                };
                break;
            case 'files':
                $detail = $st['files']['gids'] === null ? 'scanning' : ($st['files']['index'] . ' / ' . count($st['files']['gids']));
                break;
            case 'images':
                $left = (int) Database::value('SELECT COUNT(*) FROM product_images WHERE src_local IS NULL')
                      + (int) Database::value("SELECT COUNT(*) FROM media_files WHERE path = '' AND original_url IS NOT NULL");
                $failed = (int) Database::value("SELECT COUNT(*) FROM product_images WHERE src_local = ''")
                        + (int) Database::value("SELECT COUNT(*) FROM media_files WHERE path = '!failed'");
                $detail = $st['images']['done'] . ' saved, ' . $left . ' left' . ($failed ? ', ' . $failed . ' failed (use "Retry failed images" to try them again)' : '');
                break;
            case 'relations':
                $detail = $st['relations']['links'] . ' links so far';
                break;
        }

        return [
            'stage'    => $stage,
            'label'    => $labels[$stage] ?? $stage,
            'detail'   => $detail,
            'finished' => $stage === 'done',
            'mode'     => $st['mode'] ?? 'full',
            'log'      => $st['log'],
            'counts'   => [
                'products'    => (int) Database::value('SELECT COUNT(*) FROM products'),
                'variants'    => (int) Database::value('SELECT COUNT(*) FROM product_variants'),
                'collections' => (int) Database::value('SELECT COUNT(*) FROM collections'),
                'images'      => (int) Database::value("SELECT COUNT(*) FROM product_images WHERE src_local IS NOT NULL AND src_local <> ''"),
            ],
        ];
    }
}