# store-health/agent-access Specification

## Purpose

Defines how Store Pulse abilities are grouped, protected, marked as read-only and made available to AI agents, so agents can use them safely on a live store.

## Requirements

### Requirement: Abilities are grouped in one category
The plugin SHALL register all of its abilities under a single ability category named `store-pulse`, with a human-readable label and description.

#### Scenario: Agent lists abilities by category
- **WHEN** an agent or client lists registered abilities
- **THEN** every Store Pulse ability appears with the category `store-pulse`
- **AND** the category has a non-empty label and description

### Requirement: Only store managers can run abilities
Every Store Pulse ability SHALL run only for users who have the `manage_woocommerce` capability; any other caller SHALL receive a permission error and no store data.

#### Scenario: Store manager runs an ability
- **WHEN** a user with `manage_woocommerce` runs `store-pulse/stuck-orders`
- **THEN** the ability returns its result

#### Scenario: Customer tries to run an ability
- **WHEN** a logged-in user without `manage_woocommerce` runs any Store Pulse ability
- **THEN** the call is rejected with a permission error
- **AND** the response contains no order or product data

#### Scenario: Anonymous request
- **WHEN** an unauthenticated request runs any Store Pulse ability
- **THEN** the call is rejected with a permission error

### Requirement: Abilities are read-only
Every Store Pulse ability SHALL be annotated as read-only and idempotent and SHALL NOT create, update or delete any store data.

#### Scenario: Running an ability does not change data
- **GIVEN** a store with orders and products
- **WHEN** any Store Pulse ability runs
- **THEN** no order, product, stock level or option is changed

#### Scenario: Agent reads the annotations
- **WHEN** an agent reads the metadata of a Store Pulse ability
- **THEN** it is marked read-only and idempotent

### Requirement: Abilities are available to AI agents through MCP
When the WordPress MCP Adapter plugin is active, every Store Pulse ability SHALL be discoverable and executable through the adapter's default MCP server.

#### Scenario: Agent discovers abilities over MCP
- **GIVEN** the MCP Adapter plugin is active
- **WHEN** an MCP client authenticated as a store manager asks the default server to discover abilities
- **THEN** `store-pulse/stuck-orders` and `store-pulse/stock-forecast` are listed

#### Scenario: Plugin works without the MCP Adapter
- **GIVEN** the MCP Adapter plugin is not active
- **WHEN** a store manager runs a Store Pulse ability through the Abilities REST API
- **THEN** the ability returns its result

### Requirement: Invalid input is rejected with a clear error
Every Store Pulse ability SHALL validate its input against its published input schema and SHALL return a validation error that names the invalid field when input is invalid.

#### Scenario: Out-of-range value
- **WHEN** a store manager runs `store-pulse/stuck-orders` with `older_than_hours` set to 0
- **THEN** the call fails with a validation error that names `older_than_hours`

### Requirement: Plugin requires WooCommerce
The plugin SHALL register no abilities when WooCommerce is not active and SHALL show administrators a notice explaining that WooCommerce is required.

#### Scenario: WooCommerce is inactive
- **GIVEN** WooCommerce is deactivated
- **WHEN** an administrator opens the WordPress admin
- **THEN** a notice says Store Pulse requires WooCommerce
- **AND** no `store-pulse/*` abilities are registered

### Requirement: Works with both order storage modes
The plugin SHALL declare compatibility with WooCommerce High-Performance Order Storage and SHALL return the same results whether HPOS or legacy post storage is enabled.

#### Scenario: Same store, different storage
- **GIVEN** the same set of orders
- **WHEN** `store-pulse/stuck-orders` runs once with HPOS enabled and once with legacy storage
- **THEN** both runs return the same orders in the same order
