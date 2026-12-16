<?php
/**
 * Tests for the store-pulse/stuck-orders ability.
 *
 * The whole class runs once on HPOS and once on legacy order storage; the same
 * expectations passing on both is what proves the two storage modes agree.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Tests;

use WP_Error;

/**
 * @covers \StorePulse\Abilities\Stuck_Orders
 */
final class StuckOrdersTest extends TestCase {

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
		return $this->get_ability( 'store-pulse/stuck-orders' )->execute( $input );
	}

	/**
	 * Returns the order IDs of a successful result, in result order.
	 *
	 * @param array<string, mixed>|WP_Error $result Ability result.
	 * @return int[]
	 */
	private function ids( $result ): array {
		$this->assertIsArray( $result );

		return array_column( $result['orders'], 'id' );
	}

	/**
	 * Asserts that input is rejected with a validation error naming a field.
	 *
	 * @param array<string, mixed> $input Invalid input.
	 * @param string               $field Field the error must name.
	 */
	private function assert_validation_error( array $input, string $field ): void {
		$result = $this->run_ability( $input );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertStringContainsString( $field, $result->get_error_message() );
	}

	public function test_default_call_returns_orders_older_than_24_hours(): void {
		$old   = $this->create_order( 'pending', 30 );
		$fresh = $this->create_order( 'pending', 2 );

		$ids = $this->ids( $this->run_ability() );

		$this->assertContains( $old->get_id(), $ids );
		$this->assertNotContains( $fresh->get_id(), $ids );
	}

	public function test_empty_input_behaves_like_no_input(): void {
		$old = $this->create_order( 'pending', 30 );
		$this->create_order( 'pending', 2 );

		$this->assertSame( array( $old->get_id() ), $this->ids( $this->run_ability( array() ) ) );
	}

	public function test_custom_threshold(): void {
		$order = $this->create_order( 'on-hold', 5 );

		$this->assertSame( array( $order->get_id() ), $this->ids( $this->run_ability( array( 'older_than_hours' => 4 ) ) ) );
		$this->assertSame( array(), $this->ids( $this->run_ability( array( 'older_than_hours' => 6 ) ) ) );
	}

	public function test_default_statuses_are_pending_and_on_hold(): void {
		$pending = $this->create_order( 'pending', 40 );
		$on_hold = $this->create_order( 'on-hold', 30 );

		$this->assertSame( array( $pending->get_id(), $on_hold->get_id() ), $this->ids( $this->run_ability() ) );
	}

	public function test_processing_orders_are_opt_in(): void {
		$order = $this->create_order( 'processing', 72 );

		$this->assertNotContains( $order->get_id(), $this->ids( $this->run_ability() ) );
		$this->assertSame( array( $order->get_id() ), $this->ids( $this->run_ability( array( 'statuses' => array( 'processing' ) ) ) ) );
	}

	public function test_status_filter_only_returns_requested_statuses(): void {
		$this->create_order( 'pending', 50 );
		$on_hold = $this->create_order( 'on-hold', 40 );

		$this->assertSame( array( $on_hold->get_id() ), $this->ids( $this->run_ability( array( 'statuses' => array( 'on-hold' ) ) ) ) );
	}

	public function test_orders_in_other_statuses_are_ignored(): void {
		foreach ( array( 'completed', 'cancelled', 'refunded', 'failed' ) as $status ) {
			$this->create_order( $status, 100 );
		}

		$result = $this->run_ability( array( 'statuses' => array( 'pending', 'on-hold', 'processing' ) ) );

		$this->assertSame( array(), $this->ids( $result ) );
		$this->assertSame( 0, $result['total_matching'] );
	}

	public function test_unsupported_status_is_a_validation_error(): void {
		$this->assert_validation_error( array( 'statuses' => array( 'completed' ) ), 'statuses' );
	}

	public function test_empty_status_list_is_a_validation_error(): void {
		$this->assert_validation_error( array( 'statuses' => array() ), 'statuses' );
	}

	/**
	 * Out-of-range and wrongly typed input.
	 *
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public function data_invalid_input(): array {
		return array(
			'older_than_hours below minimum' => array( array( 'older_than_hours' => 0 ), 'older_than_hours' ),
			'older_than_hours above maximum' => array( array( 'older_than_hours' => 721 ), 'older_than_hours' ),
			'older_than_hours not a number'  => array( array( 'older_than_hours' => 'soon' ), 'older_than_hours' ),
			'older_than_hours not whole'     => array( array( 'older_than_hours' => 1.5 ), 'older_than_hours' ),
			'limit below minimum'            => array( array( 'limit' => 0 ), 'limit' ),
			'limit above maximum'            => array( array( 'limit' => 101 ), 'limit' ),
			'statuses repeated'              => array( array( 'statuses' => array( 'pending', 'pending' ) ), 'statuses' ),
		);
	}

	/**
	 * @dataProvider data_invalid_input
	 *
	 * @param array<string, mixed> $input Invalid input.
	 * @param string               $field Field the error must name.
	 */
	public function test_invalid_input_is_a_validation_error( array $input, string $field ): void {
		$this->assert_validation_error( $input, $field );
	}

	/**
	 * Values at the edges of the allowed ranges.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function data_boundary_input(): array {
		return array(
			'older_than_hours minimum' => array( array( 'older_than_hours' => 1 ) ),
			'older_than_hours maximum' => array( array( 'older_than_hours' => 720 ) ),
			'limit minimum'            => array( array( 'limit' => 1 ) ),
			'limit maximum'            => array( array( 'limit' => 100 ) ),
		);
	}

	/**
	 * @dataProvider data_boundary_input
	 *
	 * @param array<string, mixed> $input Valid input.
	 */
	public function test_boundary_input_is_accepted( array $input ): void {
		$this->assertIsArray( $this->run_ability( $input ) );
	}

	public function test_limit_caps_the_result_and_total_matching_counts_all(): void {
		for ( $i = 0; $i < 30; $i++ ) {
			$this->create_order( 'pending', 30 + $i );
		}

		$result = $this->run_ability( array( 'limit' => 10 ) );

		$this->assertIsArray( $result );
		$this->assertCount( 10, $result['orders'] );
		$this->assertSame( 30, $result['total_matching'] );
	}

	public function test_default_limit_is_20(): void {
		for ( $i = 0; $i < 22; $i++ ) {
			$this->create_order( 'pending', 30 + $i );
		}

		$result = $this->run_ability();

		$this->assertIsArray( $result );
		$this->assertCount( 20, $result['orders'] );
		$this->assertSame( 22, $result['total_matching'] );
	}

	public function test_result_shape(): void {
		$order = $this->create_order( 'on-hold', 30.5 );

		$result = $this->run_ability();

		$this->assertIsArray( $result );
		$this->assertSame( array( 'orders', 'total_matching' ), array_keys( $result ) );
		$this->assertSame( 1, $result['total_matching'] );

		$item = $result['orders'][0];

		$this->assertSame(
			array( 'id', 'number', 'status', 'total', 'currency', 'payment_method_title', 'last_modified_gmt', 'hours_since_update', 'edit_url' ),
			array_keys( $item )
		);
		$this->assertSame( $order->get_id(), $item['id'] );
		$this->assertSame( (string) $order->get_order_number(), $item['number'] );
		$this->assertSame( 'on-hold', $item['status'] );
		$this->assertSame( '49.50', $item['total'] );
		$this->assertSame( 'USD', $item['currency'] );
		$this->assertSame( 'Direct bank transfer', $item['payment_method_title'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $order->get_date_modified()->getTimestamp() ), $item['last_modified_gmt'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $item['last_modified_gmt'] );
		$this->assertSame( 30, $item['hours_since_update'] );
		$this->assertSame( $order->get_edit_order_url(), $item['edit_url'] );
		$this->assertStringContainsString( '/wp-admin/', $item['edit_url'] );
		$this->assertStringContainsString( (string) $order->get_id(), $item['edit_url'] );
	}

	public function test_last_modified_is_reported_in_utc_whatever_the_site_timezone(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$order = $this->create_order( 'pending', 30 );

		$result = $this->run_ability();

		$this->assertIsArray( $result );
		$this->assertSame( array( $order->get_id() ), $this->ids( $result ) );
		$this->assertEqualsWithDelta( time() - 30 * HOUR_IN_SECONDS, strtotime( $result['orders'][0]['last_modified_gmt'] ), 5 );
		$this->assertSame( 30, $result['orders'][0]['hours_since_update'] );
	}

	public function test_oldest_order_is_listed_first(): void {
		$newer  = $this->create_order( 'pending', 30 );
		$oldest = $this->create_order( 'on-hold', 50 );
		$middle = $this->create_order( 'pending', 40 );

		$this->assertSame(
			array( $oldest->get_id(), $middle->get_id(), $newer->get_id() ),
			$this->ids( $this->run_ability() )
		);
	}

	public function test_limit_keeps_the_oldest_orders(): void {
		$this->create_order( 'pending', 30 );
		$oldest = $this->create_order( 'pending', 50 );
		$middle = $this->create_order( 'pending', 40 );

		$this->assertSame(
			array( $oldest->get_id(), $middle->get_id() ),
			$this->ids( $this->run_ability( array( 'limit' => 2 ) ) )
		);
	}

	public function test_healthy_store_returns_an_empty_list(): void {
		$this->create_order( 'pending', 2 );
		$this->create_order( 'completed', 90 );

		$result = $this->run_ability();

		$this->assertSame(
			array(
				'orders'         => array(),
				'total_matching' => 0,
			),
			$result
		);
	}

	public function test_refunds_are_not_listed_as_orders(): void {
		$order = $this->create_order( 'processing', 72 );
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10',
			)
		);
		$this->set_order_modified( $order->get_id(), time() - 72 * HOUR_IN_SECONDS );

		$result = $this->run_ability( array( 'statuses' => array( 'processing' ) ) );

		$this->assertSame( array( $order->get_id() ), $this->ids( $result ) );
		$this->assertSame( 1, $result['total_matching'] );
	}
}
