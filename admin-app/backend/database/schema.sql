-- =====================================================================
-- TM Perfume House - PHP store database schema (v1)
-- Target: MySQL 5.7+ / MariaDB 10.3+ (Hostinger)
-- Mirrors the Shopify data model of tmperfumehouse.com:
--   products > options > variants, images, tags, metafields, metaobjects,
--   collections (manual order), menus, pages, theme sections, customers,
--   carts, orders, reviews, discounts, redirects.
-- Import in phpMyAdmin: select your database > Import > choose this file > Go
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- PRODUCTS
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS products (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  shopify_id        BIGINT UNSIGNED NULL,                 -- numeric id from gid://shopify/Product/<id>
  handle            VARCHAR(255) NOT NULL,                -- same URL slug as Shopify: /products/<handle>
  title             VARCHAR(500) NOT NULL,
  description_html  MEDIUMTEXT NULL,                      -- body_html
  vendor            VARCHAR(255) NULL,
  product_type      VARCHAR(255) NULL,
  status            ENUM('active','draft','archived') NOT NULL DEFAULT 'active',
  seo_title         VARCHAR(500) NULL,
  seo_description   TEXT NULL,
  template_suffix   VARCHAR(100) NULL,
  price_min         DECIMAL(10,2) NOT NULL DEFAULT 0,     -- cached for fast listing/sort/filter
  price_max         DECIMAL(10,2) NOT NULL DEFAULT 0,
  compare_at_max    DECIMAL(10,2) NULL,
  featured_image    VARCHAR(500) NULL,                    -- cached local path of first image
  units_sold        INT UNSIGNED NOT NULL DEFAULT 0,      -- replaces units_sold metafield
  rating            DECIMAL(3,2) NULL,
  rating_count      INT UNSIGNED NOT NULL DEFAULT 0,
  search_text       TEXT NULL,                            -- title + tags + brand for FULLTEXT search
  published_at      DATETIME NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_handle (handle),
  UNIQUE KEY uq_products_shopify (shopify_id),
  KEY idx_products_status (status, published_at),
  KEY idx_products_type (product_type),
  KEY idx_products_vendor (vendor),
  KEY idx_products_price (price_min),
  KEY idx_products_units (units_sold),
  KEY idx_products_created (created_at),
  FULLTEXT KEY ft_products_search (title, search_text)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Option names per product: QUANTITY, Brand, "Award Winning Fragrances" ...
CREATE TABLE IF NOT EXISTS product_options (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id  BIGINT UNSIGNED NOT NULL,
  position    TINYINT UNSIGNED NOT NULL DEFAULT 1,        -- 1..3 -> option1..option3 on variants
  name        VARCHAR(255) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_option_pos (product_id, position),
  CONSTRAINT fk_options_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_option_values (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  option_id   BIGINT UNSIGNED NOT NULL,
  position    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  value       VARCHAR(255) NOT NULL,
  swatch      VARCHAR(100) NULL,
  PRIMARY KEY (id),
  KEY idx_optval_option (option_id, position),
  CONSTRAINT fk_optval_option FOREIGN KEY (option_id) REFERENCES product_options(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_images (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id    BIGINT UNSIGNED NOT NULL,
  position      SMALLINT UNSIGNED NOT NULL DEFAULT 0,     -- drag-and-drop order
  src_original  VARCHAR(1000) NULL,                       -- original cdn.shopify.com URL (kept for re-download)
  src_local     VARCHAR(500) NULL,                        -- /uploads/products/xxx.webp on your server
  alt           VARCHAR(500) NULL,
  width         INT UNSIGNED NULL,
  height        INT UNSIGNED NULL,
  media_type    ENUM('image','video') NOT NULL DEFAULT 'image',
  PRIMARY KEY (id),
  KEY idx_images_product (product_id, position),
  CONSTRAINT fk_images_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_variants (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id        BIGINT UNSIGNED NOT NULL,
  shopify_id        BIGINT UNSIGNED NULL,
  position          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  title             VARCHAR(500) NOT NULL,                -- "50 ml / Az*aro / Top-Selling..."
  option1           VARCHAR(255) NULL,                    -- QUANTITY (20 ml / 50 ml / 100 ml)
  option2           VARCHAR(255) NULL,                    -- Brand
  option3           VARCHAR(255) NULL,                    -- Award / collection label
  sku               VARCHAR(100) NULL,
  barcode           VARCHAR(100) NULL,
  price             DECIMAL(10,2) NOT NULL DEFAULT 0,
  compare_at_price  DECIMAL(10,2) NULL,
  cost              DECIMAL(10,2) NULL,
  inventory_qty     INT NOT NULL DEFAULT 0,               -- Shopify has negative stock; allowed here
  inventory_policy  ENUM('deny','continue') NOT NULL DEFAULT 'continue',
  track_inventory   TINYINT(1) NOT NULL DEFAULT 0,
  weight_grams      INT UNSIGNED NULL,
  taxable           TINYINT(1) NOT NULL DEFAULT 1,
  requires_shipping TINYINT(1) NOT NULL DEFAULT 1,
  image_id          BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_variants_shopify (shopify_id),
  KEY idx_variants_product (product_id, position),
  KEY idx_variants_sku (sku),
  KEY idx_variants_price (price),
  CONSTRAINT fk_variants_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
  CONSTRAINT fk_variants_image FOREIGN KEY (image_id) REFERENCES product_images(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_tags (
  product_id  BIGINT UNSIGNED NOT NULL,
  tag         VARCHAR(255) NOT NULL,
  PRIMARY KEY (product_id, tag),
  KEY idx_tags_tag (tag),
  CONSTRAINT fk_tags_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Metafields: custom.notes, custom.longevity, custom.projection, custom.seasons,
-- custom.scent_profile, custom.gender, custom.occasion, custom.office/wedding/date/
-- party/gym/daily_use/travel, custom.chartimg, custom.sideimg, custom.inspiredby,
-- custom.perfumename, custom.hsn_code, custom.gst, custom.perfume_note ...
CREATE TABLE IF NOT EXISTS product_metafields (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id  BIGINT UNSIGNED NOT NULL,
  namespace   VARCHAR(100) NOT NULL,
  mkey        VARCHAR(100) NOT NULL,
  type        VARCHAR(100) NOT NULL,                      -- single_line_text_field, list.single_line_text_field, number_integer, file_reference, ...
  value       MEDIUMTEXT NULL,                            -- JSON text for list.* types
  PRIMARY KEY (id),
  UNIQUE KEY uq_meta (product_id, namespace, mkey),
  KEY idx_meta_key (namespace, mkey),
  CONSTRAINT fk_meta_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Metaobjects (perfume_note, shopify scent / season references)
CREATE TABLE IF NOT EXISTS metaobjects (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  shopify_gid VARCHAR(255) NULL,
  type        VARCHAR(100) NOT NULL,
  handle      VARCHAR(255) NOT NULL,
  display     VARCHAR(500) NULL,
  fields_json MEDIUMTEXT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_metaobject (type, handle),
  UNIQUE KEY uq_metaobject_gid (shopify_gid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Related / complementary products (shopify--discovery--product_recommendation)
CREATE TABLE IF NOT EXISTS product_relations (
  product_id          BIGINT UNSIGNED NOT NULL,
  related_product_id  BIGINT UNSIGNED NOT NULL,
  relation            ENUM('related','complementary') NOT NULL DEFAULT 'related',
  position            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (product_id, related_product_id, relation),
  CONSTRAINT fk_rel_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
  CONSTRAINT fk_rel_related FOREIGN KEY (related_product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- COLLECTIONS
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS collections (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  shopify_id        BIGINT UNSIGNED NULL,
  handle            VARCHAR(255) NOT NULL,                -- /collections/<handle>
  title             VARCHAR(500) NOT NULL,
  description_html  MEDIUMTEXT NULL,
  image_original    VARCHAR(1000) NULL,
  image_local       VARCHAR(500) NULL,
  banner_image      VARCHAR(1000) NULL,                   -- custom.banner_image metafield
  metafields_json   MEDIUMTEXT NULL,                      -- all collection metafields as JSON
  collection_type   ENUM('manual','smart') NOT NULL DEFAULT 'manual',
  rules_json        TEXT NULL,                            -- smart collection rules
  sort_order        ENUM('manual','best_selling','title_asc','title_desc','price_asc','price_desc','created_desc','created_asc') NOT NULL DEFAULT 'manual',
  seo_title         VARCHAR(500) NULL,
  seo_description   TEXT NULL,
  template_suffix   VARCHAR(100) NULL,
  is_published      TINYINT(1) NOT NULL DEFAULT 1,
  products_count    INT UNSIGNED NOT NULL DEFAULT 0,      -- cached
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_collections_handle (handle),
  UNIQUE KEY uq_collections_shopify (shopify_id),
  KEY idx_collections_published (is_published)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS collection_products (
  collection_id  BIGINT UNSIGNED NOT NULL,
  product_id     BIGINT UNSIGNED NOT NULL,
  position       INT UNSIGNED NOT NULL DEFAULT 0,         -- drag-and-drop order inside collection
  PRIMARY KEY (collection_id, product_id),
  KEY idx_cp_order (collection_id, position),
  KEY idx_cp_product (product_id),
  CONSTRAINT fk_cp_collection FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE,
  CONSTRAINT fk_cp_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- NAVIGATION, PAGES, THEME BUILDER (drag-and-drop sections)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS menus (
  id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  handle  VARCHAR(100) NOT NULL,                          -- main-menu, footer, ...
  title   VARCHAR(255) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_menus_handle (handle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS menu_items (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  menu_id    INT UNSIGNED NOT NULL,
  parent_id  INT UNSIGNED NULL,
  position   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  title      VARCHAR(255) NOT NULL,
  url        VARCHAR(1000) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_menu_items (menu_id, parent_id, position),
  CONSTRAINT fk_menu_items_menu FOREIGN KEY (menu_id) REFERENCES menus(id) ON DELETE CASCADE,
  CONSTRAINT fk_menu_items_parent FOREIGN KEY (parent_id) REFERENCES menu_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pages (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  handle            VARCHAR(255) NOT NULL,                -- /pages/<handle>
  title             VARCHAR(500) NOT NULL,
  body_html         MEDIUMTEXT NULL,
  template          VARCHAR(100) NOT NULL DEFAULT 'page', -- page, contact, faq, landing ...
  seo_title         VARCHAR(500) NULL,
  seo_description   TEXT NULL,
  is_published      TINYINT(1) NOT NULL DEFAULT 1,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pages_handle (handle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Section builder: one row per section on a template (index, product, collection,
-- cart, header, footer, or any page). Sections hold blocks and settings as JSON,
-- exactly like Shopify's theme editor. position = drag-and-drop order.
CREATE TABLE IF NOT EXISTS theme_sections (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  template_key   VARCHAR(100) NOT NULL,                   -- index, product, collection, cart, page:<handle>, header, footer
  position       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  section_type   VARCHAR(100) NOT NULL,                   -- hero-slider, marquee, featured-collection, product-card-grid, ...
  settings_json  MEDIUMTEXT NULL,
  blocks_json    MEDIUMTEXT NULL,
  is_enabled     TINYINT(1) NOT NULL DEFAULT 1,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sections_template (template_key, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global theme settings (colors, fonts, logo, announcement bar, social links, pixels ...)
CREATE TABLE IF NOT EXISTS site_settings (
  skey        VARCHAR(150) NOT NULL,
  svalue      MEDIUMTEXT NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (skey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Media library (admin drag-and-drop uploads)
CREATE TABLE IF NOT EXISTS media_files (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  filename       VARCHAR(500) NOT NULL,
  path           VARCHAR(500) NOT NULL,
  shopify_gid    VARCHAR(100) NULL,                       -- gid://shopify/MediaImage/... (file_reference metafields)
  original_url   VARCHAR(1000) NULL,                      -- source cdn.shopify.com URL if migrated
  mime_type      VARCHAR(100) NULL,
  size_bytes     INT UNSIGNED NULL,
  width          INT UNSIGNED NULL,
  height         INT UNSIGNED NULL,
  alt            VARCHAR(500) NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_media_gid (shopify_gid),
  KEY idx_media_original (original_url(255)),
  KEY idx_media_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Build Your Own Box / bundle rules
CREATE TABLE IF NOT EXISTS bundles (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  handle         VARCHAR(255) NOT NULL,
  title          VARCHAR(500) NOT NULL,
  config_json    MEDIUMTEXT NULL,                         -- slots, allowed collections, tier pricing
  is_active      TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bundles_handle (handle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- CUSTOMERS
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS customers (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  shopify_id      BIGINT UNSIGNED NULL,
  email           VARCHAR(255) NULL,
  phone           VARCHAR(20) NULL,
  first_name      VARCHAR(150) NULL,
  last_name       VARCHAR(150) NULL,
  password_hash   VARCHAR(255) NULL,
  accepts_marketing TINYINT(1) NOT NULL DEFAULT 0,
  reward_points   INT NOT NULL DEFAULT 0,
  orders_count    INT UNSIGNED NOT NULL DEFAULT 0,
  total_spent     DECIMAL(12,2) NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_customers_email (email),
  UNIQUE KEY uq_customers_shopify (shopify_id),
  KEY idx_customers_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_addresses (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  customer_id  BIGINT UNSIGNED NOT NULL,
  name         VARCHAR(255) NULL,
  phone        VARCHAR(20) NULL,
  address1     VARCHAR(500) NULL,
  address2     VARCHAR(500) NULL,
  city         VARCHAR(150) NULL,
  state        VARCHAR(150) NULL,
  pincode      VARCHAR(12) NULL,
  country      VARCHAR(100) NOT NULL DEFAULT 'India',
  is_default   TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_addr_customer (customer_id),
  CONSTRAINT fk_addr_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- CART
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS carts (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  token        CHAR(40) NOT NULL,                         -- stored in cookie
  customer_id  BIGINT UNSIGNED NULL,
  note         TEXT NULL,
  discount_code VARCHAR(100) NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_carts_token (token),
  KEY idx_carts_updated (updated_at),
  CONSTRAINT fk_carts_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cart_items (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  cart_id        BIGINT UNSIGNED NOT NULL,
  variant_id     BIGINT UNSIGNED NOT NULL,
  quantity       INT UNSIGNED NOT NULL DEFAULT 1,
  properties_json TEXT NULL,                              -- custom properties, bundle selections
  bundle_key     VARCHAR(100) NULL,
  PRIMARY KEY (id),
  KEY idx_cart_items_cart (cart_id),
  CONSTRAINT fk_cart_items_cart FOREIGN KEY (cart_id) REFERENCES carts(id) ON DELETE CASCADE,
  CONSTRAINT fk_cart_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- DISCOUNTS
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS discounts (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  code             VARCHAR(100) NOT NULL,
  type             ENUM('percent','fixed','free_shipping','bxgy') NOT NULL DEFAULT 'percent',
  value            DECIMAL(10,2) NOT NULL DEFAULT 0,
  min_subtotal     DECIMAL(10,2) NULL,
  max_uses         INT UNSIGNED NULL,
  used_count       INT UNSIGNED NOT NULL DEFAULT 0,
  applies_to_json  TEXT NULL,
  starts_at        DATETIME NULL,
  ends_at          DATETIME NULL,
  is_active        TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_discounts_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- ORDERS (built for 15,000+ orders / month)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS orders (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  shopify_id         BIGINT UNSIGNED NULL,
  order_number       VARCHAR(30) NOT NULL,                -- TM12345
  customer_id        BIGINT UNSIGNED NULL,
  email              VARCHAR(255) NULL,
  phone              VARCHAR(20) NULL,
  ship_name          VARCHAR(255) NULL,
  ship_address1      VARCHAR(500) NULL,
  ship_address2      VARCHAR(500) NULL,
  ship_city          VARCHAR(150) NULL,
  ship_state         VARCHAR(150) NULL,
  ship_pincode       VARCHAR(12) NULL,
  ship_country       VARCHAR(100) NOT NULL DEFAULT 'India',
  subtotal           DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount_total     DECIMAL(12,2) NOT NULL DEFAULT 0,
  shipping_total     DECIMAL(12,2) NOT NULL DEFAULT 0,
  cod_fee            DECIMAL(12,2) NOT NULL DEFAULT 0,
  tax_total          DECIMAL(12,2) NOT NULL DEFAULT 0,
  total              DECIMAL(12,2) NOT NULL DEFAULT 0,
  currency           CHAR(3) NOT NULL DEFAULT 'INR',
  discount_code      VARCHAR(100) NULL,
  payment_method     ENUM('prepaid','cod','emi') NOT NULL DEFAULT 'prepaid',
  payment_status     ENUM('pending','paid','failed','refunded','partially_refunded') NOT NULL DEFAULT 'pending',
  fulfillment_status ENUM('unfulfilled','packed','shipped','delivered','rto','cancelled') NOT NULL DEFAULT 'unfulfilled',
  courier            VARCHAR(100) NULL,
  awb                VARCHAR(100) NULL,
  tracking_url       VARCHAR(1000) NULL,
  note               TEXT NULL,
  source             VARCHAR(100) NULL,                   -- web / whatsapp / app / store
  utm_source         VARCHAR(150) NULL,
  utm_medium         VARCHAR(150) NULL,
  utm_campaign       VARCHAR(255) NULL,
  ip_address         VARCHAR(45) NULL,
  placed_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_orders_number (order_number),
  UNIQUE KEY uq_orders_shopify (shopify_id),
  KEY idx_orders_customer (customer_id),
  KEY idx_orders_phone (phone),
  KEY idx_orders_status (payment_status, fulfillment_status),
  KEY idx_orders_placed (placed_at),
  KEY idx_orders_awb (awb),
  CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id        BIGINT UNSIGNED NOT NULL,
  product_id      BIGINT UNSIGNED NULL,
  variant_id      BIGINT UNSIGNED NULL,
  title           VARCHAR(500) NOT NULL,                  -- snapshot at order time
  variant_title   VARCHAR(500) NULL,
  sku             VARCHAR(100) NULL,
  quantity        INT UNSIGNED NOT NULL DEFAULT 1,
  price           DECIMAL(10,2) NOT NULL DEFAULT 0,
  discount        DECIMAL(10,2) NOT NULL DEFAULT 0,
  hsn_code        VARCHAR(20) NULL,
  gst_rate        DECIMAL(5,2) NULL,
  properties_json TEXT NULL,
  PRIMARY KEY (id),
  KEY idx_oi_order (order_id),
  KEY idx_oi_product (product_id),
  KEY idx_oi_variant (variant_id),
  CONSTRAINT fk_oi_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payment gateway attempts (PayU / Razorpay / Snapmint / COD confirmation)
CREATE TABLE IF NOT EXISTS order_payments (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id      BIGINT UNSIGNED NOT NULL,
  gateway       VARCHAR(50) NOT NULL,
  gateway_txn_id VARCHAR(150) NULL,
  amount        DECIMAL(12,2) NOT NULL DEFAULT 0,
  status        VARCHAR(50) NOT NULL DEFAULT 'initiated',
  raw_response  MEDIUMTEXT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_pay_order (order_id),
  KEY idx_pay_txn (gateway_txn_id),
  CONSTRAINT fk_pay_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_events (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id    BIGINT UNSIGNED NOT NULL,
  event       VARCHAR(100) NOT NULL,
  detail      TEXT NULL,
  created_by  VARCHAR(100) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_oe_order (order_id, created_at),
  CONSTRAINT fk_oe_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- REVIEWS (import Judge.me CSV here)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS reviews (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id     BIGINT UNSIGNED NOT NULL,
  author         VARCHAR(255) NOT NULL,
  email          VARCHAR(255) NULL,
  rating         TINYINT UNSIGNED NOT NULL,
  title          VARCHAR(500) NULL,
  body           TEXT NULL,
  photos_json    TEXT NULL,
  is_verified    TINYINT(1) NOT NULL DEFAULT 0,
  status         ENUM('published','pending','hidden') NOT NULL DEFAULT 'published',
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_reviews_product (product_id, status, created_at),
  CONSTRAINT fk_reviews_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- SEO: keep every old Shopify URL working
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS redirects (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  from_path  VARCHAR(500) NOT NULL,
  to_path    VARCHAR(1000) NOT NULL,
  code       SMALLINT UNSIGNED NOT NULL DEFAULT 301,
  PRIMARY KEY (id),
  UNIQUE KEY uq_redirects_from (from_path(255))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- ADMIN
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS admin_users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name          VARCHAR(150) NOT NULL,
  email         VARCHAR(255) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('owner','manager','staff') NOT NULL DEFAULT 'staff',
  last_login_at DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_admin_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Import jobs (Shopify API / CSV) so big imports can resume
CREATE TABLE IF NOT EXISTS import_jobs (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind         VARCHAR(50) NOT NULL,                      -- products_csv, shopify_api, images, reviews
  status       ENUM('queued','running','done','failed') NOT NULL DEFAULT 'queued',
  total        INT UNSIGNED NOT NULL DEFAULT 0,
  processed    INT UNSIGNED NOT NULL DEFAULT 0,
  cursor_value VARCHAR(500) NULL,
  log          MEDIUMTEXT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
