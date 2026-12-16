# Design

## Context

See proposal.md for motivation. This document records what was measured, what was verified in wp-env, and the decisions that follow.

`Stock_Forecast` today works in three steps:

1. One grouped SQL query over the Analytics tables returns units sold per product or variation in the window.
2. For every sold item it primes the post and meta caches, builds a `WC_Product` object and asks it whether it manages stock and which product owns that stock. A variation that shares its parent's stock rolls up to the parent.
3. For every stock owner it builds a `WC_Product` object again, reads the stock, computes days left, filters by horizon, sorts and cuts to `limit`.

So the work and the memory grow with the number of products sold in the window, not with the number of items returned.

### Measurement: large catalogue

Environment: wp-env on Docker 28.3.2, Apple M4 Pro, PHP 8.3.37, MariaDB 12.3.4, WordPress 7.0, WooCommerce 11.3.2, HPOS on.

Data, generated with WC Smooth Generator 1.3.0 and imported with WooCommerce's own historical import:

| | |
| --- | --- |
| Products | 5,004, plus 12,495 variations |
| Products and variations that manage stock | 7,671 |
| Orders | 24,847, of which 24,843 completed, all dated in the last four weeks |
| Rows in `wc_order_product_lookup` | 137,150 |
| Distinct products and variations sold in the default 30-day window | 12,485 |
| Items matching the default forecast (`total_matching`) | 3,439 |

The number of matches is unusually high because the generated orders reduced stock, leaving many products at or below zero. That makes this a hard case for the forecast, which is useful for a benchmark.

Timings are for default input, each run in a fresh PHP process so no object cache is carried over. They were taken through WP-CLI with the PHP memory limit raised to 4 GB, because the current code cannot finish under a normal limit. Peak memory before the ability starts is 123 MB (WP-CLI plus WooCommerce bootstrap).

| Variant | Time | SQL queries | Peak memory |
| --- | --- | --- | --- |
| Current code | 3.2–4.1 s | 4,699 | 603 MB |
| A. Same logic, each product built once | 2.7–3.7 s | 10 | 601 MB |
| B. Pre-filter in SQL through `wc_product_meta_lookup`, then build an object for every candidate | 1.0 s | 10 | 261 MB |
| C. Pre-filter in SQL through product meta, then build an object for every candidate | 1.5 s | 10 | 261 MB |
| D. Decide everything from `wc_product_meta_lookup`, build objects only for returned items | 0.12–0.15 s | 6 | 135 MB |
| **E. Decide everything from stored product meta, build objects only for returned items** | **0.40–0.44 s** | **7** | **129 MB** |

The aggregation query alone takes 0.09–0.13 s.

Variants A to E are scratch prototypes run outside the repository. All of them returned output byte-identical to the current code (same MD5 of the JSON result) for default input. D and E were also identical for four other inputs covering `window_days` 7, 14, 30 and 90, `horizon_days` 1, 7, 30 and 90, and `limit` 1, 50 and 100.

Two findings:

- **The current code is over the 2-second target**, so the work must be reduced.
- **Memory is the bigger problem.** Through the Abilities REST API, where this wp-env site has a 128 MB PHP limit, the current code failed with HTTP 500 ("Allowed memory size exhausted") on 3 of 3 calls. Building each product once (variant A) fixes neither time nor memory, and pre-filtering alone (B, C) still builds thousands of objects that are then thrown away by `limit`.

### Verification: Analytics turned off

Tested on WooCommerce 11.3.2 by setting `woocommerce_analytics_enabled` to `no`, creating completed orders, running every queued Analytics action and reading the lookup tables.

