# Proposal

## Why

`store-pulse/stock-forecast` has two weaknesses that show up on real stores, not on the demo store.

- **It breaks down as the catalogue grows.** It builds a full product object for every product sold in the window, and builds the stock owners a second time. On a test store with 5,000 products and 25,000 orders it took 3.2–4.1 seconds and 603 MB of memory, and over REST it failed with HTTP 500 under the site's 128 MB limit. Details are in design.md.
- **It can silently forecast from stale sales.** When WooCommerce Analytics is turned off, WooCommerce stops updating the Analytics lookup tables but keeps the old rows. Verified on WooCommerce 11.3.2: orders placed while Analytics was off never reached the tables, and the ability still returned a forecast from the old rows with no warning. An agent would then tell a store owner that stock is fine when it is not.

## What Changes

- **Faster forecast, same results.** The ability decides which products match from plain stock and sales values read in bulk, and builds product objects only for the items it returns. A prototype took 0.4 seconds on the same store with byte-identical output. All existing PHPUnit tests pass unchanged.
- **New error when Analytics is turned off.** The ability returns the error `store_pulse_analytics_disabled` with HTTP status 409 instead of a forecast. The message tells the caller to turn Analytics on. This is a behaviour change for stores that run with Analytics off: today they get a forecast, after this change they get an error.
- **README.** The new error is documented next to the existing Analytics requirement, with what to do after turning Analytics back on.

No input or output schema changes. The ability stays read-only.

## Capabilities

### New Capabilities

None.

### Modified Capabilities

- `store-health/stock-forecast`: adds one requirement, "Analytics must be turned on". No existing requirement changes. The performance work changes no requirement.

## Impact

- **Code:** `store-pulse/includes/abilities/class-stock-forecast.php` only.
- **Tests:** new PHPUnit tests for the Analytics-off error and for cases the rewrite must not get wrong that are not covered yet (a product with both kinds of variation, a trashed parent, a deleted product, stock written straight to product meta). Existing tests are not edited.
- **Docs:** README, the WooCommerce Analytics requirement under `store-pulse/stock-forecast`.
- **API:** one new error code on `store-pulse/stock-forecast`. Schemas, permissions and annotations are unchanged.
- **Dependencies:** none added.

## Out of Scope

- Changing the input or output schema, or adding fields such as a data freshness timestamp.
- Detecting gaps left after Analytics is turned back on. Orders placed while it was off can stay missing until the store owner re-imports them; the README says so, but the ability does not check for it.
- Caching forecast results between calls.
- Deducting refunds from sales.
- Any change to `store-pulse/stuck-orders`.
- Adding the existing "no Analytics data" error (`store_pulse_analytics_data_missing`) to the spec. It stays as it is.
