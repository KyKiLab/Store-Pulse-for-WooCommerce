<?php
/**
 * PHPUnit bootstrap: loads WordPress, WooCommerce and Store Pulse.
 *
 * Environment variables:
 * - STORE_PULSE_HPOS=0 runs the suite on legacy (posts) order storage; the default is HPOS.
 * - STORE_PULSE_SKIP_WOOCOMMERCE=1 leaves WooCommerce unloaded, for the `without-woocommerce` suite.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;

$store_pulse_root = dirname( __DIR__, 2 );

/*
 * wp-env shares one database between the site and PHPUnit, and the WordPress
 * test suite reinstalls WordPress on every run. A dedicated table prefix keeps
 * the tests away from the site's own tables.
 */
putenv( 'WORDPRESS_TABLE_PREFIX=wptests_' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv

$store_pulse_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $store_pulse_tests_dir ) {
	$store_pulse_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $store_pulse_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test files not found in {$store_pulse_tests_dir}. Run the tests with `composer test`, which uses wp-env.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit( 1 );
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $store_pulse_root . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by the WordPress test suite.
define( 'STORE_PULSE_TESTS_WITH_WOOCOMMERCE', '1' !== getenv( 'STORE_PULSE_SKIP_WOOCOMMERCE' ) );
define( 'STORE_PULSE_TESTS_HPOS', '0' !== getenv( 'STORE_PULSE_HPOS' ) );

require_once $store_pulse_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $store_pulse_root ): void {
		if ( STORE_PULSE_TESTS_WITH_WOOCOMMERCE ) {
			require_once WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		}
		require_once $store_pulse_root . '/store-pulse/store-pulse.php';
	}
);

tests_add_filter(
	'setup_theme',
	static function (): void {
		if ( ! STORE_PULSE_TESTS_WITH_WOOCOMMERCE ) {
			return;
		}

		// Start from a clean WooCommerce install: tables, options and roles.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by the WooCommerce uninstaller.
		define( 'WP_UNINSTALL_PLUGIN', true );
		define( 'WC_REMOVE_ALL_DATA', true );
		// phpcs:enable
		require WP_PLUGIN_DIR . '/woocommerce/uninstall.php';
		WC_Install::install();

		$synchronizer = wc_get_container()->get( DataSynchronizer::class );
		if ( ! $synchronizer->check_orders_table_exists() ) {
			$synchronizer->create_database_tables();
		}
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', STORE_PULSE_TESTS_HPOS ? 'yes' : 'no' );

		// Reload roles so the shop manager and customer roles added by the install are available.
		$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_roles();
	}
);

require_once $store_pulse_tests_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/TestCase.php';