| Case | Result |
| --- | --- |
| Control: Analytics on, order created, queue run | Order appears in `wc_order_stats` and `wc_order_product_lookup` |
| Analytics off, import mode "Scheduled" | Order never appears; old rows stay |
| Analytics off, import mode "Immediately" | Order never appears; old rows stay |
| Ability called while Analytics is off | Returns a forecast from the old rows, no error |
| Analytics back on, a scheduled import batch runs afterwards | The batch imported the orders placed while Analytics was off |
| Analytics back on, import mode "Immediately", no batch queued | The order placed while Analytics was off was still missing after the queue ran; an order placed afterwards was imported |

Cause, from the WooCommerce source: the Analytics import hooks are attached at startup only when Analytics is enabled (`FeaturePlugin::includes()` calls `ReportsSync::init()` behind that check). WooCommerce 10.9.5 has the same gate in the same place. On 11.3.2, Analytics also counts as off when the legacy filters `woocommerce_admin_disabled` or `woocommerce_admin_features` disable it; the same startup check covers those.

So the tables do stop updating, and the new requirement in the spec delta applies.

### Result after implementation

Same store, same method as the first table. The REST calls ran under the site's 128 MB PHP limit.

| | Before | After |
| --- | --- | --- |
| Time, default input, fresh PHP process | 3.2–4.1 s | 0.42–0.58 s |
| SQL queries | 4,699 | 8 |
| Peak memory (123 MB before the ability starts) | 603 MB | 137 MB |
| REST call, default input | HTTP 500, memory exhausted | HTTP 200 in 0.48–0.53 s after a first call of 1.3 s |
| Product objects built | One per product sold in the window, then one more per stock owner | 20, one per returned item |

The old class, taken from `main`, and the new class were run in the same PHP process on the benchmark store for default input and for the four other inputs listed above. The full results were strictly equal (`===`) in all five cases.

## Goals / Non-Goals

**Goals:**

- Default-input forecast on the benchmark store in under 2 seconds, with memory that does not grow with the number of products sold.
- A successful REST call on the benchmark store under the site's 128 MB limit.
- Output identical to the current code for the same stored data.
- A clear error instead of a forecast while Analytics is turned off.

**Non-Goals:**

- Speeding up the aggregation query itself. At 0.1 s it is not the bottleneck.
- Honouring third-party filters on product getters when deciding which products match (see Risks).
- Verifying that the Analytics data is complete after Analytics is turned back on.

## Decisions

### 1. Decide from scalar rows, build product objects only for returned items

The ability will read, per sold item, only what the decision needs: post type, status, parent, whether stock is managed, and the stock quantity. It groups units by stock owner, computes days left, filters, sorts and counts `total_matching` on those plain values. Only then does it build `WC_Product` objects, for at most `limit` items (100 at most), to get the SKU, the name and the parent ID. Each of those products is built once.

Why: this is the only variant family (D, E) that removes both the time and the memory problem. The rules it has to reproduce are few and stable in WooCommerce:

- Nothing is forecast when the store-wide option `woocommerce_manage_stock` is not `yes`.
- An item owns its stock when its own `_manage_stock` is `yes`.
- A variation whose own `_manage_stock` is not `yes` shares its parent's stock when the parent's `_manage_stock` is `yes`. Its units are added to the parent's.
- An owner is skipped when it, or its parent, is in the trash, or when the post no longer exists or is not a product.
- Stock is read the way WooCommerce reads it: an empty value is no stock, anything else goes through `wc_stock_amount()`. The stock-management flag goes through `wc_string_to_bool()`.
- A variation whose parent is missing or is not a product is skipped, because WooCommerce refuses to load it.
- When a product has repeated `_manage_stock` or `_stock` meta rows, the row with the lowest meta ID is used, which is the one WordPress hands to WooCommerce.

Alternative considered: keep the object-based logic and only pre-filter (B, C). Rejected: 1.0–1.5 s and 261 MB on the benchmark, and the cost still grows with the number of matches.

### 2. Read stored product meta, not `wc_product_meta_lookup` (variant E)

The decision data comes from the `_manage_stock` and `_stock` post meta, in two reads: one joined to the aggregated sales for the sold items, and one for their parents.

