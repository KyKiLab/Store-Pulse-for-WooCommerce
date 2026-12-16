<?php
/**
 * Tests for the plugin when WooCommerce is not loaded.
 *
 * Runs in its own suite: `STORE_PULSE_SKIP_WOOCOMMERCE=1 phpunit --testsuite without-woocommerce`.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Tests\WithoutWooCommerce;

use StorePulse\Plugin;
use WP_UnitTestCase;

/**
 * @covers \StorePulse\Plugin
 */
final class MissingWooCommerceTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->assertFalse(
			class_exists( 'WooCommerce', false ),
			'This suite must run with STORE_PULSE_SKIP_WOOCOMMERCE=1.'
		);
	}

	public function test_no_abilities_or_category_are_registered(): void {
		foreach ( wp_get_abilities() as $ability ) {
			$this->assertStringStartsNotWith( 'store-pulse/', $ability->get_name() );
		}

		$this->assertFalse( wp_has_ability( 'store-pulse/stuck-orders' ) );
		$this->assertFalse( wp_has_ability( 'store-pulse/stock-forecast' ) );
		$this->assertFalse( wp_has_ability_category( 'store-pulse' ) );
		$this->assertFalse( has_action( 'wp_abilities_api_init', array( Plugin::class, 'register_abilities' ) ) );
	}

	public function test_administrator_sees_a_notice_that_woocommerce_is_required(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertNotFalse( has_action( 'admin_notices', array( Plugin::class, 'render_missing_woocommerce_notice' ) ) );

		ob_start();
		Plugin::render_missing_woocommerce_notice();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'Store Pulse requires WooCommerce', $output );
		$this->assertStringContainsString( 'notice-error', $output );
	}

	public function test_users_who_cannot_manage_plugins_see_no_notice(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		ob_start();
		Plugin::render_missing_woocommerce_notice();

		$this->assertSame( '', ob_get_clean() );
	}
}
