# Design

## Context

See proposal.md for motivation. The plugin starts from an empty repository. WordPress 7.0 ships the server-side Abilities API (since 6.9) and WooCommerce 10.9+ registers its own canonical product and order abilities, so Store Pulse only adds cross-entity insights. The MCP Adapter plugin turns abilities marked as public for MCP into tools behind its default server.

## Goals / Non-Goals

**Goals:**
- A small, testable foundation that later abilities (failed payments, renewals) reuse without copying permission and metadata code.
- Correct results on both HPOS and legacy order storage.
- Fast enough for catalogues of tens of thousands of products.

**Non-Goals:**
- Caching results between calls (add later if profiling shows a need).
- Multisite-specific behaviour.

## Decisions

**1. One ability class per insight, one shared base.**
A base class owns the category, the `manage_woocommerce` permission check, read-only and idempotent annotations, `show_in_rest` and `mcp.public` metadata. Each ability class only declares its schema and `execute` logic. Alternative: plain closures in one file; rejected because the next change adds two more abilities and the shared rules would drift.

**2. Register on the Abilities API hooks, after WooCommerce has loaded.**
Category on `wp_abilities_api_categories_init`, abilities on `wp_abilities_api_init`, both only when WooCommerce is active. Alternative: register on `init`; rejected because the Abilities API expects its own hooks.

**3. Stuck orders: `wc_get_orders()` with `date_modified` and status filters.**
It is storage-agnostic, so HPOS and legacy return the same data. "Last change" uses the order's modified date because WooCommerce stores no dedicated status-change timestamp. Alternative: direct SQL per storage mode; rejected as two code paths to test for no real gain at MVP size.

**4. Stock forecast: aggregate units from the Analytics product lookup table.**
One grouped query over `wc_order_product_lookup` joined with order stats for status and date gives units per product/variation in the window. It is storage-agnostic and fast. Alternative: loop over orders and line items with `wc_get_orders()`; rejected because it does not scale to large stores.

**5. Thin REST and MCP layer.**
No custom REST routes: the Abilities REST API and the MCP Adapter serve the abilities from their metadata.

## Risks / Trade-offs

- [Analytics lookup data may be missing or behind, e.g. on stores that never imported historical data] → document `wp wc analytics import` (or the admin "Import historical data" action) in the README; detect an empty lookup table and return a clear error instead of an empty forecast.
- [`date_modified` changes on any edit, not only status changes, so an edited-but-stuck order may be missed] → accepted for MVP and documented; revisit if a status-history source becomes available.
- [Refunds are not deducted, so velocity can be overstated] → stated as out of scope in the proposal; candidate for a later change.
- [WooCommerce MCP is still a developer preview and its exposure rules may change] → rely only on the shared `mcp.public` metadata and cover discovery with an end-to-end test that will fail loudly if the contract changes.
