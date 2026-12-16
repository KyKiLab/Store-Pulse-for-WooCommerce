# Proposal

## Why

WooCommerce core already exposes product and order CRUD to AI agents through the Abilities API, but an agent still cannot answer the questions a store owner asks first: which orders are stuck, and which products will run out soon. Answering them today means pulling raw lists and doing the analysis by hand or in the prompt, which is slow, token-heavy and error-prone.

## What Changes

- New plugin **Store Pulse for WooCommerce** with a shared foundation for read-only, business-level abilities.
- New ability `store-pulse/stuck-orders`: orders that have not changed for longer than a threshold, in statuses that need action.
- New ability `store-pulse/stock-forecast`: stock-managed products that will run out within a horizon, based on recent sales velocity.
- Both abilities are discoverable and executable by AI agents through the WordPress MCP Adapter, and through the Abilities REST API without it.
- Access is limited to users who can manage WooCommerce; the abilities never modify store data.

Out of scope for this change:

- Failed payments and subscription renewal failures (next change).
- React admin dashboard and client-side abilities (later change).
- AI digest through the WP AI Client (later change).
- Any write action (status changes, notes, stock updates).
- Deducting refunds from sales velocity.

## Capabilities

### New Capabilities

- `store-health/agent-access`: how Store Pulse abilities are grouped, protected, marked read-only and exposed to AI agents, and how the plugin behaves when WooCommerce is missing.
- `store-health/stuck-orders`: finding orders that need attention because they have not moved for too long.
- `store-health/stock-forecast`: predicting which stock-managed products will run out within a given number of days.

### Modified Capabilities

None.

## Impact

- New plugin code; no changes to WooCommerce or WordPress core.
- Dependencies: WordPress 7.0+, WooCommerce 10.9+, PHP 8.1+; the MCP Adapter plugin is optional.
- Reads orders and WooCommerce Analytics product lookup data; no new tables, no writes.
- Development tooling: wp-env, Composer (PHPUnit, PHPStan, PHPCS with WPCS), Playwright, GitHub Actions.
