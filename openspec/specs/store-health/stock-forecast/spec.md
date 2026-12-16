# store-health/stock-forecast Specification

## Purpose

Lets store managers and AI agents see which stock-managed products will run out soon, based on how fast they actually sell, so restocking can start before items go out of stock.

## Requirements

### Requirement: Forecast days of stock left
The ability `store-pulse/stock-forecast` SHALL, for each stock-managed product or variation, compute average daily units sold over the last `window_days` days and estimate days of stock left as current stock divided by that average.

#### Scenario: Fast-selling product
- **GIVEN** a product with 20 units in stock that sold 60 units in the last 30 days
- **WHEN** a store manager runs the ability with default input
- **THEN** the product is returned with `avg_daily_sales` 2.00 and `days_left` 10.0

### Requirement: Only products that run out within the horizon
The ability SHALL return only products whose `days_left` is less than or equal to `horizon_days`, and products with zero or negative stock SHALL be returned with `days_left` 0.

#### Scenario: Product outside the horizon
- **GIVEN** a product with 100 units in stock that sells 1 unit per day
- **WHEN** the ability runs with `horizon_days` set to 14
- **THEN** the product is not returned

#### Scenario: Already out of stock
- **GIVEN** a stock-managed product with 0 units that sold in the window
- **WHEN** the ability runs
- **THEN** the product is returned with `days_left` 0

### Requirement: Products without sales are skipped
The ability SHALL NOT return products with no units sold in the window, because their days of stock left cannot be estimated.

#### Scenario: Slow product with low stock
- **GIVEN** a product with 2 units in stock and no sales in the last 30 days
- **WHEN** the ability runs
- **THEN** the product is not returned

### Requirement: What counts as a sale
The ability SHALL count units from orders in `processing` and `completed` status created within the window, and SHALL ignore products and variations that do not manage stock.

#### Scenario: Unpaid order is ignored
- **GIVEN** a product whose only sales in the window are in a `pending` order
- **WHEN** the ability runs
- **THEN** the product is not returned

#### Scenario: Variation stock
- **GIVEN** a variable product whose variations manage their own stock
- **WHEN** the ability runs
- **THEN** each qualifying variation is returned as its own item with its `parent_id`

### Requirement: Input limits
The ability SHALL accept `window_days` from 7 to 90 (default 30), `horizon_days` from 1 to 90 (default 14) and `limit` from 1 to 100 (default 20).

#### Scenario: Window too short
- **WHEN** the ability runs with `window_days` set to 3
- **THEN** the call fails with a validation error that names `window_days`

### Requirement: Result shape and order
Each item SHALL include product ID, parent ID, SKU, name, stock quantity, average daily sales to 2 decimals, days left to 1 decimal and an admin edit URL; items SHALL be sorted by `days_left`, lowest first, and the result SHALL include `total_matching`.

#### Scenario: Agent reads the forecast
- **WHEN** the ability returns products
- **THEN** each item has `product_id`, `parent_id`, `sku`, `name`, `stock_quantity`, `avg_daily_sales`, `days_left` and `edit_url`
- **AND** the item with the lowest `days_left` is first

### Requirement: Analytics must be turned on
The ability SHALL NOT return a forecast while WooCommerce Analytics is turned off, because WooCommerce then stops recording new sales in the data the forecast reads. It SHALL fail with the error code `store_pulse_analytics_disabled` and HTTP status 409, and the error message SHALL tell the caller to turn WooCommerce Analytics on.

#### Scenario: Analytics turned off while old sales data remains
- **GIVEN** a store whose Analytics data holds sales from before Analytics was turned off
- **AND** WooCommerce Analytics is turned off (the option `woocommerce_analytics_enabled` is `no`)
- **WHEN** a store manager runs the ability
- **THEN** the call fails with the error code `store_pulse_analytics_disabled`
- **AND** no products are returned

#### Scenario: Analytics turned off on a store with no sales data
- **GIVEN** WooCommerce Analytics is turned off
- **AND** Analytics holds no sales data at all
- **WHEN** a store manager runs the ability
- **THEN** the call fails with the error code `store_pulse_analytics_disabled`

#### Scenario: Error over the REST API
- **GIVEN** WooCommerce Analytics is turned off
- **WHEN** a store manager runs the ability through the Abilities REST API
- **THEN** the response has HTTP status 409 and the error code `store_pulse_analytics_disabled`
- **AND** the message says that WooCommerce Analytics must be turned on

#### Scenario: Analytics turned back on
- **GIVEN** a store where WooCommerce Analytics was turned off and is turned on again
- **WHEN** a store manager runs the ability
- **THEN** the call returns a forecast and no `store_pulse_analytics_disabled` error
