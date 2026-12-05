<?php
/** Shopify import: status / run one slice / reset / retry failed images. Owner only. */

declare(strict_types=1);

namespace App\Api;

use App\Services\ShopifyClient;
use App\Services\ShopifyImporter;

final class ImportApi
{
    public function status(array $in): array
    {
        $configured = false;
        try {
            $configured = (new ShopifyClient())->isConfigured();
        } catch (\Throwable) {
        }
        if (!$configured) {
            return ['configured' => false];
        }
        return ['configured' => true] + (new ShopifyImporter())->status();
    }

    public function run(array $in): array
    {
        session_write_close();       // do not block other pages while the import works
        @set_time_limit(120);
        @ignore_user_abort(true);
        return ['configured' => true] + (new ShopifyImporter())->run();
    }

    public function reset(array $in): array
    {
        session_write_close();
        $imp = new ShopifyImporter();
        $imp->reset();
        return ['configured' => true] + $imp->status();
    }

    public function retry(array $in): array
    {
        session_write_close();
        $imp = new ShopifyImporter();
        $n = $imp->retryFailedImages();
        return ['configured' => true, 'message' => $n . ' images put back in the queue.'] + $imp->status();
    }

    /** Collections that came from Shopify, for "Update photos from Shopify" (attar first). */
    public function photosCollections(array $in): array
    {
        $rows = \App\Core\Database::all('SELECT c.id, c.title, c.handle, (SELECT COUNT(*) FROM collection_products cp WHERE cp.collection_id = c.id) n
            FROM collections c WHERE c.shopify_id IS NOT NULL ORDER BY (c.handle LIKE \'%attar%\') DESC, c.title');
        return ['collections' => array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'handle' => (string) $r['handle'], 'count' => (int) $r['n']], $rows)];
    }

    /** Params: collection_id, after (cursor from the last step). A few products per call; the page calls again with "next". */
    public function photosStep(array $in): array
    {
        session_write_close();
        @set_time_limit(180);
        @ignore_user_abort(true);
        $after = trim((string) ($in['after'] ?? ''));
        try {
            return (new ShopifyImporter())->photosStep((int) ($in['collection_id'] ?? 0), $after !== '' ? $after : null);
        } catch (\RuntimeException $e) {
            throw new ApiException($e->getMessage(), 409);
        }
    }

    /** Product page: update this one product's photos from Shopify. Params: id */
    public function photosProduct(array $in): array
    {
        session_write_close();
        @set_time_limit(120);
        try {
            return (new ShopifyImporter())->photosOne((int) ($in['id'] ?? 0));
        } catch (\RuntimeException $e) {
            throw new ApiException($e->getMessage(), 409);
        }
    }

    /** Copy only what is new in Shopify: new collections (and their new products) and missing menus. */
    public function syncNew(array $in): array
    {
        session_write_close();
        @set_time_limit(300);
        @ignore_user_abort(true);
        $r = (new ShopifyImporter())->syncNew();
        \App\Core\Cache::flush('pages');
        \App\Core\Cache::flush('data');
        return $r;
    }
}
