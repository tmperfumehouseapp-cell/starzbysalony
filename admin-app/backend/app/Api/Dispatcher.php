<?php
/**
 * Dispatcher: reads ?a=area.action, checks the rules for that action, runs it, prints JSON.
 *
 * Rules per action (in ROUTES below):
 *   verb   GET or POST only
 *   login  must be logged in
 *   owner  must be the owner
 *   csrf   POST must carry the X-CSRF-Token header (value comes from auth.me)
 *
 * To add a new API action: write a method in a class under app/Api and add ONE line to ROUTES.
 */

declare(strict_types=1);

namespace App\Api;

use App\Core\Auth;

final class Dispatcher
{
    /** POST actions that only read (they send a draft to look at): they do not clear the website's saved pages. */
    private const READ_ONLY_POSTS = ['seo.task_save', 'cartbuilder.sample', 'orders.preview', 'orders.checkout_preview', 'bundles.simulate', 'segments.save', 'segments.delete', 'segments.shopify_start', 'segments.shopify_step'];

    /** action => [class, method, verb, needLogin, needOwner] */
    private const ROUTES = [
        'auth.me'           => [AuthApi::class,      'me',          'GET',  false, false],
        'auth.login'        => [AuthApi::class,      'login',       'POST', false, false],
        'auth.logout'       => [AuthApi::class,      'logout',      'POST', false, false],
        'auth.setup_check'  => [AuthApi::class,      'setupCheck',  'GET',  false, false],
        'auth.setup'        => [AuthApi::class,      'setup',       'POST', false, false],
        'auth.device_wait'  => [AuthApi::class,      'deviceWait',  'POST', false, false],
        'auth.device_code'  => [AuthApi::class,      'deviceCode',  'POST', false, false],
        'devices.list'      => [DevicesApi::class,   'list',        'GET',  true,  true],
        'devices.approve'   => [DevicesApi::class,   'approve',     'POST', true,  true],
        'devices.block'     => [DevicesApi::class,   'block',       'POST', true,  true],
        'devices.remove'    => [DevicesApi::class,   'remove',      'POST', true,  true],
        'devices.codes'     => [DevicesApi::class,   'codes',       'POST', true,  true],
        'dashboard.stats'   => [DashboardApi::class, 'stats',       'GET',  true,  false],
        'dashboard.search'  => [DashboardApi::class, 'search',      'GET',  true,  false],
        'training.cards'    => [TrainingApi::class,  'cards',       'GET',  true,  false],
        'training.score'    => [TrainingApi::class,  'score',       'POST', true,  false],
        'products.list'     => [ProductsApi::class,  'list',        'GET',  true,  false],
        'products.get'      => [ProductsApi::class,  'get',         'GET',  true,  false],
        'products.save'     => [ProductsApi::class,  'save',        'POST', true,  false],
        'products.duplicate' => [ProductsApi::class, 'duplicate',   'POST', true,  false],
        'products.create'   => [ProductsApi::class,  'create',      'POST', true,  false],
        'products.delete'   => [ProductsApi::class,  'delete',      'POST', true,  true],         // owner only (26 Nov)
        'products.media_upload' => [ProductsApi::class, 'mediaUpload', 'POST', true,  false],
        'products.export'   => [ProductsApi::class,  'export',      'GET',  true,  false],
        'products.import'   => [ProductsApi::class,  'import',      'POST', true,  false],
        'collections.list'  => [CollectionsApi::class, 'list',      'GET',  true,  false],
        'collections.get'   => [CollectionsApi::class, 'get',       'GET',  true,  false],
        'collections.save_products' => [CollectionsApi::class, 'saveProducts', 'POST', true, false],
        'collections.create' => [CollectionsApi::class, 'create',   'POST', true,  false],
        'collections.delete' => [CollectionsApi::class, 'delete',   'POST', true,  true],         // owner only (26 Nov)
        'menu.get'          => [MenuApi::class,      'get',         'GET',  true,  true],
        'menu.save'         => [MenuApi::class,      'save',        'POST', true,  true],
        'menu.upload'       => [MenuApi::class,      'upload',      'POST', true,  true],
        'themes.list'          => [ThemesApi::class, 'list',         'GET',  true,  true],
        'themes.shopify_list'  => [ThemesApi::class, 'shopifyList',  'GET',  true,  true],
        'themes.import_start'  => [ThemesApi::class, 'importStart',  'POST', true,  true],
        'themes.import_step'   => [ThemesApi::class, 'importStep',   'POST', true,  true],
        'themes.publish'       => [ThemesApi::class, 'publish',      'POST', true,  true],
        'themes.duplicate'     => [ThemesApi::class, 'duplicate',    'POST', true,  true],
        'themes.rename'        => [ThemesApi::class, 'rename',       'POST', true,  true],
        'themes.delete'        => [ThemesApi::class, 'delete',       'POST', true,  true],
        'themefiles.tree'      => [ThemeFilesApi::class, 'tree',     'GET',  true,  true],
        'themefiles.get'       => [ThemeFilesApi::class, 'get',      'GET',  true,  true],
        'themefiles.save'      => [ThemeFilesApi::class, 'save',     'POST', true,  true],
        'themefiles.create'    => [ThemeFilesApi::class, 'create',   'POST', true,  true],
        'themefiles.delete'    => [ThemeFilesApi::class, 'delete',   'POST', true,  true],
        'themefiles.restore'   => [ThemeFilesApi::class, 'restore',  'POST', true,  true],
        'themefiles.pull'      => [ThemeFilesApi::class, 'pull',     'POST', true,  true],
        'facts.list'           => [FactsApi::class,  'list',         'GET',  true,  true],
        'facts.save'           => [FactsApi::class,  'save',         'POST', true,  true],
        'facts.wa_save'        => [FactsApi::class,  'waSave',       'POST', true,  true],
        'facts.social_get'     => [FactsApi::class,  'socialGet',    'GET',  true,  true],
        'facts.social_save'    => [FactsApi::class,  'socialSave',   'POST', true,  true],
        'filters.list'         => [FiltersApi::class, 'list',        'GET',  true,  true],
        'filters.get'          => [FiltersApi::class, 'get',         'GET',  true,  true],
        'filters.sources'      => [FiltersApi::class, 'sources',     'GET',  true,  true],
        'filters.save'         => [FiltersApi::class, 'save',        'POST', true,  true],
        'filters.reorder'      => [FiltersApi::class, 'reorder',     'POST', true,  true],
        'filters.toggle'       => [FiltersApi::class, 'toggle',      'POST', true,  true],
        'filters.delete'       => [FiltersApi::class, 'delete',      'POST', true,  true],
        'filters.reindex'      => [FiltersApi::class, 'reindex',     'POST', true,  true],
        'cartbuilder.get'      => [CartBuilderApi::class, 'get',      'GET',  true,  true],
        'cartbuilder.save'     => [CartBuilderApi::class, 'save',     'POST', true,  true],
        'cartbuilder.reset'    => [CartBuilderApi::class, 'reset',    'POST', true,  true],
        'cartbuilder.sample'   => [CartBuilderApi::class, 'sample',   'POST', true,  true],
        'cartbuilder.products' => [CartBuilderApi::class, 'products', 'GET',  true,  true],
        'cartbuilder.names'    => [CartBuilderApi::class, 'productNames', 'GET', true, true],
        'cartbuilder.discounts' => [CartBuilderApi::class, 'discounts', 'GET', true, true],
        'orders.meta'          => [OrdersApi::class, 'meta',         'GET',  true,  false],
        'orders.products'      => [OrdersApi::class, 'products',     'GET',  true,  false],
        'orders.customer'      => [OrdersApi::class, 'customer',     'GET',  true,  false],
        'orders.preview'       => [OrdersApi::class, 'preview',      'POST', true,  false],
        'orders.save'          => [OrdersApi::class, 'save',         'POST', true,  false],
        'orders.checkout_preview' => [OrdersApi::class, 'checkoutPreview', 'POST', true, false],
        'orders.checkout_link'    => [OrdersApi::class, 'checkoutLink',    'POST', true, false],
        'orders.list'          => [OrdersApi::class, 'list',         'GET',  true,  false],
        'orders.abandoned'     => [AbandonedApi::class, 'list',      'GET',  true,  false],
        'abandoned.wa_get'     => [AbandonedApi::class, 'waGet',     'GET',  true,  true],
        'abandoned.wa_save'    => [AbandonedApi::class, 'waSave',    'POST', true,  true],
        'abandoned.wa_test'    => [AbandonedApi::class, 'waTest',    'POST', true,  true],
        'segments.list'        => [SegmentsApi::class, 'list',       'GET',  true,  true],
        'segments.preview'     => [SegmentsApi::class, 'preview',    'GET',  true,  true],
        'segments.export'      => [SegmentsApi::class, 'export',     'GET',  true,  true],
        'segments.products'    => [SegmentsApi::class, 'products',   'GET',  true,  true],
        'segments.names'       => [SegmentsApi::class, 'names',      'GET',  true,  true],
        'segments.save'        => [SegmentsApi::class, 'save',       'POST', true,  true],
        'segments.delete'      => [SegmentsApi::class, 'delete',     'POST', true,  true],
        'segments.shopify_status' => [SegmentsApi::class, 'shopifyStatus', 'GET',  true, true],
        'segments.shopify_start'  => [SegmentsApi::class, 'shopifyStart',  'POST', true, true],
        'segments.shopify_step'   => [SegmentsApi::class, 'shopifyStep',   'POST', true, true],
        'orders.export'        => [OrdersApi::class, 'export',       'GET',  true,  false],
        'orders.ids'           => [OrdersApi::class, 'ids',          'GET',  true,  false],
        'orders.diagnose'      => [OrdersApi::class, 'diagnose',     'GET',  true,  false],
        'orders.get'           => [OrdersApi::class, 'get',          'GET',  true,  false],
        'orders.rto'           => [OrdersApi::class, 'rto',          'GET',  true,  false],
        'orders.rto_report'    => [OrdersApi::class, 'rtoReport',    'GET',  true,  false],
        'orders.delete_draft'  => [OrdersApi::class, 'deleteDraft',  'POST', true,  false],
        'orders.status'        => [OrdersApi::class, 'status',       'POST', true,  false],
        'orders.change_size'   => [OrdersApi::class, 'changeSize',   'POST', true,  false],
        'orders.delete'        => [OrdersApi::class, 'delete',       'POST', true,  false],
        'orders.link'          => [OrdersApi::class, 'link',         'GET',  true,  false],
        'orders.link_cancel'   => [OrdersApi::class, 'linkCancel',   'POST', true,  false],
        'orders.link_extend'   => [OrdersApi::class, 'linkExtend',   'POST', true,  false],
        'orders.link_sent'     => [OrdersApi::class, 'linkSent',     'POST', true,  false],
        'orders.settings'      => [OrdersApi::class, 'settings',     'GET',  true,  true],
        'orders.settings_save' => [OrdersApi::class, 'settingsSave', 'POST', true,  true],
        'bundles.list'         => [BundlesApi::class, 'list',         'GET',  true,  true],
        'bundles.names'        => [BundlesApi::class, 'productNames', 'GET',  true,  true],
        'bundles.save'         => [BundlesApi::class, 'save',         'POST', true,  true],
        'bundles.toggle'       => [BundlesApi::class, 'toggle',       'POST', true,  true],
        'bundles.delete'       => [BundlesApi::class, 'delete',       'POST', true,  true],
        'bundles.settings_save' => [BundlesApi::class, 'settingsSave', 'POST', true,  true],
        'bundles.simulate'     => [BundlesApi::class, 'simulate',     'POST', true,  true],
        'checkout.get'         => [CheckoutApi::class, 'get',         'GET',  true,  true],
        'checkout.save'        => [CheckoutApi::class, 'save',        'POST', true,  true],
        'checkout.easebuzz_test' => [CheckoutApi::class, 'easebuzzTest', 'POST', true, true],
        'checkout.phonepe_test' => [CheckoutApi::class, 'phonepeTest', 'POST', true, true],
        'checkout.cashfree_test' => [CheckoutApi::class, 'cashfreeTest', 'POST', true, true],
        'pixel.get'            => [PixelApi::class,    'get',         'GET',  true,  true],
        'pixel.save'           => [PixelApi::class,    'save',        'POST', true,  true],
        'pixel.capi_save'      => [PixelApi::class,    'capiSave',    'POST', true,  true],
        'pixel.capi_test'      => [PixelApi::class,    'capiTest',    'POST', true,  true],
        'ga.get'               => [GoogleAnalyticsApi::class, 'get',  'GET',  true,  true],
        'push.get'             => [PushApi::class, 'get',         'GET',  true,  true],
        'push.subscribe'       => [PushApi::class, 'subscribe',   'POST', true,  true],
        'push.unsubscribe'     => [PushApi::class, 'unsubscribe', 'POST', true,  true],
        'push.test'            => [PushApi::class, 'test',        'POST', true,  true],
        'push.sound_save'      => [PushApi::class, 'soundSave',   'POST', true,  true],
        'push.sound_delete'    => [PushApi::class, 'soundDelete', 'POST', true,  true],
        'ga.save'              => [GoogleAnalyticsApi::class, 'save', 'POST', true,  true],
        'reviews.jm_get'       => [ReviewsApi::class,  'jmGet',       'GET',  true,  true],
        'poptimes.get'         => [PopTimesApi::class, 'get',         'GET',  true,  true],
        'poptimes.save'        => [PopTimesApi::class, 'save',        'POST', true,  true],
        'poptimes.newlink'     => [PopTimesApi::class, 'newlink',     'POST', true,  true],
        'favicon.get'          => [FaviconApi::class,  'get',         'GET',  true,  true],
        'favicon.upload'       => [FaviconApi::class,  'upload',      'POST', true,  true],
        'favicon.style'        => [FaviconApi::class,  'style',       'POST', true,  true],
        'favicon.reset'        => [FaviconApi::class,  'reset',       'POST', true,  true],
        'iceimg.get'           => [IceImagesApi::class, 'get',        'GET',  true,  true],
        'iceimg.upload'        => [IceImagesApi::class, 'upload',     'POST', true,  true],
        'iceimg.remove'        => [IceImagesApi::class, 'remove',     'POST', true,  true],
        'storepage.get'        => [StorePageApi::class, 'get',        'GET',  true,  true],
        'storepage.save'       => [StorePageApi::class, 'save',       'POST', true,  true],
        'storepage.photo'      => [StorePageApi::class, 'photo',      'POST', true,  true],
        'storepage.video'      => [StorePageApi::class, 'video',      'POST', true,  true],
        'storepage.remove'     => [StorePageApi::class, 'remove',     'POST', true,  true],
        'storepage.hero'       => [StorePageApi::class, 'hero',       'POST', true,  true],
        'storepage.show'       => [StorePageApi::class, 'show',       'POST', true,  true],
        'storepage.rotate'     => [StorePageApi::class, 'rotate',     'POST', true,  true],
        'offerlock.get'        => [OfferLockApi::class, 'get',        'GET',  true,  true],
        'offerlock.save'       => [OfferLockApi::class, 'save',       'POST', true,  true],
        'offerlock.report'     => [OfferLockApi::class, 'report',     'GET',  true,  true],
        'offerlock.products'   => [OfferLockApi::class, 'products',   'GET',  true,  true],
        'reviews.jm_save'      => [ReviewsApi::class,  'jmSave',      'POST', true,  true],
        'reviews.jm_test'      => [ReviewsApi::class,  'jmTest',      'POST', true,  true],
        'reviews.jm_import'    => [ReviewsApi::class,  'jmImport',    'POST', true,  true],
        'feedback.list'        => [FeedbackApi::class, 'list',        'GET',  true,  true],
        'feedback.status'      => [FeedbackApi::class, 'status',      'POST', true,  true],
        'feedback.reply'       => [FeedbackApi::class, 'reply',       'POST', true,  true],
        'feedback.called'      => [FeedbackApi::class, 'called',      'POST', true,  true],
        'feedback.delete'      => [FeedbackApi::class, 'delete',      'POST', true,  true],
        'feedback.link'        => [FeedbackApi::class, 'link',        'POST', true,  true],
        'feedback.settings_save' => [FeedbackApi::class, 'settingsSave', 'POST', true, true],
        'speed.get'            => [SpeedApi::class,    'get',         'GET',  true,  true],
        'speed.save'           => [SpeedApi::class,    'save',        'POST', true,  true],
        'speed.warm'           => [SpeedApi::class,    'warm',        'POST', true,  true],
        'cards.list'           => [CardsApi::class,   'list',        'GET',  true,  true],
        'cards.options'        => [CardsApi::class,   'options',     'GET',  true,  true],
        'cards.get'            => [CardsApi::class,   'get',         'GET',  true,  true],
        'cards.products'       => [CardsApi::class,   'products',    'GET',  true,  true],
        'cards.save'           => [CardsApi::class,   'save',        'POST', true,  true],
        'cards.toggle'         => [CardsApi::class,   'toggle',      'POST', true,  true],
        'cards.duplicate'      => [CardsApi::class,   'duplicate',   'POST', true,  true],
        'cards.delete'         => [CardsApi::class,   'delete',      'POST', true,  true],
        'team.list'            => [TeamApi::class,     'list',          'GET',  true,  true],
        'team.save'            => [TeamApi::class,     'save',          'POST', true,  true],
        'team.set_active'      => [TeamApi::class,     'setActive',     'POST', true,  true],
        'team.reset_password'  => [TeamApi::class,     'resetPassword', 'POST', true,  true],
        'team.unlock'          => [TeamApi::class,     'unlock',        'POST', true,  true],
        'apikeys.list'         => [ApiKeysApi::class,  'list',          'GET',  true,  true],
        'apikeys.create'       => [ApiKeysApi::class,  'create',        'POST', true,  true],
        'apikeys.update'       => [ApiKeysApi::class,  'update',        'POST', true,  true],
        'apikeys.set_active'   => [ApiKeysApi::class,  'setActive',     'POST', true,  true],
        'apikeys.delete'       => [ApiKeysApi::class,  'delete',        'POST', true,  true],
        'apikeys.log'          => [ApiKeysApi::class,  'log',           'GET',  true,  true],
        'customerlogin.get'    => [CustomerLoginApi::class, 'get',      'GET',  true,  true],
        'customerlogin.save'   => [CustomerLoginApi::class, 'save',     'POST', true,  true],
        'customerlogin.test'   => [CustomerLoginApi::class, 'test',     'POST', true,  true],
        'invoice.get'          => [InvoiceApi::class,   'get',          'GET',  true,  false],
        'invoice.settings'     => [InvoiceApi::class,   'settings',     'GET',  true,  true],
        'invoice.save'         => [InvoiceApi::class,   'save',         'POST', true,  true],
        'taxes.get'            => [TaxesApi::class,     'get',          'GET',  true,  true],
        'taxes.save'           => [TaxesApi::class,     'save',         'POST', true,  true],
        'taxes.check'          => [TaxesApi::class,     'check',        'GET',  true,  true],
        'integrations.list'    => [IntegrationsApi::class, 'list',      'GET',  true,  true],
        'whatsapp.get'         => [WhatsAppApi::class,   'get',         'GET',  true,  true],
        'whatsapp.save'        => [WhatsAppApi::class,   'save',        'POST', true,  true],
        'whatsapp.test'        => [WhatsAppApi::class,   'test',        'POST', true,  true],
        'shiprocket.get'       => [ShiprocketApi::class, 'get',         'GET',  true,  true],
        'shiprocket.connect'   => [ShiprocketApi::class, 'connect',     'POST', true,  true],
        'shiprocket.disconnect' => [ShiprocketApi::class, 'disconnect', 'POST', true,  true],
        'shiprocket.save'      => [ShiprocketApi::class, 'save',        'POST', true,  true],
        'shiprocket.pickups'   => [ShiprocketApi::class, 'pickups',     'POST', true,  true],
        'shiprocket.sync'      => [ShiprocketApi::class, 'sync',        'POST', true,  true],
        'shiprocket.check'     => [ShiprocketApi::class, 'check',       'GET',  true,  true],
        'shiprocket.order'     => [ShiprocketApi::class, 'order',       'GET',  true,  false],
        'shiprocket.order_push'     => [ShiprocketApi::class, 'orderPush',     'POST', true, false],
        'shiprocket.bulk_push'      => [ShiprocketApi::class, 'bulkPush',      'POST', true, false],
        'shiprocket.order_couriers' => [ShiprocketApi::class, 'orderCouriers', 'GET',  true, false],
        'shiprocket.order_awb'      => [ShiprocketApi::class, 'orderAwb',      'POST', true, false],
        'shiprocket.order_pickup'   => [ShiprocketApi::class, 'orderPickup',   'POST', true, false],
        'shiprocket.order_label'    => [ShiprocketApi::class, 'orderLabel',    'POST', true, false],
        'shiprocket.order_invoice'  => [ShiprocketApi::class, 'orderInvoice',  'POST', true, false],
        'shiprocket.order_track'    => [ShiprocketApi::class, 'orderTrack',    'POST', true, false],
        'shiprocket.order_cancel'   => [ShiprocketApi::class, 'orderCancel',   'POST', true, false],
        'offerpages.list'   => [OfferPagesApi::class, 'list',      'GET',  true,  true],
        'offerpages.get'    => [OfferPagesApi::class, 'get',       'GET',  true,  true],
        'offerpages.save'   => [OfferPagesApi::class, 'save',      'POST', true,  true],
        'offerpages.delete' => [OfferPagesApi::class, 'delete',    'POST', true,  true],
        'offers.get'        => [OffersApi::class,  'get',          'GET',  true,  true],
        'offers.save'       => [OffersApi::class,  'save',         'POST', true,  true],
        'custom.overview'   => [CustomDataApi::class, 'overview',   'GET',  true,  false],
        'custom.entries'    => [CustomDataApi::class, 'entries',    'GET',  true,  false],
        'custom.entry'      => [CustomDataApi::class, 'entry',      'GET',  true,  false],
        'custom.save'       => [CustomDataApi::class, 'save',       'POST', true,  true],
        'custom.delete'     => [CustomDataApi::class, 'delete',     'POST', true,  true],
        'custom.upload'     => [CustomDataApi::class, 'upload',     'POST', true,  false],
        'custom.pick'       => [CustomDataApi::class, 'pick',       'GET',  true,  false],
        'custom.note_photo' => [CustomDataApi::class, 'notePhoto',  'POST', true,  false],
        'custom.note_counts' => [CustomDataApi::class, 'noteCounts', 'GET', true,  false],
        'custom.sync_start' => [CustomDataApi::class, 'syncStart',  'POST', true,  true],
        'import.status'     => [ImportApi::class,    'status',      'GET',  true,  true],
        'import.run'        => [ImportApi::class,    'run',         'POST', true,  true],
        'import.reset'      => [ImportApi::class,    'reset',       'POST', true,  true],
        'import.retry'      => [ImportApi::class,    'retry',       'POST', true,  true],
        'import.sync_new'   => [ImportApi::class,    'syncNew',     'POST', true,  true],
        'import.photos_collections' => [ImportApi::class, 'photosCollections', 'GET', true, true],
        'import.photos_step'        => [ImportApi::class, 'photosStep',        'POST', true, true],
        'import.photos_product'     => [ImportApi::class, 'photosProduct',     'POST', true, true],
        'activity.list'     => [ActivityApi::class,  'list',        'GET',  true,  true],
        'analytics.report'  => [AnalyticsApi::class, 'report',      'GET',  true,  true],
        'analytics.toplist' => [AnalyticsApi::class, 'top30',       'POST', true,  true],
        'seo.dashboard'     => [SeoApi::class,       'dashboard',   'GET',  true,  false],
        'seo.tasks'         => [SeoApi::class,       'tasks',       'GET',  true,  false],
        'seo.task_save'     => [SeoApi::class,       'taskSave',    'POST', true,  false],
        'seo.diagnose'      => [SeoApi::class,       'diagnose',    'GET',  true,  false],
        'seo.gsc'           => [SeoApi::class,       'gsc',         'GET',  true,  false],
        'seo.gsc_save'      => [SeoApi::class,       'gscSave',     'POST', true,  true],
        'seo.redirects'     => [SeoApi::class,       'redirects',   'GET',  true,  false],
        'seo.redirect_save' => [SeoApi::class,       'redirectSave', 'POST', true,  false],
        'seo.redirect_delete' => [SeoApi::class,     'redirectDelete', 'POST', true, false],
        'seo.redirect_auto' => [SeoApi::class,       'redirectAuto', 'POST', true,  false],
    ];

