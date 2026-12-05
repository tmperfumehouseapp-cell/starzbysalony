<?php
/**
 * ContentImporter: makes sure the things a Shopify theme reads besides products exist in the database:
 * menus (main-menu, footer) and pages. Runs when a theme is published. Never overwrites anything that
 * already exists, and never stops the publish if Shopify can not be reached.
 */

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class ContentImporter
{
    /** @return array{menus:bool,pages:int,note:string} */
    public static function run(): array
    {
        $res = ['menus' => false, 'pages' => 0, 'note' => ''];
        try {
            ThemeSeeder::seedMenus();
            $res['menus'] = true;
        } catch (\Throwable $e) {
            app_log('content.menus: ' . $e->getMessage());
        }
        try {
            self::shopMetafields();
        } catch (\Throwable $e) {
            app_log('content.shopMetafields: ' . $e->getMessage());
        }
        try {
            $res['pages'] = self::pages();
        } catch (\Throwable $e) {
            $res['note'] = mb_substr($e->getMessage(), 0, 160);
            app_log('content.pages: ' . $e->getMessage());
        }
        return $res;
    }

    /** Home-page numbers copied from Shopify once; when that did not work, try again at most every 6 hours. */
    public static function ensureShopMetafields(): void
    {
        try {
            if (Database::value("SELECT COUNT(*) FROM site_settings WHERE skey LIKE 'shop.metafield.custom.%'")) {
                return;
            }
            $mark = BASE_PATH . '/storage/cache/shopmeta-import.try';
            if (is_file($mark) && time() - (int) filemtime($mark) < 21600) {
                return;
            }
            @touch($mark);
            self::shopMetafields();
        } catch (\Throwable $e) {
            app_log('content.ensureShopMetafields: ' . $e->getMessage());
        }
    }

    /** Copies the shop-wide numbers the home page shows (total bottles sold, top 20 list) once from Shopify. Read only. */
    public static function shopMetafields(): void
    {
        $c = new ShopifyClient();
        if (!$c->isConfigured()) {
            return;
        }
        $d = $c->graphql('{ shop { total: metafield(namespace: "custom", key: "total_units_sold") { value } top: metafield(namespace: "custom", key: "top20_handles") { value } } }');
        foreach (['total' => 'total_units_sold', 'top' => 'top20_handles'] as $k => $name) {
            $v = $d['shop'][$k]['value'] ?? null;
            if (is_string($v) && $v !== '') {
                Database::execute(
                    'INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)',
                    ['shop.metafield.custom.' . $name, $v]
                );
            }
        }
        \App\Core\Cache::flush('data');
    }

    /**
     * Called when a /pages/... address is not found: on a fresh server the pages table is still empty, so copy the pages
     * from Shopify once (and try again at most every 10 minutes). Returns true when something was added.
     */
    public static function ensurePages(): bool
    {
        try {
            if ((int) Database::value('SELECT COUNT(*) FROM pages') > 0) {
                return false;
            }
            $mark = BASE_PATH . '/storage/cache/pages-import.try';
            if (is_file($mark) && time() - (int) filemtime($mark) < 600) {
                return false;
            }
            @touch($mark);
            return self::pages() > 0;
        } catch (\Throwable $e) {
            app_log('content.ensurePages: ' . $e->getMessage());
            return false;
        }
    }

    /** Pages that are missing here are copied from Shopify (read only). Returns how many were added. */
    private static function pages(): int
    {
        $c = new ShopifyClient();
        if (!$c->isConfigured()) {
            return 0;
        }
        $added = 0;
        $after = null;
        for ($i = 0; $i < 10; $i++) {
            $d = $c->graphql(
                'query($after:String){ pages(first:50, after:$after){ nodes{ handle title body templateSuffix isPublished createdAt } pageInfo{ hasNextPage endCursor } } }',
                ['after' => $after]
            );
            foreach ($d['pages']['nodes'] ?? [] as $p) {
                $h = (string) ($p['handle'] ?? '');
                if ($h === '' || Database::value('SELECT COUNT(*) FROM pages WHERE handle = ?', [$h])) {
                    continue;
                }
                Database::insert('pages', [
                    'handle'       => $h,
                    'title'        => (string) ($p['title'] ?? $h),
                    'body_html'    => (string) ($p['body'] ?? ''),
                    'template'     => (string) ($p['templateSuffix'] ?? ''),
                    'is_published' => !empty($p['isPublished']) ? 1 : 0,
                ]);
                $added++;
            }
            if (empty($d['pages']['pageInfo']['hasNextPage'])) {
                break;
            }
            $after = $d['pages']['pageInfo']['endCursor'] ?? null;
        }
        return $added;
    }
}