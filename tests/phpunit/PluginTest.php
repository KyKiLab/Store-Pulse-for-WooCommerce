<?php
/**
 * Tests for the plugin foundation: category, registration and HPOS compatibility.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Tests;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;
use StorePulse\Abilities\Abstract_Ability;
use StorePulse\Plugin;

/**
 * @covers \StorePulse\Plugin
 */
final class PluginTest extends TestCase {

	public function test_suite_runs_on_the_requested_order_storage(): void {
		$this->assertSame( STORE_PULSE_TESTS_HPOS, OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	public function test_category_is_registered_with_label_and_description(): void {
		$category = wp_get_ability_category( 'store-pulse' );

		$this->assertNotNull( $category );
		$this->assertSame( 'store-pulse', $category->get_slug() );
		$this->assertNotSame( '', trim( $category->get_label() ) );
		$this->assertNotSame( '', trim( $category->get_description() ) );
	}

	public function test_every_store_pulse_ability_is_registered_in_the_category(): void {
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), 'store-pulse/' ) ) {
				$names[] = $ability->get_name();
				$this->assertSame( Abstract_Ability::CATEGORY, $ability->get_category() );
			}
		}

		sort( $names );
		$this->assertSame( array( 'store-pulse/stock-forecast', 'store-pulse/stuck-orders' ), $names );
	}

	public function test_no_missing_woocommerce_notice_when_woocommerce_is_active(): void {
		$this->assertTrue( Plugin::is_woocommerce_active() );
		$this->assertFalse( has_action( 'admin_notices', array( Plugin::class, 'render_missing_woocommerce_notice' ) ) );
	}

	public function test_declares_hpos_compatibility(): void {
		$compatibility = FeaturesUtil::get_compatible_features_for_plugin( 'store-pulse/store-pulse.php' );

		$this->assertContains( 'custom_order_tables', $compatibility['compatible'] );
		$this->assertNotContains( 'custom_order_tables', $compatibility['incompatible'] );
	}
}
