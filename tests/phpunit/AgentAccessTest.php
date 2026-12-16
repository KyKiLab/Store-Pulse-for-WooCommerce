<?php
/**
 * Tests for the rules every Store Pulse ability shares.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Tests;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * @covers \StorePulse\Abilities\Abstract_Ability
 */
final class AgentAccessTest extends TestCase {

	/**
	 * Names of all Store Pulse abilities.
	 *
	 * @return array<string, array{string}>
	 */
	public function data_abilities(): array {
		return array(
			'stuck orders'   => array( 'store-pulse/stuck-orders' ),
			'stock forecast' => array( 'store-pulse/stock-forecast' ),
		);
	}

	/**
	 * Runs an ability through the Abilities REST API.
	 *
	 * @param string               $name  Ability name.
	 * @param array<string, mixed> $input Ability input.
	 */
	private function run_over_rest( string $name, array $input = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name . '/run' );
		if ( $input ) {
			$request->set_query_params( array( 'input' => $input ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Puts an order and a sold product in the store so abilities have data to return.
	 */
	private function seed_store(): void {
		$this->create_order( 'pending', 30 );
		$this->create_sale( $this->create_product( 5 ), 30 );
	}

	/**
	 * @dataProvider data_abilities
	 */
	public function test_store_manager_can_run_ability( string $name ): void {
		$this->seed_store();
		$this->act_as( 'shop_manager' );

		$result = $this->get_ability( $name )->execute();

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['total_matching'] );
	}

	/**
	 * @dataProvider data_abilities
	 */
	public function test_store_manager_can_run_ability_over_rest( string $name ): void {
		$this->seed_store();
		$this->act_as( 'shop_manager' );

		$response = $this->run_over_rest( $name );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['total_matching'] );
	}

	/**
	 * @dataProvider data_abilities
	 */
	public function test_customer_is_rejected_without_store_data( string $name ): void {
		$this->seed_store();
		$this->act_as( 'customer' );

		$result = $this->get_ability( $name )->execute();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );

		$response = $this->run_over_rest( $name );
		$body     = (string) wp_json_encode( $response->get_data() );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_ability_cannot_execute', $response->get_data()['code'] );
		$this->assertStringNotContainsString( 'orders', $body );
		$this->assertStringNotContainsString( 'products', $body );
		$this->assertStringNotContainsString( 'total_matching', $body );
	}

	/**
	 * @dataProvider data_abilities
	 */
	public function test_anonymous_request_is_rejected( string $name ): void {
		$this->seed_store();
		wp_set_current_user( 0 );

		$result = $this->get_ability( $name )->execute();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );

		$response = $this->run_over_rest( $name );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_ability_cannot_execute', $response->get_data()['code'] );
	}

	/**
	 * @dataProvider data_abilities
	 */
	public function test_ability_is_annotated_read_only_and_idempotent( string $name ): void {
		$annotations = $this->get_ability( $name )->get_meta_item( 'annotations' );

		$this->assertTrue( $annotations['readonly'] );
		$this->assertTrue( $annotations['idempotent'] );
		$this->assertFalse( $annotations['destructive'] );
	}

	/**
	 * @dataProvider data_abilities
	 */
	public function test_ability_is_exposed_to_rest_and_mcp( string $name ): void {
		$ability = $this->get_ability( $name );

		$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
		$this->assertSame(
			array(
				'public' => true,
				'type'   => 'tool',
			),
			$ability->get_meta_item( 'mcp' )
		);
	}

	/**
	 * @dataProvider data_abilities
	 */
	public function test_ability_publishes_input_and_output_schemas( string $name ): void {
		$ability = $this->get_ability( $name );
		$input   = $ability->get_input_schema();

		$this->assertSame( 'object', $input['type'] );
		$this->assertSame( array(), $input['default'] );
		$this->assertNotEmpty( $input['properties'] );
		foreach ( $input['properties'] as $property ) {
			$this->assertArrayHasKey( 'default', $property );
			$this->assertNotEmpty( $property['description'] );
		}

		$this->assertSame( 'object', $ability->get_output_schema()['type'] );
		$this->assertContains( 'total_matching', $ability->get_output_schema()['required'] );
	}

	/**
	 * @dataProvider data_abilities
	 */
	public function test_running_an_ability_writes_nothing_to_the_database( string $name ): void {
		global $wpdb;

		$order   = $this->create_order( 'pending', 30 );
		$product = $this->create_product( 5 );
		$hoodie  = $this->create_variable_product( array( 's' => 3.0 ) );
		$this->create_sale( $product, 30 );
		$this->create_sale( $hoodie['variations']['s'], 10 );
		$this->act_as( 'shop_manager' );

		$modified_before = $order->get_date_modified()->getTimestamp();
		$options_before  = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} ORDER BY option_id", ARRAY_A );

		$writes = array();
		$spy    = static function ( string $query ) use ( &$writes ): string {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE)\b/i', $query ) ) {
				$writes[] = $query;
			}
			return $query;
		};

		// A cold cache makes sure nothing is written to rebuild caches or transients either.
		wp_cache_flush();
		add_filter( 'query', $spy );
		$result = $this->get_ability( $name )->execute();
		remove_filter( 'query', $spy );

		$this->assertIsArray( $result );
		$this->assertGreaterThan( 0, $result['total_matching'] );
		$this->assertSame( array(), $writes, 'The ability wrote to the database.' );

		wp_cache_flush();
		$this->assertSame( $options_before, $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} ORDER BY option_id", ARRAY_A ) );
		$this->assertSame( $modified_before, wc_get_order( $order->get_id() )->get_date_modified()->getTimestamp() );
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 5, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertSame( 3, wc_get_product( $hoodie['variations']['s']->get_id() )->get_stock_quantity() );
	}

	public function test_invalid_input_is_rejected_with_an_error_naming_the_field(): void {
		$this->act_as( 'shop_manager' );

		$result = $this->get_ability( 'store-pulse/stuck-orders' )->execute( array( 'older_than_hours' => 0 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertStringContainsString( 'older_than_hours', $result->get_error_message() );

		$response = $this->run_over_rest( 'store-pulse/stuck-orders', array( 'older_than_hours' => '0' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'ability_invalid_input', $response->get_data()['code'] );
		$this->assertStringContainsString( 'older_than_hours', $response->get_data()['message'] );
	}

	public function test_unknown_input_field_is_rejected_with_an_error_naming_the_field(): void {
		$this->act_as( 'shop_manager' );

		$result = $this->get_ability( 'store-pulse/stuck-orders' )->execute( array( 'older_than_days' => 2 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertStringContainsString( 'older_than_days', $result->get_error_message() );
	}

	public function test_rest_query_string_input_is_cast_to_schema_types(): void {
		$this->create_order( 'on-hold', 5 );
		$this->act_as( 'shop_manager' );

		$response = $this->run_over_rest(
			'store-pulse/stuck-orders',
			array(
				'older_than_hours' => '4',
				'limit'            => '1',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data()['orders'] );
	}
}
