<?php
/**
 * Ability: store-pulse/stuck-orders.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Abilities;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Finds orders that have not changed for longer than a threshold.
 */
final class Stuck_Orders extends Abstract_Ability {

	/**
	 * Order statuses the ability can look at, without the `wc-` prefix.
	 */
	public const ALLOWED_STATUSES = array( 'pending', 'on-hold', 'processing' );

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'store-pulse/stuck-orders';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_label(): string {
		return __( 'Stuck orders', 'store-pulse' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_description(): string {
		return __( 'Lists WooCommerce orders that need attention because they have not changed for longer than a threshold (24 hours by default) while pending payment or on hold; processing orders can be included on request. Returns the oldest orders first with their total, payment method, hours since the last change and an admin link. Read-only. "Last change" is the order modification time, so any edit to an order resets it.', 'store-pulse' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_input_properties(): array {
		return array(
			'older_than_hours' => array(
				'type'        => 'integer',
				'description' => __( 'Return orders whose last change is older than this many hours.', 'store-pulse' ),
				'minimum'     => 1,
				'maximum'     => 720,
				'default'     => 24,
			),
			'statuses'         => array(
				'type'        => 'array',
				'description' => __( 'Order statuses to check.', 'store-pulse' ),
				'items'       => array(
					'type' => 'string',
					'enum' => self::ALLOWED_STATUSES,
				),
				'minItems'    => 1,
				'uniqueItems' => true,
				'default'     => array( 'pending', 'on-hold' ),
			),
			'limit'            => array(
				'type'        => 'integer',
				'description' => __( 'Maximum number of orders to return.', 'store-pulse' ),
				'minimum'     => 1,
				'maximum'     => 100,
				'default'     => 20,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_output_schema(): array {
		return array(
			'type'                 => 'object',
			'required'             => array( 'orders', 'total_matching' ),
			'additionalProperties' => false,
			'properties'           => array(
				'orders'         => array(
					'type'        => 'array',
					'description' => __( 'Stuck orders, the one that has waited longest first.', 'store-pulse' ),
					'items'       => array(
						'type'                 => 'object',
						'required'             => array( 'id', 'number', 'status', 'total', 'currency', 'payment_method_title', 'last_modified_gmt', 'hours_since_update', 'edit_url' ),
						'additionalProperties' => false,
						'properties'           => array(
							'id'                   => array(
								'type'        => 'integer',
								'description' => __( 'Order ID.', 'store-pulse' ),
							),
							'number'               => array(
								'type'        => 'string',
								'description' => __( 'Order number shown to the customer and in the admin.', 'store-pulse' ),
							),
							'status'               => array(
								'type'        => 'string',
								'description' => __( 'Order status without the "wc-" prefix.', 'store-pulse' ),
								'enum'        => self::ALLOWED_STATUSES,
							),
							'total'                => array(
								'type'        => 'string',
								'description' => __( 'Order total as a decimal string in the order currency.', 'store-pulse' ),
							),
							'currency'             => array(
								'type'        => 'string',
								'description' => __( 'ISO 4217 currency code of the order.', 'store-pulse' ),
							),
							'payment_method_title' => array(
								'type'        => 'string',
								'description' => __( 'Payment method as shown to the customer; empty when none was chosen.', 'store-pulse' ),
							),
							'last_modified_gmt'    => array(
								'type'        => 'string',
								'format'      => 'date-time',
								'description' => __( 'Time of the last change to the order, ISO 8601 in UTC.', 'store-pulse' ),
							),
							'hours_since_update'   => array(
								'type'        => 'integer',
								'description' => __( 'Whole hours since the last change to the order.', 'store-pulse' ),
							),
							'edit_url'             => array(
								'type'        => 'string',
								'format'      => 'uri',
								'description' => __( 'Link to the order in the WordPress admin.', 'store-pulse' ),
							),
						),
					),
				),
				'total_matching' => array(
					'type'        => 'integer',
					'description' => __( 'Number of orders that match the filters, which can be more than the number returned.', 'store-pulse' ),
				),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $input Validated input with defaults applied.
	 * @return array<string, mixed>
	 */
	protected function run( array $input ) {
		$now = time();

		// wc_get_orders() is storage-agnostic, so HPOS and legacy storage return the same orders.
		$results = wc_get_orders(
			array(
				'type'          => 'shop_order',
				'status'        => array_map(
					static fn( string $status ): string => 'wc-' . $status,
					$input['statuses']
				),
				'date_modified' => '<' . ( $now - $input['older_than_hours'] * HOUR_IN_SECONDS ),
				'orderby'       => array(
					'modified' => 'ASC',
					'ID'       => 'ASC',
				),
				'limit'         => $input['limit'],
				'paginate'      => true,
			)
		);

		// With `paginate` the result is an object holding one page of orders and the full count.
		$found = is_object( $results ) ? $results->orders : $results;
		$total = is_object( $results ) ? (int) $results->total : count( $results );

		$orders = array();
		foreach ( $found as $order ) {
			$modified = $order instanceof WC_Order ? $order->get_date_modified() : null;

			if ( null !== $modified ) {
				$orders[] = $this->format_order( $order, $modified->getTimestamp(), $now );
			}
		}

		return array(
			'orders'         => $orders,
			'total_matching' => $total,
		);
	}

	/**
	 * Builds the result item for one order.
	 *
	 * @param WC_Order $order    Order to describe.
	 * @param int      $modified Unix timestamp of the last change to the order.
	 * @param int      $now      Current Unix timestamp.
	 * @return array<string, mixed>
	 */
	private function format_order( WC_Order $order, int $modified, int $now ): array {
		return array(
			'id'                   => $order->get_id(),
			'number'               => (string) $order->get_order_number(),
			'status'               => $order->get_status(),
			'total'                => wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
			'currency'             => $order->get_currency(),
			'payment_method_title' => $order->get_payment_method_title(),
			'last_modified_gmt'    => gmdate( 'Y-m-d\TH:i:s\Z', $modified ),
			'hours_since_update'   => (int) floor( ( $now - $modified ) / HOUR_IN_SECONDS ),
			'edit_url'             => $order->get_edit_order_url(),
		);
	}
}