    public static function run(): never
    {
        try {
            self::cors();       // answers browser pre-checks (OPTIONS) and adds CORS headers for allowed origins

            $action = (string) ($_GET['a'] ?? '');
            $route  = preg_match('/^[a-z_]+\.[a-z_]+$/', $action) ? (self::ROUTES[$action] ?? null) : null;
            if ($route === null) {
                throw new ApiException('Unknown action.', 404);
            }
            [$class, $method, $verb, $needLogin, $needOwner] = $route;

            if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $verb) {
                throw new ApiException('Wrong request type.', 405);
            }

            self::sameOriginOnly();
            Auth::start();

            if ($verb === 'POST') {
                $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
                if (!Auth::csrfValid($sent)) {
                    throw new ApiException('Your page is out of date. Refresh and try again.', 419);
                }
            }
            if ($needLogin && !Auth::check()) {
                throw new ApiException('Please log in again.', 401);
            }
            if ($needOwner && (Auth::user()['role'] ?? '') !== 'owner' && !\App\Core\Access::grantable($action)) {      // sections the owner can give: Access decides
                throw new ApiException('Only the owner can do this.', 403);
            }

            $input = self::input();
            // speed (owner, 30 Nov 2026: admin felt slow): a reading request never changes the login, so the login file is
            // let go now. Otherwise every other request of the same browser waits in line until this one (and the jobs
            // that run after it) finished.
            if ($verb === 'GET' && !str_starts_with($action, 'auth.') && session_status() === PHP_SESSION_ACTIVE) {
                Auth::csrfToken();
                session_write_close();
            }
            // "who changed what": every save is written down (with before / after for the main things)
            $log = $verb === 'POST' && ($needLogin || str_starts_with($action, 'auth.')) && \App\Services\ActivityLog::wanted($action, $input);
            $before = $log ? \App\Services\ActivityLog::before($action, $input) : null;
            if ($log && $action === 'auth.logout') {
                \App\Services\ActivityLog::record($action, $input, null, null);      // while we still know who it is
                $log = false;
            }
            try {
                if ($needLogin) {
                    \App\Core\Access::enforce($action, $input);     // what this person is allowed to do (owner: everything)
                }
                $data = (new $class())->$method($input);
            } catch (ApiException $e) {
                if ($log && $e->status() !== 419) {
                    \App\Services\ActivityLog::record($action, $input, null, $before, $e->getMessage());
                }
                throw $e;
            }
            if ($log) {
                \App\Services\ActivityLog::record($action, $input, $data, $before);
            }
            // anything saved in the admin can change the website: forget the saved pages (ours and Varnish's)
            if ($verb === 'POST' && !str_starts_with($action, 'auth.') && !str_starts_with($action, 'team.') && !str_starts_with($action, 'devices.') && !str_starts_with($action, 'activity.') && !str_starts_with($action, 'apikeys.') && !str_starts_with($action, 'shiprocket.') && !str_starts_with($action, 'customerlogin.') && !str_starts_with($action, 'invoice.') && !in_array($action, self::READ_ONLY_POSTS, true)) {
                \App\Core\Cache::flush('pages');
                \App\Services\Varnish::purge();
            }
            self::send(200, ['ok' => true, 'data' => $data]);
        } catch (ApiException $e) {
            self::send($e->status(), ['ok' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            app_log('API ' . ($_GET['a'] ?? '?') . ': ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            $msg = config('app.debug', false) ? $e->getMessage() : 'Something went wrong. Please try again.';
            self::send(500, ['ok' => false, 'error' => $msg]);
        }
    }

    /** JSON body (or form fields) as an array. Body size is capped. */
    private static function input(): array
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, 2_000_001);
        if (strlen($raw) > 2_000_000) {
            throw new ApiException('Request too large.', 413);
        }
        if ($raw !== '' && str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'json')) {
            $j = json_decode($raw, true);
            return is_array($j) ? $j : [];
        }
        return $_POST + $_GET;
    }

    /**
     * Other websites may call this API only if their exact address is listed in config 'cors.origins'
     * (used to run the frontend from VS Code Live Server while testing). Leave the list empty on the live store.
     */
    private static function cors(): void
    {
        $origin  = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $allowed = self::allowedOrigin($origin);

        if ($allowed !== null) {
            header('Access-Control-Allow-Origin: ' . $allowed);
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, Accept');
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Max-Age: 600');
            header('Vary: Origin');
        }

        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code($allowed !== null || $origin === '' ? 204 : 403);
            exit;
        }
    }

    private static function allowedOrigin(string $origin): ?string
    {
        if ($origin === '') {
            return null;
        }
        foreach ((array) config('cors.origins', []) as $ok) {
            if (is_string($ok) && strtolower(rtrim($ok, '/')) === strtolower($origin)) {
                return $origin;
            }
        }
        return null;
    }

    /** Extra safety: a request that names another website as its origin is refused. */
    private static function sameOriginOnly(): void
    {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '' || self::allowedOrigin($origin) !== null) {
            return;
        }
        $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $port = parse_url($origin, PHP_URL_PORT);
        $o    = $host . ($port ? ':' . $port : '');
        $mine = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($o !== $mine) {
            throw new ApiException('Blocked.', 403);
        }
    }

    private static function send(int $status, array $body): never
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();             // the jobs that run after the answer (Shiprocket, WhatsApp, ...) must not hold the login file
        }
        $ms = (int) round((microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000);
        if ($ms > 1500) {
            app_log('slow admin request: ' . ($_GET['a'] ?? '?') . ' ' . $ms . ' ms');     // to find the slow screens
        }
        header('Server-Timing: app;dur=' . $ms);
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}