Why: these are the values a `WC_Product` object itself reads, so the result matches the current code by construction. `wc_product_meta_lookup` is a derived copy. WooCommerce keeps it current on product saves and stock changes made through its own API, but an integration that writes `_stock` directly leaves it stale, and the forecast would then be wrong without any sign of it. This change exists to remove silent wrong answers, so the 0.3 s that the lookup table would save is not worth that risk. Both variants are far below the 2-second target.

Alternative considered: `wc_product_meta_lookup` (variant D), which was suggested as an example when this change was requested. It is about three times faster here (0.13 s against 0.42 s) and one query shorter. It remains a drop-in replacement for the two reads if profiling on a real store ever shows they matter. **This is the one place where the design departs from that suggestion, so it needs the reviewer's agreement.**

### 3. Detect "Analytics turned off" with WooCommerce's feature check

The ability asks `FeaturesUtil::feature_is_enabled( 'analytics' )`, a public WooCommerce utility the plugin already uses for the HPOS declaration. Verified on 11.3.2: it returns false when the option `woocommerce_analytics_enabled` is `no` and when either legacy filter disables Analytics, and it reflects a change within the same request.

Why not read the option directly: the option is only one of the ways Analytics can be off. The feature check follows the same rule WooCommerce uses to decide whether to attach the import hooks.

Confirmed during implementation on WooCommerce 10.9.5, the minimum supported version: the call follows the option there too, but it ignores the `woocommerce_admin_disabled` filter, although 10.9.5 turns Analytics off for that filter. The ability therefore also applies that filter itself after the feature check. With that addition the test suite passes on both 10.9.5 and 11.3.2.

### 4. The "turned off" check runs first

Order of checks in the ability: permission (unchanged, handled by the base class), Analytics turned off, Analytics data missing, forecast. A store with Analytics off and empty tables gets `store_pulse_analytics_disabled`, because turning Analytics on is the first thing its owner has to do.

### 5. Error message and ability description

The error message names the fix: turn on "WooCommerce Analytics" under WooCommerce > Settings > Advanced > Features, and re-import under Analytics > Settings > Import historical data if orders were placed while it was off. The exact menu path will be checked in the wp-env admin before it is written into the message and the README.

The ability description, which agents read, changes its last sentence from "Needs WooCommerce Analytics data." to say that WooCommerce Analytics must be turned on and hold data. Schemas do not change.

## Risks / Trade-offs

- [A third-party plugin filters `woocommerce_product_get_manage_stock` or `woocommerce_product_get_stock_quantity`] → The current code honours such filters for every product; the new code reads stored values and would ignore them when deciding which products match. No such filter is known in WooCommerce core. Accepted and stated here; the alternative costs the full 3 seconds and 600 MB.
- [Product data not stored as post meta] → WooCommerce core stores products only as posts with meta. A site with a custom product data store would get no matches. Accepted; `wc_product_meta_lookup` has the same limitation.
- [Duplicate `_manage_stock` or `_stock` meta rows on one product] → The read keeps one row per product, so units are never counted twice. Covered by a test.
- [Stores running with Analytics off start getting an error] → Intended. The message says what to do, and the README explains it.
- [A large `IN (...)` list for parent products] → Parent IDs are read in chunks of 5,000.
- [Reproducing WooCommerce rules in SQL and PHP can drift from core] → The existing forecast tests run unchanged against the new code, and new tests pin the cases above (mixed variations, trashed parent, deleted product, stock written straight to meta, duplicate meta rows). The benchmark store result is compared with the old code's result by checksum before the change is merged.

## Migration Plan

No data migration. The change ships as a normal plugin update. Rollback is reverting the pull request.

## Open Questions

- Should a later change add a Playwright test for the Analytics-off error? It would have to switch a site-wide setting off and on during the end-to-end run. This change covers the REST path in PHPUnit instead.
