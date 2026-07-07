# WooCommerce Order Sheet Sync

<p align="center">
  <img src="assets/icons/shopping-cart.svg" width="56" alt="Orders">
  <img src="assets/icons/arrows-right-left.svg" width="56" alt="Sync">
  <img src="assets/icons/table-cells.svg" width="56" alt="Sheet data">
</p>

Sync WooCommerce orders to a Google Sheet automatically, with optional event-aware enrichment for sites that attach WooCommerce products to event records.

## Overview

WooCommerce Order Sheet Sync is a lightweight WordPress plugin that:

- pushes orders into Google Sheets after checkout events
- updates existing rows instead of duplicating them
- supports manual sync, backfill, and connection testing
- works with WooCommerce HPOS
- adds event context when your site links ticket products to event posts

The plugin is designed for stores that want operations, finance, event teams, or support staff to track live order activity in a spreadsheet without needing to open WordPress every time.

## Key Features

- Automatic sync on paid orders, order creation plus payment, or selected statuses
- Google Sheets API integration using a service account JSON key
- Row upsert behavior by order ID
- Manual order sync from WordPress admin
- Backfill tool for recent historical orders
- Built-in smoke test for local verification
- Recent sync log inside WordPress admin
- Event-aware export fields for installs that use `qt_event` and `qt_event_wc_product_id`

## Requirements

- WordPress `6.4+`
- PHP `8.0+`
- WooCommerce active
- A Google Cloud service account with access to the target sheet

## Project Structure

```text
wc-order-sheet-sync/
├── assets/
│   └── icons/
├── docs/
│   └── THIRD_PARTY_NOTICES.md
├── includes/
│   ├── class-woss-admin.php
│   ├── class-woss-cli.php
│   ├── class-woss-google-sheets-client.php
│   ├── class-woss-order-exporter.php
│   └── class-woss-plugin.php
├── README.md
└── wc-order-sheet-sync.php
```

## How It Works

1. A WooCommerce order is created or moves into a configured status.
2. The plugin queues a background sync job.
3. The plugin builds an order payload.
4. It connects to Google Sheets using a service account.
5. It finds the existing row by order ID or appends a new row.
6. It logs the result and stores the latest sync metadata on the order.

## Exported Columns

The plugin currently exports these fields:

- Order ID
- Order Number
- Status
- Payment State
- Order Date
- Paid Date
- Currency
- Total
- Payment Method
- Customer Name
- Customer Email
- Customer Phone
- Billing Country
- Billing City
- Line Items
- Item Count
- Product IDs
- Event IDs
- Event Names
- Event Dates
- Event Venues
- Order Key
- Order Admin URL
- Synced At

The event columns are optional in practice. They populate when the site uses event posts linked to ticket products.

## Installation

1. Copy the plugin folder into `wp-content/plugins/`.
2. Activate `WooCommerce Order Sheet Sync` from the WordPress plugins screen.
3. Confirm WooCommerce is active.
4. Open `WooCommerce -> Google Sheets Sync`.

## Google Sheets Setup

1. Create or choose a Google Sheet.
2. In Google Cloud, create a service account.
3. Enable the Google Sheets API for that project.
4. Download the service account JSON key.
5. Share the spreadsheet with the service account email as an editor.
6. In WordPress, paste:
   - the Google Sheet URL
   - the sheet tab name
   - the full service account JSON
7. Save settings.
8. Use `Test Connection`.

You can also provide credentials via a constant instead of the admin textarea:

```php
define( 'WOSS_SERVICE_ACCOUNT_JSON', '...raw json string...' );
```

## WordPress Admin Usage

Go to `WooCommerce -> Google Sheets Sync`.

Available settings and tools:

- `Enable Sync`
- `Google Sheet URL`
- `Sheet Tab Name`
- `Sync Trigger`
- `Selected Statuses`
- `Service Account JSON`
- `Test Connection`
- `Sync Order ID`
- `Queue Backfill`
- `Recent Sync Log`

## Sync Triggers

The plugin supports three trigger modes:

- `Paid orders only`
- `On creation and again when paid`
- `Selected statuses`

For most stores, `Paid orders only` is the best default.

## WP-CLI Commands

Run commands from your WordPress root:

```bash
wp wc-order-sheet-sync test-connection
wp wc-order-sheet-sync sync-order 123 --force
wp wc-order-sheet-sync backfill --limit=25
wp wc-order-sheet-sync smoke-test
```

What each command does:

- `test-connection`: verifies Google Sheets access
- `sync-order`: syncs one order immediately
- `backfill`: queues historical orders for sync
- `smoke-test`: runs a mocked end-to-end integration check

## Testing Guide

### 1. Basic Plugin Check

```bash
wp plugin list --format=table | rg 'wc-order-sheet-sync|woocommerce'
```

Expected result:

- WooCommerce is active
- `wc-order-sheet-sync` is active

### 2. Internal Smoke Test

```bash
wp wc-order-sheet-sync smoke-test
```

This test:

- does not hit the real Google API
- creates temporary test product, event, and order records
- verifies append behavior
- verifies update-in-place behavior
- verifies dedupe behavior
- verifies event enrichment

### 3. Real Connection Test

From WordPress admin:

1. save your sheet URL and service account JSON
2. click `Test Connection`

Expected result:

- a success notice if the sheet is reachable
- or a useful error if credentials or sharing are wrong

### 4. Manual Real Sync

Use the admin `Sync Order ID` tool or:

```bash
wp wc-order-sheet-sync sync-order 123 --force
```

Expected result:

- a row appears in the chosen tab
- future changes to the same order update that row instead of appending another

### 5. Automatic Sync Test

1. enable sync
2. place a fresh test order
3. mark it paid or move it into the configured status
4. wait a few seconds
5. check the sheet and the sync log

## Troubleshooting

If nothing appears in the sheet, check these first:

- WooCommerce is active
- sync is enabled
- the sheet URL is valid
- the sheet is shared with the service account email
- the service account JSON includes `client_email` and `private_key`
- the selected trigger matches the order status being tested
- the `Recent Sync Log` shows the expected action

Helpful commands:

```bash
wp option get woss_settings --format=json
wp wc-order-sheet-sync test-connection
wp wc-order-sheet-sync sync-order 123 --force
```

## Event-Aware Enrichment

If your site links WooCommerce products to events, the plugin attempts to include:

- linked event IDs
- event titles
- event dates
- event venues

This is useful for ticketing setups where different products represent specific sessions or event nights.

## Vector Assets

This plugin ships with a few SVG icons under `assets/icons/` for documentation and presentation:

- `shopping-cart.svg`
- `arrows-right-left.svg`
- `table-cells.svg`

They were sourced from Heroicons and are documented in [docs/THIRD_PARTY_NOTICES.md](docs/THIRD_PARTY_NOTICES.md).

## License Notes

- Plugin code: owned by the project author unless you add a separate project license
- Included SVG icons: Heroicons, MIT licensed

## Author

Andrew Muchiri
