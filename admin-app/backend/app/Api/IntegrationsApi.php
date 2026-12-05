<?php
/** Settings > Integrations: one list of every outside service the store is connected to, with its state. */

declare(strict_types=1);

namespace App\Api;

final class IntegrationsApi
{
    public function list(array $in): array
    {
        $sr = \App\Services\Shiprocket::connected();
        $srSet = \App\Services\Shiprocket::settings();
        $pixel = false;
        try {
            $pixel = \App\Services\Pixel::active();
        } catch (\Throwable) {
        }
        $ga = false;
        try {
            $ga = \App\Services\GoogleAnalytics::active();
        } catch (\Throwable) {
        }
        $keys = 0;
        try {
            \App\Services\ApiKeys::ensure();
            $keys = (int) \App\Core\Database::value("SELECT COUNT(*) FROM api_keys WHERE status = 'active'");
        } catch (\Throwable) {
        }
        $shop = (string) config('shopify.shop', '') !== '';
        $pay = false;
        try {
            $g = \App\Services\Gateways::active();
            $pay = $g !== null && !\App\Services\Gateways::isTest();
        } catch (\Throwable) {
        }
        return ['items' => [
            ['key' => 'shiprocket', 'name' => 'Shiprocket', 'about' => 'Send orders to Shiprocket, assign couriers, print labels, request pickups, and get tracking back automatically.',
             'on' => $sr, 'state' => $sr ? ($srSet['auto'] ? 'Connected · auto-send on' : 'Connected · auto-send off') : 'Not connected', 'href' => 'settings/shiprocket.html'],
            ['key' => 'login', 'name' => 'Customer login (OTP)', 'about' => 'Customers log in with their mobile number and an OTP by SMS, and see their orders and tracking.',
             'on' => \App\Services\CustomerAuth::enabled(), 'state' => \App\Services\CustomerAuth::enabled() ? 'On · ' . (\App\Services\Sms::PROVIDERS[\App\Services\Sms::provider()]['label'] ?? 'test') : 'Off', 'href' => 'settings/customer-login.html'],
            ['key' => 'payments', 'name' => 'Payment gateways', 'about' => 'PhonePe, Easebuzz and other gateways used by the checkout and payment links.',
             'on' => $pay, 'state' => $pay ? 'Connected' : 'Not set up', 'href' => 'orders/checkout-settings.html'],
            ['key' => 'pixel', 'name' => 'Meta Pixel', 'about' => 'Facebook / Instagram ads tracking and the product catalog.',
             'on' => $pixel, 'state' => $pixel ? 'Connected' : 'Not set up', 'href' => 'online-store/pixel.html'],
            ['key' => 'ga', 'name' => 'Google Analytics', 'about' => 'Visitors, speed, best products, searches, WhatsApp taps and errors in Google Analytics 4.',
             'on' => $ga, 'state' => $ga ? 'Connected' : 'Not set up', 'href' => 'online-store/google-analytics.html'],
            ['key' => 'shopify', 'name' => 'Shopify import', 'about' => 'Copy products, collections and metafields from your Shopify store.',
             'on' => $shop, 'state' => $shop ? 'Connected' : 'Not set up', 'href' => 'import/index.html'],
            ['key' => 'api', 'name' => 'API keys', 'about' => 'Let other companies (ERP, accounting, marketing tools) read or update your store.',
             'on' => $keys > 0, 'state' => $keys ? $keys . ' active key' . ($keys > 1 ? 's' : '') : 'No keys yet', 'href' => 'settings/api-keys.html'],
        ]];
    }
}
