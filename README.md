# Store Pulse for WooCommerce

[![CI](https://github.com/KyKiLab/Store-Pulse-for-WooCommerce/actions/workflows/ci.yml/badge.svg)](https://github.com/KyKiLab/Store-Pulse-for-WooCommerce/actions/workflows/ci.yml)

Store Pulse answers one question for a WooCommerce store: **what needs attention right now?**

It adds read-only, business-level abilities to the WordPress [Abilities API](https://developer.wordpress.org/apis/abilities-api/), so an AI agent can ask for the answer directly instead of pulling raw order and product lists and analysing them in the prompt.

| Ability | What it answers |
| --- | --- |
| [`store-pulse/stuck-orders`](#store-pulsestuck-orders) | Which orders have not moved for too long? |
| [`store-pulse/stock-forecast`](#store-pulsestock-forecast) | Which products will run out of stock soon? |

Both abilities work through the Abilities REST API on their own, and through MCP when the [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin is active.

## Requirements

- WordPress 7.0 or newer
- WooCommerce 10.9 or newer
- PHP 8.1 or newer
- Optional: the MCP Adapter plugin, to reach the abilities from an MCP client

Store Pulse works with both WooCommerce order storage modes, High-Performance Order Storage (HPOS) and legacy posts, and returns the same results on either.

If WooCommerce is not active, Store Pulse registers nothing and shows administrators a notice.

## Installation

Copy the `store-pulse` folder of this repository into `wp-content/plugins/` and activate **Store Pulse for WooCommerce** on the Plugins screen. There are no settings.

## Permissions and safety

- **Who can run the abilities:** only users with the `manage_woocommerce` capability, which WooCommerce gives to the Shop manager and Administrator roles. Anyone else gets a permission error and no store data: HTTP 403 when logged in, 401 when not.
- **Read-only:** the abilities never create, change or delete anything. Each one is annotated `readonly` and `idempotent`, so agents and clients can treat them as safe to call and to repeat.
- **Validated input:** input is checked against the published schema. Invalid input fails with an error that names the field, for example `input[older_than_hours] must be between 1 (inclusive) and 720 (inclusive)`.

An agent acts with the permissions of the WordPress user it signs in as. Give it a dedicated Shop manager account, not your own administrator account.

## Calling an ability over REST

Read-only abilities run with a `GET` request. Sign in with an [application password](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/#basic-authentication-with-application-passwords) created under **Users > Profile**. WordPress only offers application passwords on HTTPS sites and on local development sites.

```bash
curl -u "USERNAME:APPLICATION_PASSWORD" \
  "https://example.com/wp-json/wp-abilities/v1/abilities/store-pulse/stuck-orders/run"
```

Pass input as `input[...]` query parameters:

```bash
curl -G -u "USERNAME:APPLICATION_PASSWORD" \
  "https://example.com/wp-json/wp-abilities/v1/abilities/store-pulse/stuck-orders/run" \
  --data-urlencode "input[statuses][]=processing" \
  --data-urlencode "input[older_than_hours]=48"
```

All input is optional. With no input an ability uses its defaults.

## Connecting an MCP client

1. Install and activate the [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin.
2. Create an application password for the user the agent should act as (**Users > Profile > Application Passwords**).
3. Point your MCP client at the adapter's default server:

   ```
   https://example.com/wp-json/mcp/mcp-adapter-default-server
   ```

**Clients that take a URL and a header** (Claude Code, for example). Build the header value, then add the server:

```bash
printf 'USERNAME:APPLICATION_PASSWORD' | base64 | tr -d '\n'

claude mcp add --transport http my-store \
  https://example.com/wp-json/mcp/mcp-adapter-default-server \
  --header "Authorization: Basic PASTE_THE_BASE64_HERE"
```

**Desktop clients that start a local command** (Claude Desktop, Cursor and others) connect through the `@automattic/mcp-wordpress-remote` proxy, which needs Node.js:

```json
{
  "mcpServers": {
    "my-store": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@latest"],
      "env": {
        "WP_API_URL": "https://example.com/wp-json/mcp/mcp-adapter-default-server",
        "WP_API_USERNAME": "USERNAME",
        "WP_API_PASSWORD": "APPLICATION_PASSWORD"
      }
    }
  }
}
```

The default server gives the agent three tools: `mcp-adapter-discover-abilities`, `mcp-adapter-get-ability-info` and `mcp-adapter-execute-ability`. Store Pulse abilities are marked public for MCP, so the agent finds them with the first tool and runs them with the third. Then ask, for example:

> What needs attention in my store?

The [recorded demo](docs/demo.md) shows an agent answering exactly that: the three calls it made and its full reply.

The [MCP Adapter guide for site owners](https://github.com/WordPress/mcp-adapter/blob/trunk/docs/getting-started/site-owners.md) covers other clients and troubleshooting.

## Abilities

### `store-pulse/stuck-orders`

Lists orders that have not changed for longer than a threshold while they wait for action, the one that has waited longest first.

**Input** (all optional)

| Field | Type | Default | Allowed | Meaning |
| --- | --- | --- | --- | --- |
| `older_than_hours` | integer | `24` | 1 to 720 | Return orders whose last change is older than this many hours. |
| `statuses` | array of strings | `["pending", "on-hold"]` | `pending`, `on-hold`, `processing` | Order statuses to check. Processing orders are only included when you ask for them. |
| `limit` | integer | `20` | 1 to 100 | Maximum number of orders to return. |

**Output**

| Field | Type | Meaning |
| --- | --- | --- |
| `orders` | array | The stuck orders, oldest change first. Empty when nothing is stuck. |
| `orders[].id` | integer | Order ID. |
| `orders[].number` | string | Order number shown to the customer and in the admin. |
| `orders[].status` | string | Order status without the `wc-` prefix. |
| `orders[].total` | string | Order total as a decimal string. |
| `orders[].currency` | string | ISO 4217 currency code. |
| `orders[].payment_method_title` | string | Payment method as shown to the customer; empty when none was chosen. |
| `orders[].last_modified_gmt` | string | Time of the last change, ISO 8601 in UTC. |
| `orders[].hours_since_update` | integer | Whole hours since the last change. |
| `orders[].edit_url` | string | Link to the order in the WordPress admin. |
| `total_matching` | integer | Number of orders that match, which can be more than `limit`. |

**Example**

Agent prompt:

> Which orders have been waiting for payment for more than a day?

Result with no input, from the demo store described under [Development](#development) (IDs and times will differ on your site):

```json
{
    "orders": [
        {
            "id": 10,
            "number": "10",
            "status": "on-hold",
            "total": "129.00",
            "currency": "USD",
            "payment_method_title": "Direct bank transfer",
            "last_modified_gmt": "2026-12-13T22:03:17Z",
            "hours_since_update": 50,
            "edit_url": "http://localhost:8888/wp-admin/admin.php?page=wc-orders&action=edit&id=10"
        },
        {
            "id": 11,
            "number": "11",
            "status": "pending",
            "total": "49.50",
            "currency": "USD",
            "payment_method_title": "Direct bank transfer",
            "last_modified_gmt": "2026-12-14T18:03:17Z",
            "hours_since_update": 30,
            "edit_url": "http://localhost:8888/wp-admin/admin.php?page=wc-orders&action=edit&id=11"
        }
    ],
    "total_matching": 2
}
```

**Caveat: "last change" is the order's modified date.** WooCommerce does not store when an order last changed status, so Store Pulse uses the order's modification time (`date_modified`). Any edit to an order, such as changing an address or saving it again, resets that time. An order that was edited recently but is still unpaid will not be listed until the threshold passes again.

### `store-pulse/stock-forecast`

Lists stock-managed products and variations that will run out within a horizon, based on how fast they sold recently, the one that runs out soonest first.

For each product: average daily sales = units sold in the window ÷ `window_days`, and days left = current stock ÷ average daily sales.

**Input** (all optional)

| Field | Type | Default | Allowed | Meaning |
| --- | --- | --- | --- | --- |
| `window_days` | integer | `30` | 7 to 90 | Number of past days of sales used to compute average daily sales. |
| `horizon_days` | integer | `14` | 1 to 90 | Return products estimated to run out within this many days. |
| `limit` | integer | `20` | 1 to 100 | Maximum number of products to return. |

**Output**

| Field | Type | Meaning |
| --- | --- | --- |
| `products` | array | Products that run out within the horizon, lowest `days_left` first. Empty when none do. |
| `products[].product_id` | integer | ID of the product or variation whose stock is tracked. |
| `products[].parent_id` | integer | ID of the parent variable product for a variation, otherwise `0`. |
| `products[].sku` | string | SKU; empty when the product has none. |
| `products[].name` | string | Product name; a variation includes its attributes. |
| `products[].stock_quantity` | number | Units in stock; negative when the product is on backorder. |
| `products[].avg_daily_sales` | number | Average units sold per day over the window, to 2 decimals. |
| `products[].days_left` | number | Estimated days until stock runs out, to 1 decimal; `0` when already out of stock. |
| `products[].edit_url` | string | Link to the product in the WordPress admin; a variation links to its parent product. |
| `total_matching` | integer | Number of products that match, which can be more than `limit`. |

**What counts**

- A sale is a unit in an order with status `processing` or `completed`, created within the window.
- Only products and variations that manage stock are considered. A variation that manages its own stock is its own item. Variations that share their parent's stock are forecast together as the parent product.
- Products with no sales in the window are skipped, because their days left cannot be estimated.
- Products with zero or negative stock that sold in the window are returned with `days_left` `0`.

**Example**

Agent prompt:

> Which products will run out of stock in the next two weeks?

Result with no input, from the demo store described under [Development](#development):

```json
{
    "products": [
        {
            "product_id": 17,
            "parent_id": 0,
            "sku": "SP-FILTERS",
            "name": "Paper filters (100 pack)",
            "stock_quantity": 0,
            "avg_daily_sales": 0.5,
            "days_left": 0,
            "edit_url": "http://localhost:8888/wp-admin/post.php?post=17&action=edit"
        },
        {
            "product_id": 22,
            "parent_id": 21,
            "sku": "SP-HOODIE-L",
            "name": "Store Pulse hoodie - Large",
            "stock_quantity": 6,
            "avg_daily_sales": 1.5,
            "days_left": 4,
            "edit_url": "http://localhost:8888/wp-admin/post.php?post=21&action=edit"
        },
        {
            "product_id": 14,
            "parent_id": 0,
            "sku": "SP-ESPRESSO",
            "name": "Espresso blend 1kg",
            "stock_quantity": 20,
            "avg_daily_sales": 2,
            "days_left": 10,
            "edit_url": "http://localhost:8888/wp-admin/post.php?post=14&action=edit"
        }
    ],
    "total_matching": 3
}
```

**Requirement: WooCommerce Analytics, turned on and holding data.** The forecast reads sales from the WooCommerce Analytics tables, which keeps it fast on large catalogues: on a test store with 5,000 products, 12,500 variations and 25,000 orders in the window, a forecast takes about half a second. This has three consequences:

- If WooCommerce Analytics is turned off, the ability fails with the error `store_pulse_analytics_disabled` (HTTP 409) instead of returning a forecast. While Analytics is off, WooCommerce stops recording new orders in those tables but keeps the old rows, so a forecast would rest on stale sales. To fix it, tick **WooCommerce > Settings > Advanced > Features > WooCommerce Analytics** (named "Analytics" in WooCommerce 10.9) and save. Orders placed while Analytics was off can stay missing; if there were any, also run **Analytics > Settings > Import historical data**.
- If Analytics has never imported this store's orders, the ability fails with the error `store_pulse_analytics_data_missing` (HTTP 409) instead of returning an empty forecast. To fix it, go to **Analytics > Settings > Import historical data**, start the import and wait for it to finish.
- WooCommerce imports new orders into Analytics in the background. Under **Analytics > Settings**, the import can run "Scheduled (recommended)" or "Immediately". With scheduled imports, the most recent orders may not be counted yet.

**Caveat: refunds are not deducted.** A refunded unit still counts as sold, so sales velocity can be overstated for products with many refunds. Fully refunded orders, which have the status `refunded`, are not counted at all.

## Development

You need Docker, Node.js and Composer.

```bash
npm install
composer install
npx wp-env start
```

This starts WordPress 7.0 with the latest WooCommerce, the MCP Adapter and Store Pulse at <http://localhost:8888> (user `admin`, password `password`).

`.wp-env.json` activates the three plugins in one command, WooCommerce first, because Store Pulse requires it. The two `is-active` checks that follow also absorb the first WP-CLI call after WooCommerce is activated, which WooCommerce ends without output while it finishes installing.

Load the demo store used in the examples above and by the end-to-end tests:

```bash
npm run seed
```

It creates a few orders and products, and prints application passwords for the `admin` user and a customer. Running it again replaces what it created before.

To try the abilities by hand, create an application password and call the REST API:

```bash
npx wp-env run cli -- wp user application-password create admin "my-client" --porcelain

curl -u "admin:APPLICATION_PASSWORD" \
  "http://localhost:8888/wp-json/wp-abilities/v1/abilities/store-pulse/stuck-orders/run"
```

The local MCP endpoint is `http://localhost:8888/wp-json/mcp/mcp-adapter-default-server`.

### Quality checks

| Command | What it runs |
| --- | --- |
| `composer lint` | PHPCS with the WordPress Coding Standards. |
| `composer analyse` | PHPStan, level 8. |
| `composer test` | PHPUnit inside wp-env, three times: with HPOS, with legacy order storage, and without WooCommerce. |
| `npm run test:e2e` | Playwright tests that run both abilities through the REST API and through the MCP Adapter. |

`composer test` and `npm run test:e2e` need `npx wp-env start` first. PHPUnit uses its own database tables (prefix `wptests_`), so it does not touch the site at `localhost:8888`.

The same checks run in GitHub Actions on every pull request.

## How this was built

Store Pulse was built spec-first with [OpenSpec](https://github.com/Fission-AI/OpenSpec). Every change starts as a proposal, specs, a design and a task list, and those are reviewed before any code is written.

- The current specs are in [openspec/specs/store-health/](openspec/specs/store-health/).
- The first change is archived, with its proposal, design and tasks, in [openspec/changes/archive/2026-12-16-add-store-health-abilities/](openspec/changes/archive/2026-12-16-add-store-health-abilities/). Its code landed in [pull request #1](https://github.com/KyKiLab/Store-Pulse-for-WooCommerce/pull/1).
- The code was written with AI coding agents (Claude) and reviewed by the author.
- Every pull request must pass PHPCS (WordPress Coding Standards), PHPStan level 8, PHPUnit on both order storage modes and Playwright.

Built by [Kate Kulikova](https://katekulikova.dev).

## License

GPL-2.0-or-later. The full text is in [LICENSE](LICENSE).
