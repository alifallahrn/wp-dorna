# WP Dorna — Agent Guide

## Repo structure

```
wp-dorna.php                       # Plugin entrypoint: constants, autoloader, hooks Core\Plugin::boot()
src/                               # namespace WPDorna\ (see CLAUDE.md for what each folder does)
├── Core/    Plugin, Services (wiring), Settings, Connection, Wizard, Scheduler, Lifecycle
├── Api/     Client (Bearer HTTP client with retry)
├── Connect/ ConnectionService (connect button flow), Heartbeat (health report)
├── Sync/    ProductWriter, IncrementalSync, FullSync, ScheduledFullSync, SingleSync, Status
├── Orders/  InvoiceService, InvoiceState, RetryService
├── Import/  ImportService
├── Admin/   Admin, Ajax, Assets, Order/Product integration, Pages/*
└── Support/ Sku, Money, Backoff, SchedulePlan, Site, Flash, Time, Lock, Logger
templates/                         # admin views (layout, pages/, partials/)
assets/                            # css/admin.css, js/admin.js, fonts/Vazirmatn.woff2
tests/                             # run.php (pure unit), integration.php (needs a dev WP site)
uninstall.php                      # removes data only if the setting says so
```

## Key facts

- **No build system, no CI, no linters.** Pure PHP 7.4+. Only dependency is `yahnis-elsts/plugin-update-checker` via Composer (`vendor/` is committed). Files use CRLF line endings.
- **Default branch is `development`.** Do not commit to `main` unless PR merging.
- **API base URL:** `https://my.dornaapp.ir/api/v1/` (constant `WP_DORNA_API_URL`; the working tree may point it at a local Dorna, don't commit that). Auth via Bearer token in option `wp_dorna_settings` (`api_key`) or the `WP_DORNA_API_KEY` constant. The token is normally obtained with the **connect button** (Dorna issues it for this site, one site per business); a pasted token still works. Requests carry `X-Dorna-Site`.
- **Products matched by SKU** between Dorna and WooCommerce (normalized: trim, Persian/Arabic digits, case). No external ID mapping.
- **IRT currency:** amounts are multiplied/divided by 10 when converting between Dorna and WooCommerce (`Support\Money`).
- **Cron:** `wp_dorna_update_products_event` every minute fetches what changed since the last *successful* run (5-minute overlap); `wp_dorna_retry_failed_orders_event` every 5 minutes; a daily log purge. The **full sync** (admin tab "سینک کامل") is a paced pass over all Dorna products and pauses the minute sync while it runs.
- **Invoice auto-send:** `woocommerce_order_status_processing` / `_completed`. Deduplication via `_dorna_invoice_sent` order meta; failures keep `_dorna_invoice_error` / `_attempts` and are retried with backoff for 7 days. Manual resend: order box and the "سفارش‌ها" screen.
- **Connection health:** the plugin posts a heartbeat every 5 minutes (`connect/heartbeat`); Dorna's dashboard card and alerts are built from it. A 401 / 403 from Dorna marks the connection `rejected` / `mismatch` and shows a notice.
- **Scheduled full sync:** Sync screen / wizard, `wp_dorna_scheduled_full_sync_event` every 5 min starts the pass at the chosen hour.
- **Logs:** `wp-content/uploads/wp-dorna-logs/YYYY-MM-DD.log` (14 days, token redacted), viewable under "گزارش‌ها".
- **HPOS** compatibility is declared in `wp-dorna.php`. WooCommerce is required (the plugin shows a notice and stays idle without it).
- **Auto-update** via GitHub releases using `plugin-update-checker`. No WordPress.org readme.txt.

## Site channel (1.6)

Dorna can now push a small, whitelisted set of commands instead of only being polled:

- **`POST /wp-json/wp-dorna/v1/command`** (`src/Rest/CommandController.php`): HMAC-SHA256 over `timestamp + "\n" + raw body`, using the `site_key` Dorna issues (stored in `wp_dorna_settings`; older connections get it from the next heartbeat, which also registers `command_url` and `capabilities`). A 400/401/422 is permanent; 500 is retried by Dorna. Command ids are cached for 24h, so a retry never creates a product twice.
- **Commands**: `ping`, `product.publish`, `product.details`, `product.status`, `order.apply`, `order.status`.
- **Publishing** (`src/Publish/`): a Dorna variant group (flat products) becomes a variable product with one variation per member, global attributes with ASCII slugs (`Publish\AttributeFactory`), SKUs, prices and stock; the product is a **draft** and images are never transferred. Meta `_dorna_product_id` / `_dorna_group_id` is the mapping; the minute sync matches by that id first, then SKU (`ProductWriter::dorna_map()`).
- **Orders** (`src/Orders/Fulfillment.php`): `ready` → custom `wc-dorna-ready`, `completed` → completed + `_dorna_tracking` + `_wc_shipment_tracking_items` + a customer note. The customer sees the tracking on the order page and in emails (`src/Storefront/Tracking.php`). Manual changes go back to Dorna through `site/order-status`; `_dorna_remote_apply` stops an echo.
- **Payments**: `InvoiceService` sends `is_paid` (cash-on-delivery = false), so Dorna no longer records COD as paid.
- **Version**: `1.7.0`; PHP 7.4 syntax only (no `str_contains`, `match`, nullsafe).

## Releases

Pushing to `main` runs `.github/workflows/release.yml`: it lints (PHP 7.4) and runs `tests/run.php`, builds `wp-dorna-<version>.zip` (folder `wp-dorna/`, vendor included, dev files left out per `.distignore`) and publishes a GitHub release `v<version>` with the zip and the list of commits since the previous release. The version comes from `wp-dorna.php` (the `Version:` header and `WP_DORNA_VERSION` must match, see `bin/read-version.sh`), so **raise it before merging to `main`**. If that version already has a tag the run only prints a notice; a lower version than the latest tag fails the run. Build the same zip locally with `bin/build-release.sh <version>`; plugin-update-checker serves the release asset to installed sites. Shell scripts and workflows must stay LF (`.gitattributes`).

## Commands

```sh
# Install dependencies (after clone)
composer install --no-dev

# Tests (classes are autoloaded by wp-dorna.php, no composer dump needed)
php tests/run.php
WP_DORNA_TESTS=1 php tests/integration.php   # disposable dev WordPress site only
```

No other tooling exists.
