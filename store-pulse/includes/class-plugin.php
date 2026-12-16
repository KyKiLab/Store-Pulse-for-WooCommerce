<?php
/**
 * Plugin bootstrap.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use StorePulse\Abilities\Abstract_Ability;
use StorePulse\Abilities\Stock_Forecast;
use StorePulse\Abilities\Stuck_Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Wires Store Pulse into WordPress and WooCommerce.
 */
final class Plugin {

	/**
	 * Declares compatibility with WooCommerce High-Performance Order Storage.
	 *
	 * Hooked to `before_woocommerce_init`.
	 */
	public static function declare_hpos_compatibility(): void {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', PLUGIN_FILE, true );
		}
	}

	/**
	 * Registers the plugin hooks once all plugins have loaded.
	 *
	 * Without WooCommerce nothing is registered except an admin notice.
	 */
	public static function init(): void {
		if ( ! self::is_woocommerce_active() ) {
			add_action( 'admin_notices', array( self::class, 'render_missing_woocommerce_notice' ) );
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
	}

	/**
	 * Whether WooCommerce is loaded.
	 */
	public static function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce', false );
	}

	/**
	 * Tells administrators that Store Pulse does nothing without WooCommerce.
	 */
	public static function render_missing_woocommerce_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		wp_admin_notice(
			esc_html__( 'Store Pulse requires WooCommerce. Install and activate WooCommerce to use Store Pulse.', 'store-pulse' ),
			array(
				'type' => 'error',
				'id'   => 'store-pulse-missing-woocommerce',
			)
		);
	}

	/**
	 * Registers the ability category shared by all Store Pulse abilities.
	 */
	public static function register_category(): void {
		wp_register_ability_category(
			Abstract_Ability::CATEGORY,
			array(
				'label'       => __( 'Store Pulse', 'store-pulse' ),
				'description' => __( 'Read-only store health insights for WooCommerce: what needs attention in this store right now.', 'store-pulse' ),
			)
		);
	}

	/**
	 * Registers every Store Pulse ability.
	 */
	public static function register_abilities(): void {
		foreach ( self::get_abilities() as $ability ) {
			$ability->register();
		}
	}

	/**
	 * Returns the abilities provided by the plugin.
	 *
	 * @return Abstract_Ability[]
	 */
	public static function get_abilities(): array {
		return array(
			new Stuck_Orders(),
			new Stock_Forecast(),
		);
	}
}
