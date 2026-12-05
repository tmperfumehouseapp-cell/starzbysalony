# TM Admin: deep study (what I read, how it works, what to change for Starz)

Source: `admin-app/` (exact copy of TM `site/`). I READ the code (shell.js, api.js, Dispatcher, Auth, Access,
Database, bootstrap, Orders settings, schema, Offers, product field defs, all page names). I did NOT run it yet
and did NOT read every one of the ~21,700 lines of backend/app/Services. Points marked (not verified) are guesses.

## 1. How one admin page works (front-end)
- Every page is a static `.html` file. Body: `<body class="adm pending" data-nav="orders.all">` + `<main class="adm-main">`,
  then `assets/api.js` and `assets/shell.js`. No build step, no framework.
- `api.js` (`window.api`): `get/post/upload`. Calls `/backend/api.php?a=area.action`. Adds the CSRF header on POST,
  retries once after a 419, times out (GET 25 s, POST 45 s, upload 300 s), sends to login.html on 401.
  `api.asset('/uploads/..')` fixes picture paths. Endpoint can be overridden with `window.TM_API`.
  Hard-coded TM leftover: `DEV_BACKEND = https://shopifyclone.fourpirates.space/...` (only for VS Code Live Server).
- `shell.js` builds the top bar (logo, "Go to..." Ctrl+K, View store, dark mode, user, Log out), the side menu,
  the phone bottom bar, install-as-app, offline banner, keyboard shortcuts (Ctrl+S saves), clickable table rows.
  The menu is ONE array `MENU` at the top of shell.js: `{key,label,href,need,children,group}`. `need` = permission
  (`orders.view`, `a|b` = either, `owner`). The page marks itself with `data-nav`; shell hides pages the person may not use.
  Flow on load: `api.me()` -> if no user -> login.html?next=...; else build menu, fire `tm:ready` (pages start loading data then).
  Opened from a file (file://) it shows a demo without login.
- `admin.css`: all colours/sizes are CSS variables (`--brand #FF6B1A`, `--brand-2`, `--brand-soft`, `--brand-btn #0E0E10`,
  `--bg`, `--text`, `--text-2`, radii, shadow, dark theme via `html[data-theme=dark]`). => Re-theming Starz = change these variables.
- Page-specific CSS/JS next to it: orders.css, seo.css, variants-editor.js, product-csv.js, etc.

## 2. Admin pages (menu)
Home (dashboard) | Orders (all, create, drafts, abandoned checkouts, RTO re-ship, phone alerts) | Products (all, collections, import from Shopify) |
Customers (segments) | Reviews | Offers & bundles (bundle deals, offer pages) | Analytics | Marketing (SEO Center, Meta Pixel, Google Analytics) |
Online Store (themes, store page, menu circles, favicon, hero bottles, search and filters, cart drawer, offer login lock, popup timing, facts and numbers, speed) |
Perfume training | Settings (payments and checkout, order numbers and staff, GST, invoices, Shiprocket, WhatsApp message, customer login OTP,
Judge.me reviews, Team and access, Devices, Activity log, Apps and integrations, API keys, Custom data).

## 3. Back-end request pipeline (`backend/app/Api/Dispatcher.php`)
1. `?a=area.action` must match `^[a-z_]+\.[a-z_]+$` and exist in the `ROUTES` table: `[Class, method, GET|POST, needLogin, needOwner]`.
2. Wrong verb -> 405. Same-origin check (`sameOriginOnly`). `Auth::start()` (PHP session).
3. POST needs a valid `X-CSRF-Token` (419 otherwise). Login needed -> 401.
4. Owner-only actions: allowed for others only if `Access::grantable` (the owner can give a section to a person).
5. `Access::enforce(action, input)` checks the person's permission for this action (`NEED` table; unlisted = owner only).
6. GET requests release the session lock early (speed). POST writes an Activity log row (who, what, before/after).
7. Runs `(new Class)->method($input)`, returns `{ok:true,data}` or `{ok:false,error}` (500 hides details unless `app.debug`).
8. After a saving POST (not auth/team/devices/activity) it flushes the page cache and purges Varnish, so the shop shows changes.
To add a feature: write a method in `app/Api/XApi.php`, add ONE line to `ROUTES`, add its permission to `Access::NEED`.

## 4. Login, sessions, roles
- `Core/Auth.php`: session cookie `tm_sess` (HttpOnly, Secure on https, SameSite Lax), 12 h idle limit, files in `backend/storage/sessions`.
- Login: wrong passwords counted in DB table `admin_login_fails`: 8 per 15 min per IP, 10 per hour per email; always runs a hash check (no timing leak).
  A new password ends all older logins. Account can be switched off (`active=0`).
- Trusted devices (`Services/AdminDevices.php`): a new phone/laptop waits for the owner's approval (Settings > Devices), optional team code.
- Roles (`Access::PRESETS`): owner (everything), Full access, Salesperson (orders), Content team (products), SEO team, Custom (tick boxes).
  Areas: orders, products, collections, seo, dashboard, analytics, customers, feedback, discounts, store, marketing, import, settings.
- First user: `setup.html` / `auth.setup` (needs the one-time key `app.health_key` from config) creates the owner.
- API keys (`Services/ApiKeys.php`, `Api/OpenApi.php`): `Authorization: Bearer tmph_...` with scopes, used by HRMS/other software.

## 5. Database and settings
- MySQL/MariaDB via PDO (`Core/Database.php`: all/one/value/execute/insert/transaction, identifier checks). Config in `backend/config/config.php`.
- 31 tables in `schema.sql` (+ some created on first use by services): products, product_options/values/images/variants/tags/metafields,
  metaobjects, product_relations, collections, collection_products, menus, menu_items, pages, theme_sections, site_settings, media_files, bundles,
  customers, customer_addresses, carts, cart_items, discounts, orders, order_items, order_payments, order_events, reviews, redirects, admin_users, import_jobs.
- `site_settings` (key/value) holds almost every setting (order prefix, payment gateway choice, Shiprocket, WhatsApp text, offers, pixel ids, hero images...).
  Read/write with `Services/Orders::get/set`. => a separate DB per brand gives separate integrations automatically.
- Files: `uploads/` (product photos, brand logo, hero photos) and `cdn/` (resized pictures made by PHP). Not in git.

## 6. Shop side (for context)
`index.php` -> `backend/store.php` -> `Store/Storefront.php` + a Liquid-like theme (`app/Liquid`, `ThemeStore`, `theme_sections`) and PHP patches (`app/Theme/*`).
Static shop pages/CSS/JS in `store/`. Admin "Online Store" pages edit what this renders. Starz will have its own static storefront
(www.starzbysalony.com) that reads products later from the Starz admin API, so most of this shop code is not needed for Starz.

## 7. What is TM / perfume specific (decide: keep, change, or hide for jewellery)
Brand text and logo (change via brand config):
- `admin/assets/shell.js` (logo tile TM/PH, "TM Admin", theme-color #FF7A2F, "Install TM Admin app"), `admin/manifest.json`, `admin/index.html` title,
  page `<title>`s ("... - TM Admin" on every page), `admin/online-store/favicon.html` texts, apple icons in `admin/assets/app/`.
- Texts with tmperfumehouse.com / TM Perfume House / WhatsApp number 9197123...: `online-store/controls.html`, `orders/abandoned.html`,
  `settings/whatsapp.html`, `settings/customer-login.html`, `settings/reviews.html` (Shopify store address), `assets/seo.js`, `assets/seo-google.js`,
  `assets/product-csv.js`, `products/edit.html`, `settings/notifications.html`; backend: StaffView, ImageStore (user agent), PhonePe, PhotoText, Sms, Invoice, Easebuzz,
  MenuCircles, StoreFacts, StorePage, Redirects, ShopifyLinks. Config sample has `app.url = https://shopifyclone.fourpirates.space`.
- Order number prefix defaults to `TM` (setting `orders.prefix`).
Perfume business logic (probably NOT wanted for jewellery, or needs rework):
- Offers and Bundles are built on bottle sizes (20/50/100 ml, "6 x 20ml for Rs 1799"): `Services/Offers.php`, `Bundles.php`, `OfferPages.php`, `CartDrawer.php`, orders `change_size`, `OpenApi` `sizes[]`.
- Perfume product fields (notes, longevity, projection, season, inspired-by, "profile" in the API): `ProductFieldDefs`, `NoteLibrary`, `CustomData`.
- "Perfume training" page, Hero bottles, Ice hero / Christmas / Black Friday banners (`store/css|js`, `Theme/IceHero.php`), Judge.me reviews, 10 ml tools, Shopify importer (only needed if Starz comes from Shopify).
Generic and reusable as is: login/roles/devices/activity log, products (variants, images, collections, CSV), orders (create, status, invoice, GST, Shiprocket, payments),
customers, reviews, analytics, SEO Center, Pixel/GA, API keys, custom data, menu/theme editors.

## 8. Plan for Starz (after the user agrees)
1. Brand config: `config.php` block `brand` (name, short name, logo tile letters or image, colours, domain, support WhatsApp, order prefix) +
   `brand.get` API; shell.js and CSS read it. Defaults = TM, so TM-compatible.
2. Replace the TM leftovers above with the brand values; make every `<title>` use the brand name.
3. Hide perfume-only menu items by config (`features` flags), so Starz sees only what jewellery needs.
4. New-brand script + docs; separate DB, config, uploads. Deploy for admin.starzbysalony.com outside the www web root.
5. Switcher link (off by default). In TM later: only a small link to the other brand's admin (the user said TM admin must otherwise stay unchanged).

## 9. Risks I see
- `admin-app/` must never be served by www.starzbysalony.com (the VPS pulls the whole repo there every minute).
- Some services create tables on first use; a new brand DB needs `schema.sql` plus those auto-creates (they run themselves).
- TM-specific business rules (sizes, offers) sit deep in services; removing them is riskier than hiding them.
- Public repo: no `config.php`, keys or customer data may ever be committed (.gitignore is in place).
