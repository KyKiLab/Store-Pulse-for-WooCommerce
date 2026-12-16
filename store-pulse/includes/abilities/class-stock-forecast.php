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

		$matches = $this->get_matches( $input['window_days'], $input['horizon_days'] );

		return array(
			'products'       => $this->describe( array_slice( $matches, 0, $input['limit'] ) ),
			'total_matching' => count( $matches ),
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
	 * Returns every stock owner that runs out within the horizon, the one that runs out soonest first.
	 *
	 * Works on plain stored values only, so the cost does not depend on how many
	 * products match: no product object is built here.
	 *
	 * @param int $window_days  Number of past days of sales.
	 * @param int $horizon_days Largest number of days left to include.
	 * @return list<array{product_id: int, stock_quantity: float, avg_daily_sales: float, days_left: float}>
	 */
	private function get_matches( int $window_days, int $horizon_days ): array {
		// WooCommerce treats no product as stock-managed while the store-wide setting is off.
		if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
			return array();
		}

		$matches = array();

		foreach ( $this->get_stock_owners( $window_days ) as $product_id => $owner ) {
			$stock     = $owner['stock'];
			$avg_daily = $owner['units'] / $window_days;
			$days_left = $stock > 0 ? round( $stock / $avg_daily, 1 ) : 0.0;

			if ( $days_left > $horizon_days ) {
				continue;
			}

			$matches[] = array(
				'product_id'      => $product_id,
				'stock_quantity'  => $stock,
				'avg_daily_sales' => round( $avg_daily, 2 ),
				'days_left'       => $days_left,
			);
		}

		usort(
			$matches,
			static fn( array $a, array $b ): int => array( $a['days_left'], $b['avg_daily_sales'], $a['product_id'] ) <=> array( $b['days_left'], $a['avg_daily_sales'], $b['product_id'] )
		);

		return $matches;
	}

	/**
	 * Returns units sold in the window and current stock, keyed by the ID of the product that owns the stock.
	 *
	 * Follows the rules of WC_Product: an item owns its stock when it manages
	 * stock itself; a variation that does not shares the stock of a parent that
	 * does, and its units count towards the parent. Items that manage no stock,
	 * and owners in the trash, are left out.
	 *
	 * @param int $window_days Number of past days to aggregate.
	 * @return array<int, array{units: int, stock: float}>
	 */
	private function get_stock_owners( int $window_days ): array {
		$items = $this->get_sold_items( $window_days );

		$parent_ids = array();
		foreach ( $items as $item ) {
			if ( $item['parent'] > 0 ) {
				$parent_ids[ $item['parent'] ] = true;
			}
		}
		$parents = $this->get_products( array_keys( $parent_ids ) );

		$owners = array();

		foreach ( $items as $item_id => $item ) {
			$parent = $parents[ $item['parent'] ] ?? null;

			if ( 'product_variation' === $item['type'] && ( null === $parent || 'product' !== $parent['type'] ) ) {
				continue; // WooCommerce does not load a variation without a parent product.
			}

			if ( $item['manages_stock'] ) {
				$owner_id = $item_id;
				$owner    = $item;
			} elseif ( 'product_variation' === $item['type'] && $parent['manages_stock'] ) {
				$owner_id = $item['parent'];
				$owner    = $parent;
			} else {
				continue;
			}

			if ( 'trash' === $owner['status'] || $this->is_trashed_post( $owner['parent'], $parents ) ) {
				continue;
			}

			$owners[ $owner_id ] = array(
				'units' => ( $owners[ $owner_id ]['units'] ?? 0 ) + $item['units'],
				'stock' => $owner['stock'],
			);
		}

		return $owners;
	}

	/**
	 * Returns the products and variations sold in the window with the stored values the forecast needs.
	 *
	 * One query: units are grouped over the Analytics lookup tables, which keeps
	 * this independent of the order storage mode, then joined to the product
	 * rows. Refund rows are left out, so refunds are not deducted.
	 *
	 * @param int $window_days Number of past days to aggregate.
	 * @return array<int, array{type: string, status: string, parent: int, manages_stock: bool, stock: float, units: int}>
	 */
	private function get_sold_items( int $window_days ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Aggregates WooCommerce Analytics tables that have no API; results must be live.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT sold.item_id AS id, sold.units, item.post_type, item.post_status, item.post_parent,
					manage.meta_id AS manage_meta_id, manage.meta_value AS manage_stock,
					stock.meta_id AS stock_meta_id, stock.meta_value AS stock
				FROM (
					SELECT IF( lookup.variation_id > 0, lookup.variation_id, lookup.product_id ) AS item_id, SUM( lookup.product_qty ) AS units
					FROM %i AS lookup
					INNER JOIN %i AS stats ON stats.order_id = lookup.order_id
					WHERE stats.parent_id = 0
						AND stats.status IN ( %s, %s )
						AND stats.date_created_gmt >= %s
					GROUP BY item_id
					HAVING units > 0
				) AS sold
				INNER JOIN %i AS item ON item.ID = sold.item_id
				LEFT JOIN %i AS manage ON manage.post_id = item.ID AND manage.meta_key = %s
				LEFT JOIN %i AS stock ON stock.post_id = item.ID AND stock.meta_key = %s
				WHERE item.post_type IN ( %s, %s )',
				$wpdb->prefix . 'wc_order_product_lookup',
				$wpdb->prefix . 'wc_order_stats',
				self::SALE_STATUSES[0],
				self::SALE_STATUSES[1],
				gmdate( 'Y-m-d H:i:s', time() - $window_days * DAY_IN_SECONDS ),
				$wpdb->posts,
				$wpdb->postmeta,
				'_manage_stock',
				$wpdb->postmeta,
				'_stock',
				'product',
				'product_variation'
			),
			ARRAY_A
		);

		return $this->collapse_product_rows( $rows );
	}

	/**
	 * Returns the stored values the forecast needs for the given posts.
	 *
	 * Used for the parents of sold items: a parent can own the stock of its
	 * variations, and a parent in the trash hides its children.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array{type: string, status: string, parent: int, manages_stock: bool, stock: float, units: int}>
	 */
	private function get_products( array $ids ): array {
		global $wpdb;

		$rows = array();

		foreach ( array_chunk( $ids, 5000 ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Bulk read of stored product values that would otherwise cost one product object each; the interpolated part is a list of %d placeholders.
			$chunk_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT item.ID AS id, 0 AS units, item.post_type, item.post_status, item.post_parent,
						manage.meta_id AS manage_meta_id, manage.meta_value AS manage_stock,
						stock.meta_id AS stock_meta_id, stock.meta_value AS stock
					FROM %i AS item
					LEFT JOIN %i AS manage ON manage.post_id = item.ID AND manage.meta_key = %s
					LEFT JOIN %i AS stock ON stock.post_id = item.ID AND stock.meta_key = %s
					WHERE item.ID IN ( {$placeholders} )",
					array_merge( array( $wpdb->posts, $wpdb->postmeta, '_manage_stock', $wpdb->postmeta, '_stock' ), $chunk )
				),
				ARRAY_A
			);
			// phpcs:enable

			$rows = array_merge( $rows, (array) $chunk_rows );
		}

		return $this->collapse_product_rows( $rows );
	}

	/**
	 * Turns query rows into one entry per post, read the way WC_Product reads them.
	 *
	 * A post with repeated meta rows comes back as several rows. WordPress hands
	 * WooCommerce the oldest row of a repeated key, so the lowest meta ID wins here too.
	 *
	 * @param array<int, array<string, mixed>>|null $rows Rows with id, units, post_type, post_status, post_parent and both meta values.
	 * @return array<int, array{type: string, status: string, parent: int, manages_stock: bool, stock: float, units: int}>
	 */
	private function collapse_product_rows( ?array $rows ): array {
		$products = array();
		$meta_ids = array();

		foreach ( (array) $rows as $row ) {
			$id = (int) $row['id'];

			if ( ! isset( $products[ $id ] ) ) {
				$products[ $id ] = array(
					'type'          => (string) $row['post_type'],
					'status'        => (string) $row['post_status'],
					'parent'        => (int) $row['post_parent'],
					'manages_stock' => false,
					'stock'         => 0.0,
					'units'         => (int) $row['units'],
				);
				$meta_ids[ $id ] = array(
					'manage' => PHP_INT_MAX,
					'stock'  => PHP_INT_MAX,
				);
			}

			if ( null !== $row['manage_meta_id'] && (int) $row['manage_meta_id'] < $meta_ids[ $id ]['manage'] ) {
				$meta_ids[ $id ]['manage']        = (int) $row['manage_meta_id'];
				$products[ $id ]['manages_stock'] = wc_string_to_bool( (string) $row['manage_stock'] );
			}

			if ( null !== $row['stock_meta_id'] && (int) $row['stock_meta_id'] < $meta_ids[ $id ]['stock'] ) {
				$meta_ids[ $id ]['stock'] = (int) $row['stock_meta_id'];
				$products[ $id ]['stock'] = '' === (string) $row['stock'] ? 0.0 : (float) wc_stock_amount( $row['stock'] );
			}
		}

		return $products;
	}

	/**
	 * Whether a post is in the trash.
	 *
	 * @param int                               $post_id Post ID; 0 means there is no such post.
	 * @param array<int, array{status: string}> $known   Posts whose status is already loaded.
	 */
	private function is_trashed_post( int $post_id, array $known ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		return 'trash' === ( $known[ $post_id ]['status'] ?? get_post_status( $post_id ) );
	}

	/**
	 * Builds the result items for one page of matches.
	 *
	 * The only place a product object is built: each returned product once,
	 * for its SKU, name and parent.
	 *
	 * @param list<array{product_id: int, stock_quantity: float, avg_daily_sales: float, days_left: float}> $matches Matches to return.
	 * @return list<array<string, mixed>>
	 */
	private function describe( array $matches ): array {
		// Load the returned products, then their parents, with a fixed number of queries.
		$ids = array_column( $matches, 'product_id' );
		_prime_post_caches( $ids );
		_prime_post_caches( array_filter( array_map( 'wp_get_post_parent_id', $ids ) ) );

		$items = array();

		foreach ( $matches as $match ) {
			$product = wc_get_product( $match['product_id'] );

			if ( ! $product instanceof WC_Product ) {
				continue; // Deleted since the match was found.
			}

			$parent_id = $product->get_parent_id();

			$items[] = array(
				'product_id'      => $product->get_id(),
				'parent_id'       => $parent_id,
				'sku'             => $product->get_sku(),
				'name'            => $product->get_name(),
				'stock_quantity'  => $match['stock_quantity'],
				'avg_daily_sales' => $match['avg_daily_sales'],
				'days_left'       => $match['days_left'],
				'edit_url'        => admin_url( 'post.php?post=' . ( $parent_id ? $parent_id : $product->get_id() ) . '&action=edit' ),
			);
		}

		return $items;
	}
}
