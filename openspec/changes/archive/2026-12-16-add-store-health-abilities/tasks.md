# Tasks

## 1. Setup

- [x] 1.1 Create the plugin skeleton `store-pulse/store-pulse.php` with headers (Requires at least: 7.0, Requires PHP: 8.1, Requires Plugins: woocommerce, WC requires at least: 10.9) and verify it activates in wp-env without notices
- [x] 1.2 Add `.wp-env.json` with WordPress 7.0, WooCommerce and the MCP Adapter plugin and verify `npx wp-env start` brings up a working store
- [x] 1.3 Add Composer dev dependencies (PHPUnit, PHPStan with WordPress and WooCommerce stubs, PHPCS with WPCS) and verify `composer lint`, `composer analyse` and `composer test` run on the empty plugin
- [x] 1.4 Declare HPOS compatibility and verify the WooCommerce Features screen shows no incompatibility warning

## 2. Foundation (agent-access)

- [x] 2.1 Show an admin notice and register nothing when WooCommerce is inactive; verify with a PHPUnit test and by deactivating WooCommerce in wp-env
- [x] 2.2 Register the `store-pulse` ability category and verify with a PHPUnit test that it exists with a label and description
- [x] 2.3 Implement the shared ability base (permission check, read-only and idempotent annotations, REST and MCP metadata) and verify with PHPUnit tests for a store manager, a customer and an anonymous user
- [x] 2.4 Add a README section on requirements, permissions and connecting an MCP client, and verify the documented steps work on a fresh wp-env

## 3. Stuck orders

- [x] 3.1 Implement `store-pulse/stuck-orders` input and output schemas and verify the validation-error scenarios from the spec in PHPUnit
- [x] 3.2 Implement the query, sorting, `limit` and `total_matching` and verify every stuck-orders scenario in PHPUnit with fixture orders
- [x] 3.3 Run the stuck-orders tests with HPOS on and with legacy storage, and verify both runs pass with identical results
- [x] 3.4 Document the ability (input, output, example agent prompt, `date_modified` caveat) in the README and verify the example matches real output

## 4. Stock forecast

- [x] 4.1 Implement `store-pulse/stock-forecast` input and output schemas and verify the validation-error scenarios in PHPUnit
- [x] 4.2 Implement the sales aggregation from Analytics lookup data and verify the velocity, horizon, zero-stock, no-sales and variation scenarios in PHPUnit
- [x] 4.3 Return a clear error when Analytics lookup data is empty and verify it with a PHPUnit test
- [x] 4.4 Document the ability, the Analytics import requirement and the refunds caveat in the README and verify the example matches real output

## 5. Integration and CI

- [x] 5.1 Add a Playwright test that runs both abilities through the Abilities REST API as an administrator (success) and as a customer (permission error), and verify it passes against wp-env
- [x] 5.2 Add a Playwright test that connects to the MCP Adapter default server as an administrator and verify both abilities are discovered and execute successfully
- [x] 5.3 Add a GitHub Actions workflow running PHPCS, PHPStan, PHPUnit (HPOS on and off) and Playwright, and verify it is green on a pull request
- [x] 5.4 Record a short demo of an AI agent answering "What needs attention in my store?" through MCP and verify it is linked from the README

## Workflow follow-up

- Archive the change with `openspec archive add-store-health-abilities` after the pull request is merged.
- Verify that `openspec/specs/store-health/` contains the three new capability specs.
