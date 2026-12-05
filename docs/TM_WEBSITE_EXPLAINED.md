# TM Perfume House website: how it works (copy in `admin-app/`)

`admin-app/` is an exact copy of the TM Perfume House website code (`site/` of the tmperfumehouse repo),
copied as it is. Nothing is changed yet. It is the starting point for the Starz admin panel.
It is NOT served by www.starzbysalony.com. The Starz storefront files stay in the repo root.

## What it is
One PHP 8 website with no framework (own code, no libraries in the admin or the shop pages) that has two parts:
1. the **shop** (what customers see) and
2. the **admin panel** (what the owner and team use), plus a small **public API**.

## Folders
| Folder | What is in it |
|---|---|
| `index.php` | Entry of the shop: every address that is not a real file lands here (`backend/store.php`). |
| `admin/` | The admin panel. Plain HTML + CSS + JS pages (no build step). Each page talks to `backend/api.php`. `admin/assets/shell.js` builds the top bar and side menu and checks the login. |
| `backend/api.php` | The admin API (JSON). Called as `api.php?a=area.action`. |
| `backend/app/Api/` | One class per admin area (orders, products, offers, settings...). `Dispatcher.php` is the list of every allowed action and its rules (GET/POST, login needed, owner only). |
| `backend/app/Core/` | Login and session (`Auth.php`), who may do what (`Access.php`), database (`Database.php`), cache, router, secrets, rate limit. |
| `backend/app/Services/` | The business logic: orders, payments (Cashfree, Easebuzz, PhonePe), Shiprocket, Meta Pixel / CAPI, Google Analytics, WhatsApp, SMS/OTP, reviews, offers, invoices, GST, favicon, API keys... |
| `backend/app/Store/`, `Liquid/`, `Theme/`, `Views/` | The shop: a small Shopify-style (Liquid) theme engine plus PHP patches for banners and offers. |
| `store/` | Shop pages, CSS, JS and images (`store/css`, `store/js`, `store/img`). |
| `backend/database/schema.sql` | All database tables (products, variants, orders, customers, discounts, reviews, menus, site settings...). |
| `backend/config/config.sample.php` | Template of the server config (database login, site name and address). The real `config.php` is made on the server and is never committed. |
| `public/` | Static files (fonts and similar). |

## Admin panel: what is in it
Home dashboard, Orders (create, shipping, abandoned carts), Products and Collections, Customers and segments,
Reviews and feedback, Offers and bundles, Analytics, SEO Center, Marketing (Meta Pixel, Google Analytics),
Online Store (themes, store page, menu circles, favicon, search and filters, cart drawer, popups, speed),
Import from Shopify, Settings (payments, Shiprocket, WhatsApp, push, taxes, invoices, customer login,
API keys, devices, activity log), Team and access (roles).

## Login and security
- Email + password, PHP session (12 hours), CSRF token on every POST, login rate limit, optional trusted devices.
- Roles and permissions (`Access.php`): owner, admin, salesperson, content, SEO and custom.
- API keys with scopes (Settings > API keys) for other software: `Authorization: Bearer tmph_...`.

## Database and settings
- MySQL / MariaDB (InnoDB, utf8mb4), PDO with bound parameters only.
- Database login is in `backend/config/config.php` (server only, never in git).
- Most settings (payment keys, Shiprocket, WhatsApp, offers, theme choices) are saved in the table `site_settings`.
  So every brand with its own database has its own integrations.

## Uploads
Product photos and other files go to `uploads/` on the server (not in git).

## Public API (`/api/v1`)
Read and update products and prices (`read_products`, `write_products`), collections, orders and shipping status,
customers. It sends no CORS headers: keys are for servers, never for a browser page.

## What is TM-specific (to change for Starz)
Brand name and colours (orange `#FF6B1A` on black), the TM PH logo, Christmas / Black Friday banners (`store/css/*christmas*`,
`bf-*`, `ice-*`), perfume fields in the product page, texts and the WhatsApp number. These become config
(brand block) in the next steps.

## How TM is deployed (for reference)
Merge into `main` -> GitHub Actions checks PHP syntax -> backup on the server -> `rsync` of `site/` to the VPS ->
cache cleared. Never overwritten on the server: `config.php`, `backend/storage/`, `uploads/`, `cdn/`.
