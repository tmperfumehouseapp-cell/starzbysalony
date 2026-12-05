<?php
/**
 * Products <-> Shopify product CSV.
 * Export: the same columns as Shopify, so the file opens in Excel and can also be imported into Shopify.
 * Import: rows grouped by Handle. Existing products (same handle) are updated, new handles become new products.
 * An empty cell never wipes anything: it means "leave as it is".
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Cache;
use App\Core\Database;
use App\Core\Html;

final class ProductCsv
{
    public const HEADER = [
        'Handle', 'Title', 'Body (HTML)', 'Vendor', 'Type', 'Tags', 'Published',
        'Option1 Name', 'Option1 Value', 'Option2 Name', 'Option2 Value', 'Option3 Name', 'Option3 Value',
        'Variant SKU', 'Variant Grams', 'Variant Inventory Tracker', 'Variant Inventory Qty', 'Variant Inventory Policy',
        'Variant Fulfillment Service', 'Variant Price', 'Variant Compare At Price', 'Variant Requires Shipping', 'Variant Taxable',
        'Variant Barcode', 'Image Src', 'Image Position', 'Image Alt Text', 'Gift Card', 'SEO Title', 'SEO Description',
        'Variant Image', 'Variant Weight Unit', 'Cost per item', 'Status',
        'Top Notes', 'Middle Notes', 'Base Notes',
    ];

    private const MAX_ROWS = 300;       // rows for one product
    private const MAX_IMAGES = 20;      // new pictures for one product

    // ------------------------------------------------------------------ export

    /** @param int[] $ids @return array<int, string[]> */
    public static function rows(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $base = rtrim((string) config('app.url', ''), '/');
        $products = [];
        foreach (Database::all("SELECT * FROM products WHERE id IN ($in)") as $p) {
            $products[(int) $p['id']] = $p;
        }
        $variants = $images = $options = $tags = [];
        foreach (Database::all("SELECT * FROM product_variants WHERE product_id IN ($in) ORDER BY position, id") as $v) {
            $variants[(int) $v['product_id']][] = $v;
        }
        foreach (Database::all("SELECT * FROM product_images WHERE product_id IN ($in) AND media_type = 'image' ORDER BY position, id") as $i) {
            $images[(int) $i['product_id']][] = $i;
        }
        foreach (Database::all("SELECT * FROM product_options WHERE product_id IN ($in) ORDER BY position") as $o) {
            $options[(int) $o['product_id']][(int) $o['position']] = (string) $o['name'];
        }
        foreach (Database::all("SELECT product_id, tag FROM product_tags WHERE product_id IN ($in) ORDER BY tag") as $t) {
            $tags[(int) $t['product_id']][] = (string) $t['tag'];
        }
        $noteCols = array_flip(NoteLibrary::COLUMNS);          // top_notes => 'Top Notes'
        $noteVals = [];
        foreach (Database::all("SELECT product_id, mkey, value FROM product_metafields WHERE product_id IN ($in) AND namespace = 'custom' AND mkey IN ('top_notes','middle_notes','base_notes')") as $m) {
            $noteVals[(int) $m['product_id']][$noteCols[(string) $m['mkey']]] = NoteLibrary::namesOf((string) $m['value']);
        }
        $src = static function (array $i) use ($base): string {
            $o = (string) ($i['src_original'] ?? '');
            if (preg_match('#^https?://#i', $o)) {
                return $o;
            }
            $l = (string) ($i['src_local'] ?? '');
            return $l !== '' && $l[0] === '/' ? $base . $l : '';
        };
        $money = static fn($v) => $v === null || $v === '' ? '' : number_format((float) $v, 2, '.', '');

        $out = [];
        foreach ($ids as $id) {
            $p = $products[$id] ?? null;
            if (!$p) {
                continue;
            }
            $vs = $variants[$id] ?? [];
            $is = $images[$id] ?? [];
            $os = $options[$id] ?? [];
            $imgById = [];
            foreach ($is as $i) {
                $imgById[(int) $i['id']] = $src($i);
            }
            $n = max(1, count($vs), count($is));
            for ($k = 0; $k < $n; $k++) {
                $v = $vs[$k] ?? null;
                $img = $is[$k] ?? null;
                $first = $k === 0;
                $row = array_fill_keys(self::HEADER, '');
                $row['Handle'] = (string) $p['handle'];
                if ($first) {
                    $row['Title'] = (string) $p['title'];
                    $row['Body (HTML)'] = (string) ($p['description_html'] ?? '');
                    $row['Vendor'] = (string) ($p['vendor'] ?? '');
                    $row['Type'] = (string) ($p['product_type'] ?? '');
                    $row['Tags'] = implode(', ', $tags[$id] ?? []);
                    $row['Published'] = $p['status'] === 'active' ? 'TRUE' : 'FALSE';
                    $row['Gift Card'] = 'FALSE';
                    $row['SEO Title'] = (string) ($p['seo_title'] ?? '');
                    $row['SEO Description'] = (string) ($p['seo_description'] ?? '');
                    $row['Status'] = (string) $p['status'];
                    foreach ($noteVals[$id] ?? [] as $col => $names) {
                        $row[$col] = $names;
                    }
                }
                if ($v) {
                    for ($o = 1; $o <= 3; $o++) {
                        if ($first || $v['option' . $o] !== null) {
                            $row["Option$o Name"] = $first ? ($os[$o] ?? ($o === 1 && !$os ? 'Title' : '')) : '';
                        }
                        $row["Option$o Value"] = (string) ($v['option' . $o] ?? ($o === 1 && !$os ? 'Default Title' : ''));
                    }
                    $row['Variant SKU'] = (string) ($v['sku'] ?? '');
                    $row['Variant Grams'] = $v['weight_grams'] === null ? '' : (string) (int) $v['weight_grams'];
                    $row['Variant Inventory Tracker'] = (int) $v['track_inventory'] === 1 ? 'shopify' : '';
                    $row['Variant Inventory Qty'] = (string) (int) $v['inventory_qty'];
                    $row['Variant Inventory Policy'] = (string) $v['inventory_policy'];
                    $row['Variant Fulfillment Service'] = 'manual';
                    $row['Variant Price'] = $money($v['price']);
                    $row['Variant Compare At Price'] = $money($v['compare_at_price']);
                    $row['Variant Requires Shipping'] = (int) $v['requires_shipping'] === 1 ? 'TRUE' : 'FALSE';
                    $row['Variant Taxable'] = (int) $v['taxable'] === 1 ? 'TRUE' : 'FALSE';
                    $row['Variant Barcode'] = (string) ($v['barcode'] ?? '');
                    $row['Variant Image'] = $v['image_id'] ? ($imgById[(int) $v['image_id']] ?? '') : '';
                    $row['Variant Weight Unit'] = 'g';
                    $row['Cost per item'] = $money($v['cost']);
                }
                if ($img) {
                    $row['Image Src'] = $src($img);
                    $row['Image Position'] = (string) ($k + 1);
                    $row['Image Alt Text'] = (string) ($img['alt'] ?? '');
                }
                $out[] = array_values($row);
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ import

    /**
     * @param array $list [{handle, rows:[{column: value}]}]
     * @return array<int, array{handle:string,title:string,action:string,changes:string[],errors:string[],id:int|null}>
     */
    public static function import(array $list, bool $apply, bool $overwrite): array
    {
        $out = [];
        $changed = false;
        foreach ($list as $item) {
            NoteLibrary::forget();
            $handle = is_array($item) ? self::handle((string) ($item['handle'] ?? '')) : '';
            $rows = is_array($item) && is_array($item['rows'] ?? null) ? array_values(array_filter($item['rows'], 'is_array')) : [];
            $res = ['handle' => $handle, 'title' => '', 'action' => 'error', 'changes' => [], 'notes' => [], 'errors' => [], 'id' => null];
            try {
                if ($handle === '') {
                    throw new \InvalidArgumentException('Handle is empty or not valid.');
                }
                if (!$rows || count($rows) > self::MAX_ROWS) {
                    throw new \InvalidArgumentException('A product needs 1 to ' . self::MAX_ROWS . ' rows.');
                }
                $rows = array_map(static fn($r) => array_map(static fn($v) => is_scalar($v) ? trim((string) $v) : '', $r), $rows);
                $pid = (int) Database::value('SELECT id FROM products WHERE handle = ?', [$handle]);
                if ($pid && !$overwrite) {
                    $res['action'] = 'skip';
                    $res['id'] = $pid;
                    $res['title'] = (string) Database::value('SELECT title FROM products WHERE id = ?', [$pid]);
                    $res['changes'][] = 'Already in your store. Tick "Update products that already exist" to change it.';
                } else {
                    $res = array_merge($res, Database::transaction(static function () use ($pid, $handle, $rows, $apply): array {
                        $r = $pid ? self::update($pid, $rows, $apply) : self::create($handle, $rows, $apply);
                        if (!$apply) {
                            throw new DryRun($r);       // undo everything: this was only a preview
                        }
                        return $r;
                    }));
                }
            } catch (DryRun $d) {
                $res = array_merge($res, $d->result);
            } catch (\InvalidArgumentException $e) {
                $res['action'] = 'error';
                $res['errors'][] = $e->getMessage();
            } catch (\PDOException $e) {
                app_log('products.import ' . $handle . ' failed: ' . $e->getMessage());
                $res['action'] = 'error';
                $res['errors'][] = 'Could not save this product (a value is too long or not valid). Nothing was changed for it.';
            }
            if ($apply && in_array($res['action'], ['create', 'update'], true)) {
                $changed = true;
                if (!empty($res['pictures'])) {
                    self::download((int) $res['id']);
                }
            }
            unset($res['pictures']);
            $out[] = $res;
        }
        if ($changed) {
            Cache::flush('pages');
            Cache::flush('data');
        }
        return $out;
    }

    private static function handle(string $h): string
    {
        $h = strtolower(trim($h));
        $h = preg_replace('/[^a-z0-9]+/', '-', $h) ?? '';
        $h = trim($h, '-');
        return strlen($h) <= 255 ? $h : '';
    }

    /** The product details from the first row that has them (Shopify puts them on the first row). */
    private static function productFields(array $rows): array
    {
        $f = [];
        foreach (['Title', 'Body (HTML)', 'Vendor', 'Type', 'Tags', 'Published', 'SEO Title', 'SEO Description', 'Status'] as $c) {
            foreach ($rows as $r) {
                if (($r[$c] ?? '') !== '') {
                    $f[$c] = $r[$c];
                    break;
                }
            }
        }
        if (isset($f['Title']) && mb_strlen($f['Title']) > 500) {
            throw new \InvalidArgumentException('Title is longer than 500 characters.');
        }
        foreach (['Vendor', 'Type'] as $c) {
            if (isset($f[$c]) && mb_strlen($f[$c]) > 255) {
                throw new \InvalidArgumentException($c . ' is longer than 255 characters.');
            }
        }
        $status = null;
        if (isset($f['Status'])) {
            $status = strtolower($f['Status']);
            if (!in_array($status, ['active', 'draft', 'archived'], true)) {
                throw new \InvalidArgumentException('Status must be active, draft or archived (found "' . $f['Status'] . '").');
            }
        } elseif (isset($f['Published'])) {
            $status = self::bool($f['Published']) ? 'active' : 'draft';
        }
        $f['_status'] = $status;
        if (isset($f['Tags'])) {
            $tags = [];
            foreach (explode(',', $f['Tags']) as $t) {
                $t = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $t) ?? '');
                if ($t !== '') {
                    $tags[mb_strtolower($t)] ??= mb_substr($t, 0, 255);
                }
            }
            $f['_tags'] = array_values($tags);
        }
        return $f;
    }

    private static function bool(string $v): bool
    {
        return in_array(strtolower($v), ['true', 'yes', '1', 'y'], true);
    }

    /** Variant rows: rows that carry an option value, a SKU or a price. */
    private static function variantRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $n => $r) {
            if (($r['Option1 Value'] ?? '') !== '' || ($r['Variant SKU'] ?? '') !== '' || ($r['Variant Price'] ?? '') !== '') {
                $out[$n] = $r;
            }
        }
        return $out;
    }

    /** Changes for one variant row: column => [db column, new value]. Empty cells are skipped. */
    private static function variantData(array $r, int $line): array
    {
        $d = [];
        $num = static function (string $col, bool $int = false) use ($r, $line): ?float {
            $v = str_replace([',', '₹', ' '], '', (string) ($r[$col] ?? ''));
            if ($v === '') {
                return null;
            }
            if (!is_numeric($v) || (float) $v < 0 || (float) $v > 100_000_000 || ($int && (float) $v != (int) $v)) {
                throw new \InvalidArgumentException('Row ' . $line . ': "' . $col . '" must be a ' . ($int ? 'whole ' : '') . 'number (found "' . $r[$col] . '").');
            }
            return (float) $v;
        };
        if (($v = $num('Variant Price')) !== null) { $d['price'] = round($v, 2); }
        if (($v = $num('Variant Compare At Price')) !== null) { $d['compare_at_price'] = $v > 0 ? round($v, 2) : null; }
        if (($v = $num('Cost per item')) !== null) { $d['cost'] = round($v, 2); }
        if (($v = $num('Variant Grams', true)) !== null) { $d['weight_grams'] = (int) $v; }
        $q = str_replace([',', ' '], '', (string) ($r['Variant Inventory Qty'] ?? ''));
        if ($q !== '') {
            if (!preg_match('/^-?\d{1,9}$/', $q)) {
                throw new \InvalidArgumentException('Row ' . $line . ': "Variant Inventory Qty" must be a whole number (found "' . $r['Variant Inventory Qty'] . '").');
            }
            $d['inventory_qty'] = (int) $q;
        }
        foreach (['Variant SKU' => 'sku', 'Variant Barcode' => 'barcode'] as $col => $db) {
            if (($r[$col] ?? '') !== '') {
                if (mb_strlen($r[$col]) > 100) {
                    throw new \InvalidArgumentException('Row ' . $line . ': "' . $col . '" is longer than 100 characters.');
                }
                $d[$db] = $r[$col];
            }
        }
        if (($r['Variant Inventory Policy'] ?? '') !== '') {
            $d['inventory_policy'] = strtolower($r['Variant Inventory Policy']) === 'continue' ? 'continue' : 'deny';
        }
        if (($r['Variant Inventory Tracker'] ?? '') !== '') {
            $d['track_inventory'] = 1;
        }
        foreach (['Variant Requires Shipping' => 'requires_shipping', 'Variant Taxable' => 'taxable'] as $col => $db) {
            if (($r[$col] ?? '') !== '') {
                $d[$db] = self::bool($r[$col]) ? 1 : 0;
            }
        }
        return $d;
    }

    private static function optionValues(array $r): array
    {
        $o = [];
        for ($i = 1; $i <= 3; $i++) {
            $v = mb_substr((string) ($r["Option$i Value"] ?? ''), 0, 255);
            $o[$i] = $v === '' || ($i === 1 && $v === 'Default Title') ? null : $v;
        }
        return $o;
    }

    private static function label(array $v): string
    {
        $t = implode(' / ', array_filter([$v['option1'] ?? null, $v['option2'] ?? null, $v['option3'] ?? null], static fn($x) => $x !== null && $x !== ''));
        return $t !== '' ? $t : 'Default';
    }

    private static function rs(mixed $v): string
    {
        return $v === null || $v === '' ? '(empty)' : '₹' . number_format((float) $v, fmod((float) $v, 1.0) ? 2 : 0);
    }

    private static function show(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '(empty)';
        }
        $s = (string) $v;
        return mb_strlen($s) > 60 ? mb_substr($s, 0, 57) . '…' : $s;
    }

    /** Adds the option names (from the first row) the product does not have yet. */
    private static function ensureOptions(int $pid, array $rows): void
    {
        $have = array_map('intval', array_column(Database::all('SELECT position FROM product_options WHERE product_id = ?', [$pid]), 'position'));
        for ($i = 1; $i <= 3; $i++) {
            $name = '';
            foreach ($rows as $r) {
                if (($r["Option$i Name"] ?? '') !== '') {
                    $name = $r["Option$i Name"];
                    break;
                }
            }
            if ($name !== '' && !in_array($i, $have, true) && !($i === 1 && $name === 'Title')) {
                Database::insert('product_options', ['product_id' => $pid, 'position' => $i, 'name' => mb_substr($name, 0, 255)]);
            }
        }
    }

    /** Keeps product_option_values in step with the variants (the product page builds its buttons from them). */
    private static function syncOptionValues(int $pid): void
    {
        foreach (Database::all('SELECT id, position FROM product_options WHERE product_id = ?', [$pid]) as $o) {
            $col = 'option' . (int) $o['position'];
            $have = array_map('strval', array_column(Database::all('SELECT value FROM product_option_values WHERE option_id = ?', [(int) $o['id']]), 'value'));
            $pos = count($have);
            foreach (Database::all("SELECT DISTINCT $col v FROM product_variants WHERE product_id = ? AND $col IS NOT NULL ORDER BY position, id", [$pid]) as $v) {
                if (!in_array((string) $v['v'], $have, true)) {
                    Database::insert('product_option_values', ['option_id' => (int) $o['id'], 'position' => $pos++, 'value' => (string) $v['v']]);
                    $have[] = (string) $v['v'];
                }
            }
        }
    }

    private static function refresh(int $pid, string $title, string $vendor, string $type, array $tags): void
    {
        Database::execute('UPDATE products p SET
            price_min = COALESCE((SELECT MIN(price) FROM product_variants WHERE product_id = p.id AND channel <> \'admin\'), (SELECT MIN(price) FROM product_variants WHERE product_id = p.id), 0),
            price_max = COALESCE((SELECT MAX(price) FROM product_variants WHERE product_id = p.id AND channel <> \'admin\'), (SELECT MAX(price) FROM product_variants WHERE product_id = p.id), 0),
            compare_at_max = (SELECT MAX(compare_at_price) FROM product_variants WHERE product_id = p.id),
            search_text = ?, updated_at = NOW()
            WHERE p.id = ?', [mb_substr(trim(preg_replace('/\s+/u', ' ', $title . ' ' . $vendor . ' ' . $type . ' ' . implode(' ', $tags)) ?? ''), 0, 20000), $pid]);
    }

    private static function setTags(int $pid, array $tags): void
    {
        Database::execute('DELETE FROM product_tags WHERE product_id = ?', [$pid]);
        foreach ($tags as $t) {
            Database::execute('INSERT IGNORE INTO product_tags (product_id, tag) VALUES (?, ?)', [$pid, $t]);
        }
    }

    /** New pictures (Image Src) the product does not have yet: any https picture link (Shopify, our site, Google Drive, ...). */
    private static function addImages(int $pid, array $rows, array &$changes, array &$notes): int
    {
        $have = [];
        foreach (Database::all('SELECT src_original, src_local FROM product_images WHERE product_id = ?', [$pid]) as $i) {
            $have[strtok((string) $i['src_original'], '?')] = true;
            $have[(string) $i['src_local']] = true;
        }
        $base = rtrim((string) config('app.url', ''), '/');
        $pos = (int) Database::value('SELECT COALESCE(MAX(position), 0) FROM product_images WHERE product_id = ?', [$pid]);
        $added = 0;
        $skipped = 0;
        foreach ($rows as $r) {
            $url = (string) ($r['Image Src'] ?? '');
            if ($url === '') {
                continue;
            }
            $key = strtok($url, '?');
            $local = $base !== '' && str_starts_with($url, $base . '/') ? substr($url, strlen($base)) : '';
            if (isset($have[$key]) || ($local !== '' && isset($have[$local]))) {
                continue;
            }
            $have[$key] = true;
            if (!preg_match('#^https://[^\s]+$#i', $url) || mb_strlen($url) > 500 || $added >= self::MAX_IMAGES) {
                $skipped++;
                continue;
            }
            Database::insert('product_images', ['product_id' => $pid, 'position' => ++$pos, 'src_original' => $url,
                'alt' => mb_substr((string) ($r['Image Alt Text'] ?? ''), 0, 500), 'media_type' => 'image']);
            $added++;
        }
        if ($added) {
            $changes[] = $added . ' new picture' . ($added > 1 ? 's' : '');
        }
        if ($skipped) {
            $notes[] = $skipped . ' picture link' . ($skipped > 1 ? 's' : '') . ' skipped (a link must start with https://, at most ' . self::MAX_IMAGES . ' pictures)';
        }
        return $added;
    }

    /**
     * Top / Middle / Base Notes: "Lavender, Mint" -> the notes with those names in the notes library (their pictures come
     * along). A name not in the library is added to it without a picture (the page shows its first letter until a
     * picture is uploaded in Settings > Custom data > Perfume note). An empty cell leaves the product's notes as they are.
     */
    private static function setNotes(int $pid, array $rows, array &$changes, array &$notes): void
    {
        $noPhoto = [];
        foreach (NoteLibrary::COLUMNS as $col => $mkey) {
            $cell = '';
            foreach ($rows as $r) {
                if (($r[$col] ?? '') !== '') {
                    $cell = (string) $r[$col];
                    break;
                }
            }
            $names = NoteLibrary::split($cell);
            if (!$names) {
                continue;
            }
            $gids = [];
            $shown = [];
            foreach ($names as $n) {
                $e = NoteLibrary::ensure($n);
                $gids[] = $e['gid'];
                $shown[] = $e['name'];
                if (!$e['photo']) {
                    $noPhoto[$e['name']] = true;
                }
            }
            $json = json_encode(array_values(array_unique($gids)), JSON_UNESCAPED_SLASHES);
            $old = Database::value("SELECT value FROM product_metafields WHERE product_id = ? AND namespace = 'custom' AND mkey = ?", [$pid, $mkey]);
            if ($old === $json) {
                continue;
            }
            Database::execute(
                "INSERT INTO product_metafields (product_id, namespace, mkey, type, value) VALUES (?, 'custom', ?, 'list.metaobject_reference', ?)
                 ON DUPLICATE KEY UPDATE type = VALUES(type), value = VALUES(value)",
                [$pid, $mkey, $json]
            );
            $changes[] = $col . ': ' . implode(', ', $shown);
        }
        if ($noPhoto) {
            $notes[] = 'No picture yet for: ' . implode(', ', array_keys($noPhoto)) . ' (upload it in Settings > Custom data > Perfume note; the file name = the note name)';
        }
    }

    /** Copies the new pictures to our server right away (like the Shopify copy does). */
    private static function download(int $pid): void
    {
        $pending = Database::all('SELECT id, src_original FROM product_images WHERE product_id = ? AND src_local IS NULL AND src_original IS NOT NULL ORDER BY position LIMIT ' . self::MAX_IMAGES, [$pid]);
        if (!$pending) {
            return;
        }
        $store = new ImageStore();
        $urls = [];
        $raws = [];
        foreach ($pending as $r) {
            $u = (string) $r['src_original'];
            if (preg_match('#^https://cdn\.shopify\.com/#i', $u)) {
                $urls[(int) $r['id']] = $u;
            } else {
                $raws[(int) $r['id']] = $store->fetchPublic($u);      // any other link: one at a time, checked
                $urls[(int) $r['id']] = $u;
            }
        }
        $shop = array_diff_key($urls, $raws);
        foreach (($shop ? $store->fetchMany($shop) : []) + $raws as $id => $raw) {
            $rel = $raw !== null ? $store->saveWebp($raw, 'products/' . $pid, substr(sha1($urls[$id]), 0, 16)) : null;
            if ($rel !== null) {
                Database::execute('UPDATE product_images SET src_local = ? WHERE id = ?', [$rel, $id]);
            }
        }
        Database::execute(
            "UPDATE products SET featured_image = (SELECT src_local FROM product_images WHERE product_id = ? AND src_local IS NOT NULL AND src_local <> '' ORDER BY position LIMIT 1) WHERE id = ?",
            [$pid, $pid]
        );
    }

    private static function update(int $pid, array $rows, bool $apply): array
    {
        $p = Database::one('SELECT * FROM products WHERE id = ? FOR UPDATE', [$pid]);
        $f = self::productFields($rows);
        $changes = [];
        $set = [];
        $args = [];
        $field = static function (string $label, string $col, ?string $new) use ($p, &$changes, &$set, &$args): void {
            if ($new === null || (string) ($p[$col] ?? '') === $new) {
                return;
            }
            $changes[] = $label . ': ' . self::show($p[$col]) . ' → ' . self::show($new);
            $set[] = "$col = ?";
            $args[] = $new;
        };
        $field('Title', 'title', $f['Title'] ?? null);
        if (isset($f['Body (HTML)'])) {
            $field('Description', 'description_html', Html::clean($f['Body (HTML)']));
        }
        $field('Vendor', 'vendor', $f['Vendor'] ?? null);
        $field('Type', 'product_type', $f['Type'] ?? null);
        $field('SEO title', 'seo_title', isset($f['SEO Title']) ? mb_substr($f['SEO Title'], 0, 500) : null);
        $field('SEO description', 'seo_description', isset($f['SEO Description']) ? mb_substr($f['SEO Description'], 0, 5000) : null);
        $field('Status', 'status', $f['_status']);
        if ($f['_status'] === 'active' && $p['published_at'] === null) {
            $set[] = 'published_at = NOW()';
        }

        $oldTags = array_column(Database::all('SELECT tag FROM product_tags WHERE product_id = ? ORDER BY tag', [$pid]), 'tag');
        $tags = $oldTags;
        if (isset($f['_tags'])) {
            $a = array_map('mb_strtolower', $oldTags);
            $b = array_map('mb_strtolower', $f['_tags']);
            sort($a);
            sort($b);
            if ($a !== $b) {
                $plus = array_diff($b, $a);
                $minus = array_diff($a, $b);
                $changes[] = 'Tags: ' . trim(($plus ? '+ ' . implode(', ', $plus) . ' ' : '') . ($minus ? '− ' . implode(', ', $minus) : ''));
                $tags = $f['_tags'];
                self::setTags($pid, $tags);
            }
        }

        // variants: matched by SKU first, then by the option values
        self::ensureOptions($pid, $rows);
        $vs = Database::all('SELECT * FROM product_variants WHERE product_id = ? ORDER BY position, id', [$pid]);
        $used = [];
        $newVariants = 0;
        foreach (self::variantRows($rows) as $n => $r) {
            $line = (int) ($r['_line'] ?? $n + 2);
            $d = self::variantData($r, $line);
            $opts = self::optionValues($r);
            $match = null;
            if (($r['Variant SKU'] ?? '') !== '') {
                foreach ($vs as $k => $v) {
                    if (!isset($used[$k]) && (string) $v['sku'] === $r['Variant SKU']) {
                        $match = $k;
                        break;
                    }
                }
            }
            if ($match === null) {
                foreach ($vs as $k => $v) {
                    if (isset($used[$k])) {
                        continue;
                    }
                    $same = true;
                    for ($i = 1; $i <= 3; $i++) {
                        if (mb_strtolower((string) ($v['option' . $i] ?? '')) !== mb_strtolower((string) ($opts[$i] ?? ''))) {
                            $same = false;
                            break;
                        }
                    }
                    if ($same || (count($vs) === 1 && $opts[1] === null)) {
                        $match = $k;
                        break;
                    }
                }
            }
            if ($match === null) {
                if (!isset($d['price'])) {
                    throw new \InvalidArgumentException('Row ' . $line . ': new variant "' . self::label(['option1' => $opts[1], 'option2' => $opts[2], 'option3' => $opts[3]]) . '" needs a Variant Price.');
                }
                if ($opts[1] === null) {
                    throw new \InvalidArgumentException('Row ' . $line . ': no variant matches this SKU, and there is no Option1 Value to add it as a new one.');
                }
                Database::insert('product_variants', $d + [
                    'product_id' => $pid, 'position' => count($vs) + $newVariants + 1,
                    'title' => mb_substr(implode(' / ', array_filter($opts)), 0, 500),
                    'option1' => $opts[1], 'option2' => $opts[2], 'option3' => $opts[3],
                    'channel' => ProductVariantsEditor::sizeChannel($opts[1]),      // 10 ml: admin only
                ]);
                $newVariants++;
                $changes[] = 'New variant ' . self::label(['option1' => $opts[1], 'option2' => $opts[2], 'option3' => $opts[3]]) . ' at ' . self::rs($d['price']);
                continue;
            }
            $used[$match] = true;
            $v = $vs[$match];
            $vset = [];
            $vargs = [];
            $names = ['price' => 'price', 'compare_at_price' => 'compare-at price', 'cost' => 'cost', 'weight_grams' => 'weight (g)', 'inventory_qty' => 'stock',
                'sku' => 'SKU', 'barcode' => 'barcode', 'inventory_policy' => 'sell when out of stock', 'track_inventory' => 'track stock',
                'requires_shipping' => 'needs shipping', 'taxable' => 'charge tax'];
            foreach ($d as $col => $new) {
                $old = $v[$col];
                $same = in_array($col, ['price', 'compare_at_price', 'cost'], true)
                    ? ($old === null ? $new === null : $new !== null && abs((float) $old - (float) $new) < 0.005)
                    : (string) ($old ?? '') === (string) ($new ?? '');
                if ($same) {
                    continue;
                }
                if ($col === 'inventory_policy') {
                    $show = static fn($x) => $x === 'continue' ? 'yes' : 'no';
                    $changes[] = self::label($v) . ' ' . $names[$col] . ': ' . $show($old) . ' → ' . $show($new);
                } elseif (in_array($col, ['price', 'compare_at_price', 'cost'], true)) {
                    $changes[] = self::label($v) . ' ' . $names[$col] . ': ' . self::rs($old) . ' → ' . self::rs($new);
                } else {
                    $changes[] = self::label($v) . ' ' . $names[$col] . ': ' . self::show($old) . ' → ' . self::show($new);
                }
                $vset[] = "`$col` = ?";
                $vargs[] = $new;
            }
            if ($vset) {
                Database::execute('UPDATE product_variants SET ' . implode(', ', $vset) . ' WHERE id = ?', [...$vargs, (int) $v['id']]);
            }
        }
        if ($newVariants) {
            self::syncOptionValues($pid);
        }
        $notes = [];
        $pictures = self::addImages($pid, $rows, $changes, $notes);
        self::setNotes($pid, $rows, $changes, $notes);

        if ($set) {
            Database::execute('UPDATE products SET ' . implode(', ', $set) . ' WHERE id = ?', [...$args, $pid]);
        }
        $title = (string) ($f['Title'] ?? $p['title']);
        if ($changes) {
            self::refresh($pid, $title, (string) ($f['Vendor'] ?? $p['vendor'] ?? ''), (string) ($f['Type'] ?? $p['product_type'] ?? ''), $tags);
        }
        return ['title' => $title, 'action' => $changes ? 'update' : 'same', 'changes' => $changes, 'notes' => $notes, 'id' => $pid, 'pictures' => $pictures];
    }

    private static function create(string $handle, array $rows, bool $apply): array
    {
        $f = self::productFields($rows);
        if (($f['Title'] ?? '') === '') {
            throw new \InvalidArgumentException('New product: the Title column is empty.');
        }
        $status = $f['_status'] ?? 'draft';
        $pid = Database::insert('products', [
            'handle' => $handle, 'title' => $f['Title'],
            'description_html' => isset($f['Body (HTML)']) ? Html::clean($f['Body (HTML)']) : null,
            'vendor' => $f['Vendor'] ?? null, 'product_type' => $f['Type'] ?? null, 'status' => $status,
            'seo_title' => isset($f['SEO Title']) ? mb_substr($f['SEO Title'], 0, 500) : null,
            'seo_description' => isset($f['SEO Description']) ? mb_substr($f['SEO Description'], 0, 5000) : null,
            'price_min' => 0, 'price_max' => 0,
            'published_at' => $status === 'active' ? date('Y-m-d H:i:s') : null,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $tags = $f['_tags'] ?? [];
        self::setTags($pid, $tags);
        self::ensureOptions($pid, $rows);
        $vrows = self::variantRows($rows);
        if (!$vrows) {
            throw new \InvalidArgumentException('New product: add at least one row with a Variant Price.');
        }
        $pos = 0;
        $seen = [];
        $changes = ['New product (' . $status . ')'];
        foreach ($vrows as $n => $r) {
            $line = (int) ($r['_line'] ?? $n + 2);
            $d = self::variantData($r, $line);
            if (!isset($d['price'])) {
                throw new \InvalidArgumentException('Row ' . $line . ': Variant Price is empty.');
            }
            $opts = self::optionValues($r);
            $key = mb_strtolower(implode('|', $opts));
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('Row ' . $line . ': the same option values are on two rows.');
            }
            $seen[$key] = true;
            $d += ['inventory_policy' => 'deny', 'track_inventory' => isset($d['inventory_qty']) ? 1 : 0, 'requires_shipping' => 1, 'taxable' => 1];
            Database::insert('product_variants', $d + [
                'product_id' => $pid, 'position' => ++$pos,
                'title' => mb_substr(implode(' / ', array_filter($opts)) ?: 'Default Title', 0, 500),
                'option1' => $opts[1], 'option2' => $opts[2], 'option3' => $opts[3],
                'channel' => ProductVariantsEditor::sizeChannel($opts[1]),      // 10 ml: admin only
            ]);
            $changes[] = self::label(['option1' => $opts[1], 'option2' => $opts[2], 'option3' => $opts[3]]) . ' at ' . self::rs($d['price']);
        }
        self::syncOptionValues($pid);
        $notes = [];
        $pictures = self::addImages($pid, $rows, $changes, $notes);
        self::setNotes($pid, $rows, $changes, $notes);
        self::refresh($pid, $f['Title'], (string) ($f['Vendor'] ?? ''), (string) ($f['Type'] ?? ''), $tags);
        return ['title' => $f['Title'], 'action' => 'create', 'changes' => $changes, 'notes' => $notes, 'id' => $apply ? $pid : null, 'pictures' => $pictures];
    }
}

/** Thrown at the end of a preview so the transaction rolls everything back. */
final class DryRun extends \RuntimeException
{
    public function __construct(public readonly array $result)
    {
        parent::__construct('preview');
    }
}
