<div align="center">

# SellAIGo for WooCommerce

**Connect your WooCommerce store to the SellAIGo platform — two-way sync, server-side analytics, and fraud screening in one plugin.**

![Version](https://img.shields.io/badge/version-2.0.0-blue.svg)
![WordPress](https://img.shields.io/badge/WordPress-5.8%2B-21759b.svg)
![WooCommerce](https://img.shields.io/badge/WooCommerce-6.0%2B-96588a.svg)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4.svg)
![License](https://img.shields.io/badge/license-GPL--2.0--or--later-green.svg)

</div>

---

SellAIGo for WooCommerce links a single WooCommerce store to the SellAIGo platform. It keeps customers and catalog in sync both ways, mirrors every order for reporting, pushes server-side conversion events, and screens checkouts through the platform's fraud engine — all from one admin screen.

> **This is the store-side plugin.** The platform-side connector API lives in a companion repository (`api.sellaigo.com`, under `apps/admin-api/.../connector`; see `docs/runbooks/woocommerce-connector.md`). This README covers only what runs on your WordPress site.

## Table of contents

- [Features](#features)
- [How it works](#how-it-works)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Content shortcodes](#content-shortcodes)
- [Admin screen](#admin-screen)
- [Architecture](#architecture)
- [Platform endpoints](#platform-endpoints)
- [Extending](#extending)
- [Notes](#notes)
- [License](#license)

## Features

**Orders** — Every order, paid or incomplete, is mirrored to the platform for unified reporting. Sync is idempotent (deduplicated on the WooCommerce order id) and runs through Action Scheduler with backoff retry and a payload-hash skip, so unchanged orders never re-send. Order lines are free-text and never touch platform inventory. Optional, off-by-default status sync-back reconciles WooCommerce status from the platform (forward-only).

**Abandoned carts** — Idle carts are captured to a table and swept every 15 minutes by WP-Cron (threshold configurable), then sent to the platform with a stable fingerprint. Captured rows are garbage-collected after 30 days. The worklist can look up a shopper's BDCourier delivery history per row: the headline success ratio plus the per-courier breakdown behind it. That lookup is **billed on the platform**, so the answer is stored on the cart row and stands until an operator presses Recheck — reloads, filters and searches never discard it, and never trigger a second charge.

**Analytics** — Server-side `Purchase` and `CompleteRegistration` events fire from WooCommerce; browser `PageView`, `ViewContent`, `AddToCart`, and `InitiateCheckout` are relayed through a same-site AJAX proxy. The platform fans events out to Meta CAPI, TikTok, and GA4. Purchases are deduped by the platform on order id.

**Fraud screening** — Checkouts are screened through the platform's 4-layer engine (phone/name/address heuristics, IP-velocity auto-block, courier delivery-history gate). You choose the action — block, hold, or flag. Screening **fails open**: if the API is unreachable, checkout proceeds. Works with both Classic and Block (Store API) checkout.

**Courier history on orders** — Opt in and every new order with a phone number has its BDCourier delivery history looked up in the background, shown as a **Courier** column on WooCommerce → Orders and a breakdown box on the order screen. Off by default: each lookup is billed on the platform, so it is stored on the order and stands until an operator presses **Recheck**, a "no history" answer included. Changing an order's billing phone discards the answer rather than showing it against a different number.

**Attribution** — First-touch and last-touch data (landing page, referrer, traffic source, UTM parameters, `gclid`/`fbclid`), client browser time (hour range, weekday, month, timezone), device, and visit count are attached to each order as the `app:woocommerce/attribution` metafield on the platform.

**Customer sync** — Two-way push and pull with last-write-wins, matched by email or phone. Direction is switchable: two-way, push-only, or pull-only.

**Catalog sync** — Categories (with hierarchy), brands, and products/variants sync both ways. Products carry images, category/brand membership, and variants (simple and variable). SEO title/description sync both ways via Yoast, Rank Math, or AIOSEO. Pushes are hash-gated; pulls are loop-safe (suppression flag) with last-write-wins.

**SEO redirects + robots** — Platform-managed 301/302 redirects are applied on the storefront via `template_redirect` (exact and trailing-slash match), and robots disallow rules are appended through the `robots_txt` filter.

**Order form** (`class-sellaigo-order-form.php`) — Name, phone, address and note on the product page or through `[sellaigo_order_form]`; off by default and independent of the connection. `SellAIGo_Order_Builder` works the price out from WooCommerce's products, zones and the offers in `class-sellaigo-offers.php`, once for the figures shown and again when the order is placed, and makes the order without touching the shopper's cart. `SellAIGo_Fraud::refusal_for()` asks the same questions as the checkout. A database lock per phone number and a token per page make one order of a double tap.

**Parcels** (`class-sellaigo-parcels.php`) — Booking, cancelling, status and PDFs through `/connect`. Bulk booking runs in Action Scheduler and writes a refusal on its order. News is polled every ten minutes with a cursor.

**Confirm by SMS** (`class-sellaigo-order-confirm.php`) — A link after the order, asked for at `/connect/orders/{id}/confirmation` and read back at `/connect/confirmations`; or a code before it, sent and checked at `/connect/order-codes` unless an SMS plugin answers the `sellaigo_send_sms` filter. Neither stops an order when no SMS can go out.

**SMS** (`class-sellaigo-sms.php`, `class-sellaigo-sms-admin.php`) — What is left, what one costs and the history, all from `/connect/sms`; recharging happens on SellAIGo's site. No figure is written in the plugin. `SellAIGo_Sms::parts()` counts a text as the gateway charges it.

**Google Sheet** (`class-sellaigo-sheet.php`) — One row per order to an Apps Script web app the merchant publishes in their own account. The site holds the script's address and a key of its own making; rows are sent to `script.google.com` only.

### Sync matrix

| Entity | WC → Platform | Platform → WC | SEO fields |
| --- | :---: | :---: | :---: |
| Orders | Yes | Status only (opt-in, forward-only) | — |
| Customers | Yes | Yes | — |
| Categories | Yes | Yes | — |
| Brands | Yes | Yes | — |
| Products / variants | Yes | Yes | Two-way (Yoast / Rank Math / AIOSEO) |

**One-way flows:** abandoned carts, analytics events, and attribution are push-only (WC → Platform). SEO redirects and robots rules are pull-only (Platform → WC).

**Content shortcodes** — Show content from your SellAIGo store (an FAQ, a size guide, store locations) on any WordPress page without copying it. See [Content shortcodes](#content-shortcodes).

## How it works

```
                     WooCommerce store (this plugin)
  ┌────────────────────────────────────────────────────────────────┐
  │                                                                  │
  │  Order / customer / catalog change                               │
  │        │  hash-gate (skip if unchanged)                          │
  │        ▼                                                         │
  │   Action Scheduler ──── push ──────────────►  ADMIN API          │
  │                                               /connect/*         │
  │   WP-Cron (pull, under suppression flag) ◄────                   │
  │                                                                  │
  │   Browser + server events ── analytics ────►  STOREFRONT API     │
  │   Checkout screen ────────── fraud ────────►  /pixel/*, /fraud/* │
  │                                                                  │
  └────────────────────────────────────────────────────────────────┘
```

- **Idempotent match keys.** Entities match by external id (WooCommerce id) first, with handle/SKU or email/phone as a rename-safe fallback. Two entities sharing a handle are never merged.
- **Last-write-wins.** Any two-way conflict resolves to the most recent write.
- **Loop-safe.** Pushes are hash-gated so only real changes go out; pulls run under a suppression flag, so applying a pull never triggers a push back. Mirrored orders never double-send customer comms or pixels.
- **Stock stays in WooCommerce.** Catalog sync never writes platform inventory — WooCommerce remains the source of truth for stock.

## Requirements

| Component | Version | Notes |
| --- | --- | --- |
| WordPress | 5.8+ | |
| WooCommerce | 6.0+ | HPOS-compatible |
| PHP | 7.4+ | |
| SellAIGo store | One per site | One OAuth app = one store |

Authentication is OAuth 2.0 `client_credentials`. The plugin mints a `wat_` bearer token (1-hour TTL, auto-refreshed) via `POST {admin}/api/v1/oauth/token` and sends `Authorization` plus `X-Store-Sid` on every request. The admin host handles OAuth and `/connect/*`; the storefront host handles `/pixel/*` and `/fraud/*` (leave the storefront base blank to use the same host).

**OAuth scopes to grant the app:**

```
orders.read      orders.write
customers.read   customers.write
products.read    products.write
brands.write     categories.write     collections.write
```

## Installation

1. Upload and activate the plugin (**Plugins → Add New → Upload**, or drop the folder in `wp-content/plugins/`).
2. Register an OAuth app for your store on the SellAIGo platform, grant the scopes listed above, and copy the **client id**, **client secret**, and **store SID**.
3. Open **SellAIGo** in the WordPress admin, enter the API base URL and credentials, and click **Verify connection**.
4. Enable the features you want, set sync directions, then flip the **Active** master switch on.

For a step-by-step walkthrough, see `SETUP.md` in this repo or the **Quick setup guide** panel on the plugin's settings page.

### Building the installable zip

The zip is a build artefact (git-ignored), never committed. To package the
current version for upload:

```bash
bin/build-zip.sh          # or: composer build
```

It reads the version from the plugin header in `sellaigo-for-woocommerce.php`
and writes `dist/sellaigo-for-woocommerce-<version>.zip` (WordPress.org) and
`dist/sellaigo-for-woocommerce-github-<version>.zip` (own updater), each with the single
top-level folder WordPress expects. **Bump the `Version:` header (and
`SELLAIGO_VERSION`) — that's the only per-release edit;** the script always
packages the latest.

**Automated releases:** pushing a version tag builds the zip and attaches it to
a GitHub Release (see `.github/workflows/release.yml`):

```bash
git tag v1.2.5 && git push origin v1.2.5
```

## Configuration

All settings live in the `sellaigo_connector_settings` option.

**Connection**

| Field | Meaning |
| --- | --- |
| `active` | Master switch — pauses all syncing without losing any settings. |
| `api_base` | Admin API base URL (OAuth + `/connect/*`). |
| `storefront_base` | Storefront API base URL (`/pixel/*`, `/fraud/*`). Blank = same host as admin. |
| `sid` | Store SID, sent as `X-Store-Sid`. |
| `client_id` | OAuth client id. |
| `client_secret` | OAuth client secret. |

**Feature toggles**

| Field | Meaning |
| --- | --- |
| `enable_orders` | Mirror orders to the platform. |
| `enable_abandoned` | Capture and sweep abandoned carts. |
| `enable_analytics` | Send server + browser conversion events. |
| `enable_fraud` | Screen checkouts through the fraud engine. |
| `fraud_action` | Action on a flagged checkout: `block`, `hold`, or `flag`. |
| `enable_customer_sync` | Turn on customer sync. |
| `customer_sync_dir` | Customer direction: `both`, `push`, or `pull`. |
| `enable_catalog_sync` | Turn on category/brand/product sync. |
| `catalog_sync_dir` | Catalog direction: `push`, `both`, or `pull`. |
| `order_statuses[]` | Which order statuses are pushed. |
| `abandoned_idle_min` | Minutes a cart must be idle before it counts as abandoned. |
| `allow_status_writeback` | Allow the platform to reconcile WooCommerce order status (forward-only). |
| `debug_log` | Write verbose logs via `WC_Logger`. |

**Content**

| Field | Meaning |
| --- | --- |
| `storefront_token` | Optional storefront access token with the `read_content` scope, sent as `X-Storefront-Token`. Required only if the store enforces storefront tokens; it also lifts the per-IP limit of 120 requests a minute. |
| `content_cache_ttl` | Seconds before cached content is refreshed, 60 to 3600 (default 60). |

## Content shortcodes

Put these in a page or post (in the block editor, use the Shortcode block).

```
[sellaigo_content type="faq" handle="shipping" fields="question,answer" locale="bn" market="12"]
[sellaigo_content_list type="faq" take="10" sort="position:asc" filter="topic=delivery"]
```

| Attribute | Used by | Meaning |
| --- | --- | --- |
| `type` | both | The content type's handle. Required. |
| `handle` | one entry | The entry's handle. A type that holds one entry needs none. |
| `fields` | both | Comma list of field keys, shown in that order. Default: all. |
| `locale` | both | Language, for example `bn`. Default: the page's WordPress language. |
| `market` | both | Market id, for types limited to some markets. |
| `take` | list | 1 to 20, default 10. |
| `sort` | list | `key:asc` or `key:desc`. |
| `filter` | list | `key=value` pairs separated by `;`, on fields marked filterable. All must match. |

An attribute that does not fit these rules renders nothing. So does content that is missing, not public or refused; a user who can edit posts finds the reason in an HTML comment in the page source.

**What is shown.** Text, numbers, yes/no, links, rich text (filtered with `wp_kses_post`), https pictures, and lists of these. Markdown is shown as plain text. References, JSON objects, components, blocks, videos and files are skipped. No field names are printed; style with the classes `sellaigo-content`, `sellaigo-item` and `sellaigo-field-<key>`.

**Caching.** Each call is cached. After `content_cache_ttl` the old copy is shown at once and refreshed in the background; if the platform is down, the old copy stays for up to a day. **Clear content cache** is under Settings, Advanced. A page cache plugin keeps whole pages by its own rules.

**Theming.** A theme can provide `sellaigo/content-entry.php` or `sellaigo/content-list.php`. It receives `$args['entry']` or `$args['list']` (the decoded platform answer) and `$args['atts']`, and **must escape its own output**: the values are not sanitised for it. Without a template, the plugin's HTML passes through the `sellaigo_content_html` filter.


## Admin screen

The **SellAIGo** settings page gives you:

- **Status badge** — live connection state: **Connected**, **Paused**, or **Not verified**.
- **Active master switch** — pauses every sync at once while preserving all settings.
- **Verify connection** — validates credentials and the OAuth handshake.
- **Sync now** — backfills recent orders on demand.
- **Quick-setup guide** panel and the KPI strip (orders synced, queue depth, failures, carts pushed, products, customers).
- **Six sections** — Connection, Sync, Fraud & courier, Checkout messages, Shipping and Advanced — with a **Find a setting** box that searches all of them at once and counts matches per section, a Save button that stays in reach while you scroll, and an unsaved-changes warning.

  The sections are a view layer only. Every field stays in the page and posts on every save, so a save made from one section can never clear a setting in another — and with JavaScript off the tab strip simply never appears and the page is the plain long form it has always been. A setting that only bites while another switch is on is dimmed and says which one, rather than disappearing.

## Architecture

```
includes/
├── class-sellaigo-plugin.php          Singleton orchestrator / bootstrap
├── class-sellaigo-settings.php        Admin screen + Verify / Sync / status badge
├── class-sellaigo-api-client.php      OAuth token + signed HTTP (admin + storefront hosts)
├── class-sellaigo-logger.php          WC_Logger wrapper
├── class-sellaigo-content.php         Content shortcodes: attribute rules + escaping
├── class-sellaigo-content-cache.php   Transient cache with ETag revalidation
├── class-sellaigo-order-mapper.php    WC_Order → payload
├── class-sellaigo-order-sync.php      Order hooks → Action Scheduler → /connect/orders
├── class-sellaigo-status-poller.php   Poll → reconcile WC status (forward-only)
├── class-sellaigo-abandoned-sync.php  Capture table + idle-cart sweep
├── class-sellaigo-order-courier.php   Auto courier lookup on new orders + orders column
├── class-sellaigo-attribution.php     Visitor tracker → order metafield
├── class-sellaigo-analytics.php       Server Purchase + browser event proxy
├── class-sellaigo-fraud.php           Checkout screen → block / hold / flag
├── class-sellaigo-customer-sync.php   Customers push + pull
├── class-sellaigo-catalog-sync.php    Categories + brands push + pull
├── class-sellaigo-product-sync.php    Products + variations push + pull
├── class-sellaigo-seo-sync.php        Redirects (301/302) + robots rules
├── class-sellaigo-seo.php             Yoast / Rank Math / AIOSEO read + write bridge
└── class-sellaigo-install.php         Capture-table dbDelta + cron schedules

assets/
├── js/sellaigo-attr.js                Attribution tracker
└── js/sellaigo-pixel.js               Browser analytics events

uninstall.php                      Cleans options, token, cron, and the capture table
```

## Platform endpoints

| Method | Path | Purpose | Host |
| --- | --- | --- | --- |
| POST | `/api/v1/oauth/token` | Mint / refresh the `wat_` bearer | Admin |
| POST / GET | `/connect/orders` | Push orders / read status | Admin |
| POST | `/connect/abandoned` | Push abandoned carts | Admin |
| POST / GET | `/connect/customers` | Two-way customer sync | Admin |
| POST / GET | `/connect/categories` | Two-way category sync | Admin |
| POST / GET | `/connect/brands` | Two-way brand sync | Admin |
| POST / GET | `/connect/products` | Two-way product / variant sync | Admin |
| GET | `/connect/redirects` | Fetch managed 301/302 redirects | Admin |
| GET | `/connect/robots` | Fetch robots disallow rules | Admin |
| GET | `/connect/couriers` | Couriers the store can book with | Admin |
| POST | `/connect/orders/:id/ship` · `/cancel-parcel` | Book a parcel / take it back | Admin |
| GET | `/connect/shipments` | Parcel news | Admin |
| POST | `/connect/orders/print` | Labels, invoices, packing slips (PDF) | Admin |
| GET | `/connect/sms?source=woocommerce&shop=…` | Whether an SMS can go out, the balance, the price and where to recharge; the first call opens the balance | Admin |
| POST | `/connect/orders/:id/sms` | Text an order's customer | Admin |
| POST | `/connect/order-codes`, `/connect/order-codes/check` | Send and check the order form's code | Admin |
| POST / GET | `/connect/orders/:id/confirmation` · `/connect/confirmations` | Ask for a confirmation / read the answers | Admin |
| POST | `/pixel/events` | Analytics events (fanned to Meta / TikTok / GA4) | Storefront |
| POST | `/fraud/screen` | Screen a checkout | Storefront |
| GET | `/content/:type[/:handle]` | Content for the shortcodes (no OAuth token) | Storefront |

## Extending

Use the `sellaigo_order_payload` filter to mutate the order payload before it is pushed.

```php
add_filter( 'sellaigo_order_payload', function ( array $payload, WC_Order $order ) {
    // Attach a custom field to every mirrored order.
    $payload['metafields']['app:woocommerce/gift_note'] = $order->get_customer_note();

    return $payload;
}, 10, 2 );
```

`shopify_pulse_order_payload` and `wafi_connector_order_payload` still fire as
deprecated aliases, so a filter written against an older release keeps working.

### Other filters

| Filter | Default | What it decides |
| --- | --- | --- |
| `sellaigo_order_payload` | payload | The order body, before it is pushed. |
| `sellaigo_content_html` | HTML | The content shortcode output (already escaped), with the platform answer and the attributes. |
| `sellaigo_analytics_purchase_user` | email/phone/name | Customer identifiers on the server-side `Purchase` event. Return `[]` to send it without identity — the hook for a consent manager. |
| `sellaigo_analytics_event_user` | email/id | The same, for browser events from a logged-in visitor. |
| `sellaigo_should_sync_customer` | `true` | Whether a WordPress user is mirrored as a platform customer. Staff accounts are already excluded. |
| `sellaigo_duplicate_countable_statuses` | 7 statuses | Which order statuses count as "this shopper already ordered". `pending` is included, which is right for cash on delivery and wrong behind a redirect gateway. |
| `sellaigo_offline_payment_methods` | `cod, bacs, cheque, other` | Gateways with nothing to come back from, so a `pending` order on one is a real order rather than an abandoned payment attempt. |
| `sellaigo_trust_proxy_headers` | `false` | Whether to believe `X-Forwarded-For` / `CF-Connecting-IP` for the IP-velocity gate. Enable **only** if every request reaches PHP through a proxy that overwrites them — otherwise the gate becomes spoofable. |

```php
// Example: a store behind Cloudflare, where the real client IP is in a header.
add_filter( 'sellaigo_trust_proxy_headers', '__return_true' );
```

Send the order form's code with an SMS sender this site already has, in place of SellAIGo. Return true once the text was handed over:

```php
add_filter( 'sellaigo_send_sms', function ( $sent, $phone, $text ) {
    return my_sms_plugin_send( $phone, $text );
}, 10, 3 );
```

## Notes

- **One store per app.** A WooCommerce site connects to exactly one SellAIGo store (one OAuth app = one store).
- **Purchase is server-side.** The authoritative `Purchase` event fires from the server and is deduped by the platform on order id; browser events are supplemental.
- **Order lines are free-text.** Mirrored order lines carry no platform inventory impact — stock stays in WooCommerce.
- **Variant pull needs the product first.** Pulling variants requires the parent product to already exist on the WooCommerce side.
- **SEO redirects are one-way.** Redirects and robots rules are managed on the platform and applied read-only on the storefront.

## License

GPL-2.0-or-later.
