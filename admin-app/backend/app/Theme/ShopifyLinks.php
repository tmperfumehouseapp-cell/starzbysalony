<?php
/**
 * ShopifyLinks: old Shopify-only addresses keep working after the domain moved from Shopify to this website.
 *
 * Links that customers already have (WhatsApp, e-mails, SMS) point at tmperfumehouse.com but only Shopify can answer them:
 * Shopify checkouts, cart links made by staff, order-status pages, draft-order invoices. They are sent on to the Shopify
 * store's own address (config shopify.shop, else tmfragrance.myshopify.com), the same path and query, so the customer
 * still lands on the right Shopify page. Everything else is answered by this website as usual.
 */

declare(strict_types=1);

namespace App\Theme;

final class ShopifyLinks
{
    /** The Shopify store's own address, used when config shopify.shop is empty. */
    public const STORE = 'tmfragrance.myshopify.com';

    private const PATTERNS = [
        '#^/checkouts?/#',                     // /checkouts/cn/... (Shopify checkout)
        '#^/\d+/checkouts/#',                  // /<shop id>/checkouts/<token>
        '#^/\d+/orders/#',                     // order status page from the e-mail / SMS
        '#^/\d+/invoices/#',                   // draft-order invoice ("complete your purchase")
        '#^/cart/c/#',                         // saved cart link
        '#^/cart/\d+:\d+#',                    // cart permalink /cart/<variant>:<qty>,... (Shopify variant numbers)
        '#^/account/(orders|invoices)/#',      // classic customer account order pages
        '#^/_t/#',                             // Shopify e-mail / app click-tracking links (/_t/c/v3/...): only Shopify knows where they go
    ];

    /** Sends the visitor to the Shopify store when the address is a Shopify-only one. Returns false otherwise. */
    public static function handle(string $method, string $path, string $uri): bool
    {
        if (!in_array($method, ['GET', 'HEAD'], true) || $path === '/checkout' || str_starts_with($path, '/checkout/')) {
            return false;                     // "/checkout" (without s) is this website's own checkout
        }
        $hit = false;
        foreach (self::PATTERNS as $re) {
            if (preg_match($re, $path)) {
                $hit = true;
                break;
            }
        }
        $shop = strtolower(trim((string) config('shopify.shop', ''))) ?: self::STORE;
        if (!$hit || !preg_match('/^[a-z0-9][a-z0-9\-]*\.myshopify\.com$/', $shop)) {
            return false;
        }
        $to = 'https://' . $shop . (str_starts_with($uri, '/') ? $uri : '/' . $uri);
        header('Cache-Control: no-store');
        header('Location: ' . $to, true, 302);
        exit;
    }
}
