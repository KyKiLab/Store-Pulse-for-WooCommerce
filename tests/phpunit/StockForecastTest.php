<?php
/**
 * Tests for the store-pulse/stock-forecast ability.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Tests;

use WP_Error;
use WP_REST_Request;

/**
 * @covers \StorePulse\Abilities\Stock_Forecast
 */
final class StockForecastTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->act_as( 'shop_manager' );
	}

	/**
	 * Runs the ability as the current user.
	 *
	 * @param array<string, mixed>|null $input Ability input, or null for no input.
	 * @return array<string, mixed>|WP_Error
	 */
	private function run_ability( ?array $input = null ) {
		return $this->get_ability( 'store-pulse/stock-forecast' )->execute( $input );
	}

	/**
	 * Returns the product IDs of a successful result, in result order.
	 *
	 * @param array<string, mixed>|WP_Error $result Ability result.
	 * @return int[]
	 */
	private function ids( $result ): array {
		$this->assertIsArray( $result );

		return array_column( $result['products'], 'product_id' );
	}

	/**
	 * Returns the result item for one product.
	 *
	 * @param array<string, mixed>|WP_Error $result     Ability result.
	 * @param int                           $product_id Product or variation ID.
	 * @return array<string, mixed>
	 */
	private function item( $result, int $product_id ): array {
		$this->assertIsArray( $result );

		foreach ( $result['products'] as $item ) {
			if ( $item['product_id'] === $product_id ) {
				return $item;
			}
		}

		$this->fail( "Product {$product_id} is not in the forecast." );
	}

	public function test_fast_selling_product_gets_velocity_and_days_left(): void {
		$product = $this->create_product( 20 );
		$this->create_sale( $product, 25, 2 );
		$this->create_sale( $product, 15, 14, 'processing' );
		$this->create_sale( $product, 20, 29 );

		$result = $this->run_ability();
		$item   = $this->item( $result, $product->get_id() );

		$this->assertSame( 2.0, $item['avg_daily_sales'] );
		$this->assertSame( 10.0, $item['days_left'] );
		$this->assertSame( 20.0, $item['stock_quantity'] );
		$this->assertSame( 1, $result['total_matching'] );
	}

	public function test_velocity_is_rounded_to_2_decimals_and_days_left_to_1(): void {
		$product = $this->create_product( 10 );
		$this->create_sale( $product, 40 );

		$item = $this->item( $this->run_ability(), $product->get_id() );

		// 40 units over 30 days is 1.3333 a day; 10 units last 7.5 days.
		$this->assertSame( 1.33, $item['avg_daily_sales'] );
		$this->assertSame( 7.5, $item['days_left'] );
	}

	public function test_window_days_changes_the_sales_that_count(): void {
		$product = $this->create_product( 10 );
		$this->create_sale( $product, 14, 3 );
		$this->create_sale( $product, 100, 20 );

		$item = $this->item( $this->run_ability( array( 'window_days' => 7 ) ), $product->get_id() );

		$this->assertSame( 2.0, $item['avg_daily_sales'] );
		$this->assertSame( 5.0, $item['days_left'] );
	}

	public function test_sales_before_the_window_are_ignored(): void {
		$product = $this->create_product( 5 );
		$this->create_sale( $product, 50, 31 );
		$other = $this->create_product( 5 );
		$this->create_sale( $other, 50, 1 );

		$this->assertSame( array( $other->get_id() ), $this->ids( $this->run_ability() ) );
	}

	public function test_product_outside_the_horizon_is_not_returned(): void {
		$product = $this->create_product( 100 );
		$this->create_sale( $product, 30 );

		$this->assertSame( array(), $this->ids( $this->run_ability( array( 'horizon_days' => 14 ) ) ) );
		$this->assertSame( array(), $this->ids( $this->run_ability( array( 'horizon_days' => 90 ) ) ) );
	}

	public function test_product_exactly_on_the_horizon_is_returned(): void {
		$product = $this->create_product( 14 );
		$this->create_sale( $product, 30 );

		$this->assertSame( 14.0, $this->item( $this->run_ability(), $product->get_id() )['days_left'] );
		$this->assertSame( array(), $this->ids( $this->run_ability( array( 'horizon_days' => 13 ) ) ) );
	}

	public function test_out_of_stock_product_has_zero_days_left(): void {
		$product = $this->create_product( 0 );
		$this->create_sale( $product, 6 );

		$item = $this->item( $this->run_ability(), $product->get_id() );

		$this->assertSame( 0.0, $item['days_left'] );
		$this->assertSame( 0.0, $item['stock_quantity'] );
		$this->assertSame( 0.2, $item['avg_daily_sales'] );
	}

	public function test_negative_stock_has_zero_days_left(): void {
		$product = $this->create_product( 0 );
		$product->set_backorders( 'yes' );
		$product->set_stock_quantity( -3 );
		$product->save();
		$this->create_sale( $product, 6 );

		$item = $this->item( $this->run_ability(), $product->get_id() );

		$this->assertSame( 0.0, $item['days_left'] );
		$this->assertSame( -3.0, $item['stock_quantity'] );
	}

	public function test_product_without_sales_is_skipped(): void {
		$slow = $this->create_product( 2 );
		$sold = $this->create_product( 2 );
		$this->create_sale( $sold, 30 );

		$this->assertSame( array( $sold->get_id() ), $this->ids( $this->run_ability() ) );
		$this->assertNotContains( $slow->get_id(), $this->ids( $this->run_ability() ) );
	}

	public function test_only_processing_and_completed_orders_count_as_sales(): void {
		$sold = $this->create_product( 1 );
		$this->create_sale( $sold, 30 );

		$unpaid = array();
		foreach ( array( 'pending', 'on-hold', 'failed', 'cancelled', 'refunded' ) as $status ) {
			$unpaid[ $status ] = $this->create_product( 1 );
			$this->create_sale( $unpaid[ $status ], 30, 1, $status );
		}

		$this->assertSame( array( $sold->get_id() ), $this->ids( $this->run_ability() ) );
	}

	public function test_unpaid_units_do_not_add_to_velocity(): void {
		$product = $this->create_product( 10 );
		$this->create_sale( $product, 30 );
		$this->create_sale( $product, 300, 1, 'pending' );

		$this->assertSame( 1.0, $this->item( $this->run_ability(), $product->get_id() )['avg_daily_sales'] );
	}

	public function test_products_that_do_not_manage_stock_are_ignored(): void {
		$unmanaged = $this->create_product( 0 );
		$unmanaged->set_manage_stock( false );
		$unmanaged->save();
		$this->create_sale( $unmanaged, 30 );

		$managed = $this->create_product( 1 );
		$this->create_sale( $managed, 30 );

		$this->assertSame( array( $managed->get_id() ), $this->ids( $this->run_ability() ) );
	}

	public function test_nothing_is_forecast_when_stock_management_is_disabled_store_wide(): void {
		$product = $this->create_product( 1 );
		$this->create_sale( $product, 30 );
		update_option( 'woocommerce_manage_stock', 'no' );

		$result = $this->run_ability();

		$this->assertSame(
			array(
				'products'       => array(),
				'total_matching' => 0,
			),
			$result
		);
	}

	public function test_variations_managing_their_own_stock_are_separate_items(): void {
		$hoodie = $this->create_variable_product(
			array(
				's' => 4.0,
				'm' => 500.0,
				'l' => 9.0,
			)
		);
		$this->create_sale( $hoodie['variations']['s'], 30 );
		$this->create_sale( $hoodie['variations']['m'], 30 );
		$this->create_sale( $hoodie['variations']['l'], 30 );

		$result = $this->run_ability();

		// The M variation has stock for 500 days, so it does not qualify.
		$this->assertSame(
			array( $hoodie['variations']['s']->get_id(), $hoodie['variations']['l']->get_id() ),
			$this->ids( $result )
		);

		$small = $this->item( $result, $hoodie['variations']['s']->get_id() );

		$this->assertSame( $hoodie['parent']->get_id(), $small['parent_id'] );
		$this->assertSame( 'HOODIE-S', $small['sku'] );
		$this->assertStringContainsString( 'Hoodie', $small['name'] );
		$this->assertSame( 4.0, $small['stock_quantity'] );
		$this->assertSame( 4.0, $small['days_left'] );
		$this->assertSame( admin_url( 'post.php?post=' . $hoodie['parent']->get_id() . '&action=edit' ), $small['edit_url'] );
	}

	public function test_variations_sharing_parent_stock_are_forecast_as_the_parent(): void {
		$hoodie = $this->create_variable_product(
			array(
				's' => null,
				'm' => null,
			),
			12.0
		);
		$this->create_sale( $hoodie['variations']['s'], 20 );
		$this->create_sale( $hoodie['variations']['m'], 40 );

		$result = $this->run_ability();

		$this->assertSame( array( $hoodie['parent']->get_id() ), $this->ids( $result ) );

		$item = $result['products'][0];

		// 60 units from both variations draw on the same 12 units of parent stock.
		$this->assertSame( 0, $item['parent_id'] );
		$this->assertSame( 12.0, $item['stock_quantity'] );
		$this->assertSame( 2.0, $item['avg_daily_sales'] );
		$this->assertSame( 6.0, $item['days_left'] );
	}

	public function test_refunds_are_not_deducted_from_sales(): void {
		$product = $this->create_product( 10 );
		$order   = $this->create_sale( $product, 30 );
		$items   = $order->get_items();
		$item    = reset( $items );

		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '100',
				'line_items' => array(
					$item->get_id() => array(
						'qty'          => 10,
						'refund_total' => 100,
					),
				),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $refund );
		$this->sync_analytics( $order->get_id() );
		$this->sync_analytics( $refund->get_id() );

		$this->assertSame( 1.0, $this->item( $this->run_ability(), $product->get_id() )['avg_daily_sales'] );
	}

	public function test_trashed_products_are_skipped(): void {
		$trashed = $this->create_product( 1 );
		$this->create_sale( $trashed, 30 );
		wp_trash_post( $trashed->get_id() );

		$kept = $this->create_product( 1 );
		$this->create_sale( $kept, 30 );

		$this->assertSame( array( $kept->get_id() ), $this->ids( $this->run_ability() ) );
	}

	public function test_result_shape(): void {
		$product = $this->create_product( 20, 'Espresso blend', 'ESP-1' );
		$this->create_sale( $product, 60 );

		$result = $this->run_ability();

		$this->assertIsArray( $result );
		$this->assertSame( array( 'products', 'total_matching' ), array_keys( $result ) );
		$this->assertSame(
			array(
				'product_id'      => $product->get_id(),
				'parent_id'       => 0,
				'sku'             => 'ESP-1',
				'name'            => 'Espresso blend',
				'stock_quantity'  => 20.0,
				'avg_daily_sales' => 2.0,
				'days_left'       => 10.0,
				'edit_url'        => admin_url( 'post.php?post=' . $product->get_id() . '&action=edit' ),
			),
			$result['products'][0]
		);
	}

	public function test_lowest_days_left_is_first(): void {
		$week  = $this->create_product( 7 );
		$empty = $this->create_product( 0 );
		$days  = $this->create_product( 3 );
		foreach ( array( $week, $empty, $days ) as $product ) {
			$this->create_sale( $product, 30 );
		}

		$this->assertSame(
			array( $empty->get_id(), $days->get_id(), $week->get_id() ),
			$this->ids( $this->run_ability() )
		);
	}

	public function test_limit_caps_the_result_and_total_matching_counts_all(): void {
		$products = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$products[ $i ] = $this->create_product( $i );
			$this->create_sale( $products[ $i ], 30 );
		}

		$result = $this->run_ability( array( 'limit' => 2 ) );

		$this->assertSame( array( $products[1]->get_id(), $products[2]->get_id() ), $this->ids( $result ) );
		$this->assertSame( 5, $result['total_matching'] );
	}

	/**
	 * Out-of-range and wrongly typed input.
	 *
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public function data_invalid_input(): array {
		return array(
			'window_days below minimum'  => array( array( 'window_days' => 3 ), 'window_days' ),
			'window_days above maximum'  => array( array( 'window_days' => 91 ), 'window_days' ),
			'window_days not a number'   => array( array( 'window_days' => 'month' ), 'window_days' ),
			'horizon_days below minimum' => array( array( 'horizon_days' => 0 ), 'horizon_days' ),
			'horizon_days above maximum' => array( array( 'horizon_days' => 91 ), 'horizon_days' ),
			'limit below minimum'        => array( array( 'limit' => 0 ), 'limit' ),
			'limit above maximum'        => array( array( 'limit' => 101 ), 'limit' ),
		);
	}

	/**
	 * @dataProvider data_invalid_input
	 *
	 * @param array<string, mixed> $input Invalid input.
	 * @param string               $field Field the error must name.
	 */
	public function test_invalid_input_is_a_validation_error( array $input, string $field ): void {
		$result = $this->run_ability( $input );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertStringContainsString( $field, $result->get_error_message() );
	}

	/**
	 * Values at the edges of the allowed ranges.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function data_boundary_input(): array {
		return array(
			'window_days minimum'  => array( array( 'window_days' => 7 ) ),
			'window_days maximum'  => array( array( 'window_days' => 90 ) ),
			'horizon_days minimum' => array( array( 'horizon_days' => 1 ) ),
			'horizon_days maximum' => array( array( 'horizon_days' => 90 ) ),
			'limit minimum'        => array( array( 'limit' => 1 ) ),
			'limit maximum'        => array( array( 'limit' => 100 ) ),
		);
	}

	/**
	 * @dataProvider data_boundary_input
	 *
	 * @param array<string, mixed> $input Valid input.
	 */
	public function test_boundary_input_is_accepted( array $input ): void {
		$this->create_sale( $this->create_product( 1 ), 30 );

		$this->assertIsArray( $this->run_ability( $input ) );
	}

	public function test_empty_analytics_data_is_a_clear_error(): void {
		global $wpdb;

		// A product with stock and an order that Analytics never imported.
		$product = $this->create_product( 1 );
		$order   = wc_create_order( array( 'status' => 'completed' ) );
		$order->add_product( $product, 30 );
		$order->save();

		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_product_lookup" ) );

		$result = $this->run_ability();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'store_pulse_analytics_data_missing', $result->get_error_code() );
		$this->assertStringContainsString( 'WooCommerce Analytics has no sales data', $result->get_error_message() );
		$this->assertStringContainsString( 'Import historical data', $result->get_error_message() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
	}

	public function test_no_qualifying_products_is_an_empty_result_not_an_error(): void {
		$product = $this->create_product( 1000 );
		$this->create_sale( $product, 1 );

		$this->assertSame(
			array(
				'products'       => array(),
				'total_matching' => 0,
			),
			$this->run_ability()
		);
	}

	public function test_analytics_turned_off_is_a_clear_error_even_with_old_sales_data(): void {
		$product = $this->create_product( 1 );
		$this->create_sale( $product, 30 );

		// The sales data is there, so the forecast works while Analytics is on.
		$this->assertSame( array( $product->get_id() ), $this->ids( $this->run_ability() ) );

		update_option( 'woocommerce_analytics_enabled', 'no' );

		$result = $this->run_ability();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'store_pulse_analytics_disabled', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'WooCommerce Analytics is turned off', $result->get_error_message() );
		$this->assertStringContainsString( 'WooCommerce > Settings > Advanced > Features', $result->get_error_message() );
		$this->assertStringContainsString( 'Import historical data', $result->get_error_message() );
	}

	public function test_analytics_turned_off_is_reported_before_missing_sales_data(): void {
		global $wpdb;

		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_product_lookup" ) );

		update_option( 'woocommerce_analytics_enabled', 'no' );

		$result = $this->run_ability();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'store_pulse_analytics_disabled', $result->get_error_code() );
	}

	public function test_analytics_turned_off_is_http_409_over_rest(): void {
		$this->create_sale( $this->create_product( 1 ), 30 );
		update_option( 'woocommerce_analytics_enabled', 'no' );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/store-pulse/stock-forecast/run' ) );
		$data     = $response->get_data();

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'store_pulse_analytics_disabled', $data['code'] );
		$this->assertStringContainsString( 'Turn on Analytics', $data['message'] );
	}

	public function test_turning_analytics_back_on_restores_the_forecast(): void {
		$product = $this->create_product( 1 );
		$this->create_sale( $product, 30 );

		update_option( 'woocommerce_analytics_enabled', 'no' );
		$this->assertInstanceOf( WP_Error::class, $this->run_ability() );

		update_option( 'woocommerce_analytics_enabled', 'yes' );

		$this->assertSame( array( $product->get_id() ), $this->ids( $this->run_ability() ) );
	}

	public function test_analytics_disabled_by_the_woocommerce_admin_filter_is_the_same_error(): void {
		$this->create_sale( $this->create_product( 1 ), 30 );

		// Sites can switch the WooCommerce Admin features, Analytics included, off in code.
		add_filter( 'woocommerce_admin_disabled', '__return_true' );

		$result = $this->run_ability();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'store_pulse_analytics_disabled', $result->get_error_code() );
	}

	public function test_variable_product_with_both_kinds_of_variation(): void {
		$hoodie = $this->create_variable_product(
			array(
				's' => 3.0,
				'm' => null,
				'l' => null,
			),
			12.0
		);
		$this->create_sale( $hoodie['variations']['s'], 30 );
		$this->create_sale( $hoodie['variations']['m'], 20 );
		$this->create_sale( $hoodie['variations']['l'], 40 );

		$result = $this->run_ability();

		// Small manages its own 3 units; medium and large draw on the parent's 12.
		$this->assertSame( array( $hoodie['variations']['s']->get_id(), $hoodie['parent']->get_id() ), $this->ids( $result ) );

		$small = $this->item( $result, $hoodie['variations']['s']->get_id() );
		$this->assertSame( $hoodie['parent']->get_id(), $small['parent_id'] );
		$this->assertSame( 3.0, $small['stock_quantity'] );
		$this->assertSame( 1.0, $small['avg_daily_sales'] );
		$this->assertSame( 3.0, $small['days_left'] );

		$parent = $this->item( $result, $hoodie['parent']->get_id() );
		$this->assertSame( 12.0, $parent['stock_quantity'] );
		$this->assertSame( 2.0, $parent['avg_daily_sales'] );
		$this->assertSame( 6.0, $parent['days_left'] );
	}

	public function test_variations_of_a_trashed_product_are_skipped(): void {
		$own = $this->create_variable_product( array( 's' => 1.0 ) );
		$this->create_sale( $own['variations']['s'], 30 );

		$shared = $this->create_variable_product( array( 'm' => null ), 1.0 );
		$this->create_sale( $shared['variations']['m'], 30 );

		$kept = $this->create_product( 1 );
		$this->create_sale( $kept, 30 );

		wp_trash_post( $own['parent']->get_id() );
		wp_trash_post( $shared['parent']->get_id() );

		$this->assertSame( array( $kept->get_id() ), $this->ids( $this->run_ability() ) );
	}

	public function test_variation_is_skipped_when_only_its_parent_is_in_the_trash(): void {
		global $wpdb;

		$hoodie = $this->create_variable_product( array( 's' => 1.0 ) );
		$this->create_sale( $hoodie['variations']['s'], 30 );

		// Leave the variation as it is and move only the parent row to the trash.
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $hoodie['parent']->get_id() ) );
		clean_post_cache( $hoodie['parent']->get_id() );

		$this->assertSame( 'publish', get_post_status( $hoodie['variations']['s']->get_id() ) );
		$this->assertSame( array(), $this->ids( $this->run_ability() ) );
	}

	public function test_permanently_deleted_product_is_skipped(): void {
		$deleted = $this->create_product( 1 );
		$this->create_sale( $deleted, 30 );
		wp_delete_post( $deleted->get_id(), true );

		$kept = $this->create_product( 1 );
		$this->create_sale( $kept, 30 );

		$this->assertSame( array( $kept->get_id() ), $this->ids( $this->run_ability() ) );
	}

	public function test_stock_written_straight_to_product_meta_is_used(): void {
		global $wpdb;

		$product = $this->create_product( 100 );
		$this->create_sale( $product, 30 );

		// 100 units at 1 a day is outside the horizon.
		$this->assertSame( array(), $this->ids( $this->run_ability() ) );

		// An integration writes the stock without going through WooCommerce, so the product lookup table keeps the old value.
		update_post_meta( $product->get_id(), '_stock', '5' );
		$this->assertSame( '100', $wpdb->get_var( $wpdb->prepare( "SELECT stock_quantity FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = %d", $product->get_id() ) ) );

		$item = $this->item( $this->run_ability(), $product->get_id() );

		$this->assertSame( 5.0, $item['stock_quantity'] );
		$this->assertSame( 5.0, $item['days_left'] );
	}

	public function test_duplicate_stock_meta_rows_do_not_count_sales_twice(): void {
		$product = $this->create_product( 10 );
		$this->create_sale( $product, 30 );

		// Imports and migrations can leave a product with repeated meta rows.
		add_post_meta( $product->get_id(), '_stock', '10' );
		add_post_meta( $product->get_id(), '_manage_stock', 'yes' );
		$this->assertCount( 2, get_post_meta( $product->get_id(), '_stock', false ) );

		$result = $this->run_ability();

		$this->assertSame( 1, $result['total_matching'] );
		$this->assertSame( 1.0, $this->item( $result, $product->get_id() )['avg_daily_sales'] );
		$this->assertSame( 10.0, $this->item( $result, $product->get_id() )['days_left'] );
	}

	public function test_product_objects_are_loaded_only_for_returned_items(): void {
		for ( $stock = 1; $stock <= 6; $stock++ ) {
			$this->create_sale( $this->create_product( $stock ), 30 );
		}

		$loads   = 0;
		$counter = static function () use ( &$loads ): void {
			++$loads;
		};
		add_action( 'woocommerce_product_read', $counter );

		$result = $this->run_ability( array( 'limit' => 2 ) );

		remove_action( 'woocommerce_product_read', $counter );

		$this->assertSame( 6, $result['total_matching'] );
		$this->assertCount( 2, $result['products'] );
		$this->assertSame( 2, $loads, 'Only the two returned products should be loaded, each once.' );
	}
}
