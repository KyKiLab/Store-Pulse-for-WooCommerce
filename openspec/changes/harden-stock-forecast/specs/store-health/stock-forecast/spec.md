# Spec Delta

## ADDED Requirements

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
