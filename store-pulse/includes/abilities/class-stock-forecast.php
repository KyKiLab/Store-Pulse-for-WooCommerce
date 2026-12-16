<?php
/**
 * Ability: store-pulse/stock-forecast.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Abilities;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use WC_Product;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Predicts which stock-managed products will run out soon, based on recent sales.
 */
final class Stock_Forecast extends Abstract_Ability {

	/**
	 * Order statuses whose items count as sold, as stored in the Analytics tables.
	 */
	private const SALE_STATUSES = array( 'wc-processing', 'wc-completed' );

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return 'store-pulse/stock-forecast';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_label(): string {
		return __( 'Stock forecast', 'store-pulse' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_description(): string {
		return __( 'Lists stock-managed WooCommerce products and variations that will run out of stock within a horizon (14 days by default), based on average daily units sold in processing and completed orders over a recent window (30 days by default). Returns the items that run out soonest first with their stock, sales velocity, estimated days of stock left and an admin link. Read-only. Products with no sales in the window are skipped, and refunds are not deducted from sales. Needs WooCommerce Analytics to be turned on and to hold sales data.', 'store-pulse' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_input_properties(): array {
		return array(
			'window_days'  => array(
				'type'        => 'integer',
				'description' => __( 'Number of past days of sales used to compute average daily sales.', 'store-pulse' ),
				'minimum'     => 7,
				'maximum'     => 90,
				'default'     => 30,
			),
			'horizon_days' => array(
				'type'        => 'integer',
				'description' => __( 'Return products estimated to run out within this many days.', 'store-pulse' ),
				'minimum'     => 1,
				'maximum'     => 90,
				'default'     => 14,
			),
			'limit'        => array(
				'type'        => 'integer',
				'description' => __( 'Maximum number of products to return.', 'store-pulse' ),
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
			'required'             => array( 'products', 'total_matching' ),
			'additionalProperties' => false,
			'properties'           => array(
				'products'       => array(
					'type'        => 'array',
					'description' => __( 'Products and variations that will run out within the horizon, the one that runs out soonest first.', 'store-pulse' ),
					'items'       => array(
						'type'                 => 'object',
						'required'             => array( 'product_id', 'parent_id', 'sku', 'name', 'stock_quantity', 'avg_daily_sales', 'days_left', 'edit_url' ),
						'additionalProperties' => false,
						'properties'           => array(
							'product_id'      => array(
								'type'        => 'integer',
								'description' => __( 'ID of the product or variation whose stock is tracked.', 'store-pulse' ),
							),
							'parent_id'       => array(
								'type'        => 'integer',
								'description' => __( 'ID of the parent variable product for a variation, otherwise 0.', 'store-pulse' ),
							),
							'sku'             => array(
								'type'        => 'string',
								'description' => __( 'SKU; empty when the product has none.', 'store-pulse' ),
							),
							'name'            => array(
								'type'        => 'string',
								'description' => __( 'Product name; a variation includes its attributes.', 'store-pulse' ),
							),
							'stock_quantity'  => array(
								'type'        => 'number',
								'description' => __( 'Units currently in stock; negative when the product is on backorder.', 'store-pulse' ),
							),
							'avg_daily_sales' => array(
								'type'        => 'number',
								'description' => __( 'Average units sold per day over the window, to 2 decimals.', 'store-pulse' ),
							),
							'days_left'       => array(
								'type'        => 'number',
								'description' => __( 'Estimated days until stock runs out, to 1 decimal; 0 when already out of stock.', 'store-pulse' ),
							),
							'edit_url'        => array(
								'type'        => 'string',
								'format'      => 'uri',
								'description' => __( 'Link to the product in the WordPress admin; a variation links to its parent product.', 'store-pulse' ),
							),
						),
					),
				),
				'total_matching' => array(
					'type'        => 'integer',
					'description' => __( 'Number of products that match, which can be more than the number returned.', 'store-pulse' ),
				),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $input Validated input with defaults applied.
	 * @return array<string, mixed>|WP_Error
	 */
	protected function run( array $input ) {
		if ( ! $this->is_analytics_enabled() ) {
			return new WP_Error(
				'store_pulse_analytics_disabled',
				__( 'WooCommerce Analytics is turned off, so new sales are not recorded and stock cannot be forecast. Turn on Analytics under WooCommerce > Settings > Advanced > Features, then run the forecast again. If orders were placed while it was off, import them under Analytics > Settings > Import historical data.', 'store-pulse' ),
				array( 'status' => 409 )
			);
		}

		if ( ! $this->has_analytics_data() ) {
			return new WP_Error(
				'store_pulse_analytics_data_missing',
				__( 'WooCommerce Analytics has no sales data, so stock cannot be forecast. If this store already has orders, import them under Analytics > Settings > Import historical data, then run the forecast again.', 'store-pulse' ),
				array( 'status' => 409 )
			);
		}

		$window_days = $input['window_days'];
		$products    = array();

		foreach ( $this->get_units_by_stock_owner( $window_days ) as $product_id => $units ) {
			$product = wc_get_product( $product_id );

			if ( ! $product instanceof WC_Product || $this->is_trashed( $product ) ) {
				continue;
			}

			$stock     = (float) $product->get_stock_quantity();
			$avg_daily = $units / $window_days;
			$days_left = $stock > 0 ? round( $stock / $avg_daily, 1 ) : 0.0;

			if ( $days_left > $input['horizon_days'] ) {
				continue;
			}

			$products[] = array(
				'product_id'      => $product->get_id(),
				'parent_id'       => $product->get_parent_id(),
				'sku'             => $product->get_sku(),
				'name'            => $product->get_name(),
				'stock_quantity'  => $stock,
				'avg_daily_sales' => round( $avg_daily, 2 ),
				'days_left'       => $days_left,
				'edit_url'        => admin_url( 'post.php?post=' . ( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) . '&action=edit' ),
			);
		}

		usort(
			$products,
			static fn( array $a, array $b ): int => array( $a['days_left'], $b['avg_daily_sales'], $a['product_id'] ) <=> array( $b['days_left'], $a['avg_daily_sales'], $b['product_id'] )
		);

		return array(
			'products'       => array_slice( $products, 0, $input['limit'] ),
			'total_matching' => count( $products ),
		);
	}

	/**
	 * Whether WooCommerce Analytics is turned on.
	 *
	 * While it is off, WooCommerce does not record new orders in the Analytics
	 * tables but keeps the old rows, so a forecast would rest on stale sales.
	 */
	private function is_analytics_enabled(): bool {
		if ( ! FeaturesUtil::feature_is_enabled( 'analytics' ) ) {
			return false;
		}

		// WooCommerce 10.9 leaves this switch out of the feature check above, yet turns Analytics off for it.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Reads WooCommerce's own filter.
		return ! apply_filters( 'woocommerce_admin_disabled', false );
	}

	/**
	 * Whether the Analytics product lookup table holds any rows.
	 *
	 * An empty table means Analytics never imported this store's orders, so an
	 * empty forecast would be misleading.
	 */
	private function has_analytics_data(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads a WooCommerce Analytics table that has no API; results must be live.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $wpdb->prefix . 'wc_order_product_lookup' ) );
	}

	/**
	 * Returns units sold in the window, keyed by the ID of the product that owns the stock.
	 *
	 * One grouped query over the Analytics lookup tables keeps this storage-agnostic
	 * and fast. Refund rows are left out, so refunds are not deducted. A variation
	 * whose stock is managed by its parent counts towards the parent's stock.
	 *
	 * @param int $window_days Number of past days to aggregate.
	 * @return array<int, int> Units sold keyed by product or variation ID.
	 */
	private function get_units_by_stock_owner( int $window_days ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Aggregates WooCommerce Analytics tables that have no API; results must be live.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT IF( lookup.variation_id > 0, lookup.variation_id, lookup.product_id ) AS item_id, SUM( lookup.product_qty ) AS units
				FROM %i AS lookup
				INNER JOIN %i AS stats ON stats.order_id = lookup.order_id
				WHERE stats.parent_id = 0
					AND stats.status IN ( %s, %s )
					AND stats.date_created_gmt >= %s
				GROUP BY item_id
				HAVING units > 0',
				$wpdb->prefix . 'wc_order_product_lookup',
				$wpdb->prefix . 'wc_order_stats',
				self::SALE_STATUSES[0],
				self::SALE_STATUSES[1],
				gmdate( 'Y-m-d H:i:s', time() - $window_days * DAY_IN_SECONDS )
			)
		);

		$sold = array();
		foreach ( $rows as $row ) {
			$sold[ (int) $row->item_id ] = (int) $row->units;
		}

		// Load all sold products with two queries instead of two per product.
		_prime_post_caches( array_keys( $sold ) );

		$units_by_owner = array();
		foreach ( $sold as $item_id => $units ) {
			$item = wc_get_product( $item_id );

			if ( ! $item instanceof WC_Product || ! $item->managing_stock() ) {
				continue;
			}

			$owner_id                    = $item->get_stock_managed_by_id();
			$units_by_owner[ $owner_id ] = ( $units_by_owner[ $owner_id ] ?? 0 ) + $units;
		}

		return $units_by_owner;
	}

	/**
	 * Whether the product, or the parent of a variation, is in the trash.
	 *
	 * @param WC_Product $product Product to check.
	 */
	private function is_trashed( WC_Product $product ): bool {
		if ( 'trash' === $product->get_status() ) {
			return true;
		}

		return $product->get_parent_id() > 0 && 'trash' === get_post_status( $product->get_parent_id() );
	}
}
