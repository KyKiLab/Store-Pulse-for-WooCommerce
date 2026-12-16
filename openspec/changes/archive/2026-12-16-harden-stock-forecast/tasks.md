# Tasks

## 1. Error when Analytics is turned off

- [x] 1.1 Add PHPUnit tests for the four scenarios in the spec delta (off with old sales data, off with no sales data, HTTP 409 over the REST API, turned back on) and for Analytics disabled through the `woocommerce_admin_disabled` filter, and verify the new tests fail on the current code because no error is returned
- [x] 1.2 Return `store_pulse_analytics_disabled` (HTTP 409) before the data check when WooCommerce reports Analytics as off, update the ability description, and verify the new tests and every existing test pass with `composer test` (HPOS, legacy storage, without WooCommerce)
- [x] 1.3 Run `composer test` against WooCommerce 10.9.5 through a temporary `.wp-env.override.json` and verify it passes; if the feature check behaves differently there, apply the fallback from design decision 3 and verify again
- [x] 1.4 Check the menu path of the Analytics setting in the wp-env admin, document the error in the README next to the existing Analytics requirement (what it means, how to turn Analytics on, when to re-import), and verify by turning Analytics off in wp-env that a REST call returns the documented status, code and message, and that turning it back on returns a forecast

## 2. Faster forecast with identical results

- [x] 2.1 Add PHPUnit tests that pin behaviour not covered yet: a variable product with one variation that manages its own stock and others that share the parent's, a variation whose parent is in the trash, a sold product that was later deleted permanently, stock written straight to the `_stock` meta, and duplicate `_stock` meta rows; verify they pass on the current code before it is changed
- [x] 2.2 Add a PHPUnit test that runs the ability with more matching products than `limit` and counts product loads, and verify it fails on the current code because every sold product is loaded
- [x] 2.3 Rewrite the forecast as in design decisions 1 and 2 (decide from stored values read in bulk, build product objects only for returned items) and verify with `composer test` that all tests pass on HPOS and legacy storage, with `git diff` showing no change to any existing test method, and that `composer lint` and `composer analyse` are clean
- [x] 2.4 Load the benchmark store (5,000 products, 25,000 orders) in wp-env and verify three things: the result checksum equals the old code's for default input and for the four other inputs listed in design.md; default input takes under 2 seconds in a fresh PHP process; a REST call returns HTTP 200 under the 128 MB limit. Record the measured numbers in design.md
- [x] 2.5 Update the `store-pulse/stock-forecast` section of the README with the measured scale (catalogue size, time) and verify the sentence matches the numbers recorded in 2.4

## 3. Integration

- [x] 3.1 Reset wp-env to the demo store (destroy, start, `npm run seed`), then run `composer lint`, `composer analyse`, `composer test` and `npm run test:e2e` and verify all four pass
- [x] 3.2 Run `openspec validate harden-stock-forecast --strict`, push the branch, open a pull request and verify every CI job is green

## Workflow follow-up

- After the pull request is merged, archive the change with `openspec archive harden-stock-forecast` in a follow-up pull request.
- Verify that `openspec/specs/store-health/stock-forecast/spec.md` contains the requirement "Analytics must be turned on".
