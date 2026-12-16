# store-health/stuck-orders Specification

## Purpose

Lets store managers and AI agents find orders that need action because they have not moved for longer than expected, without paging through raw order lists.

## Requirements

### Requirement: Find orders that have not changed for too long
The ability `store-pulse/stuck-orders` SHALL return orders in the requested statuses whose last modification is older than `older_than_hours` hours.

#### Scenario: Default call
- **GIVEN** an order in `pending` last modified 30 hours ago and an order in `pending` last modified 2 hours ago
- **WHEN** a store manager runs `store-pulse/stuck-orders` with no input
- **THEN** the result contains the 30-hour-old order
- **AND** the result does not contain the 2-hour-old order

#### Scenario: Custom threshold
- **GIVEN** an order in `on-hold` last modified 5 hours ago
- **WHEN** a store manager runs the ability with `older_than_hours` set to 4
- **THEN** the result contains that order

### Requirement: Status filter
The ability SHALL accept a `statuses` input limited to `pending`, `on-hold` and `processing`, defaulting to `pending` and `on-hold`, and SHALL ignore orders in any other status.

#### Scenario: Processing orders are opt-in
- **GIVEN** a `processing` order last modified 3 days ago
- **WHEN** the ability runs with default input
- **THEN** the order is not returned
- **WHEN** the ability runs with `statuses` set to `["processing"]`
- **THEN** the order is returned

#### Scenario: Unsupported status
- **WHEN** the ability runs with `statuses` set to `["completed"]`
- **THEN** the call fails with a validation error that names `statuses`

### Requirement: Input limits
The ability SHALL accept `older_than_hours` as an integer from 1 to 720 (default 24) and `limit` as an integer from 1 to 100 (default 20).

#### Scenario: Limit caps the result
- **GIVEN** 30 orders that match the filters
- **WHEN** the ability runs with `limit` set to 10
- **THEN** exactly 10 orders are returned
- **AND** `total_matching` is 30

### Requirement: Result shape
Each returned order SHALL include its ID, order number, status, total, currency, payment method title, last modified time in ISO 8601 UTC, whole hours since last change and an admin edit URL; the result SHALL also include `total_matching`.

#### Scenario: Agent reads one order
- **WHEN** the ability returns an order
- **THEN** the order object has `id`, `number`, `status`, `total`, `currency`, `payment_method_title`, `last_modified_gmt`, `hours_since_update` and `edit_url`

### Requirement: Oldest first
The ability SHALL sort returned orders by last modification time, oldest first.

#### Scenario: Two stuck orders
- **GIVEN** stuck orders last modified 50 and 30 hours ago
- **WHEN** the ability runs
- **THEN** the 50-hour-old order is listed first

### Requirement: Empty result is not an error
The ability SHALL return an empty list and `total_matching` of 0 when no orders match.

#### Scenario: Healthy store
- **GIVEN** no orders match the filters
- **WHEN** the ability runs
- **THEN** it succeeds with an empty `orders` list and `total_matching` 0
