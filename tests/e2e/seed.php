<?php
/**
 * Seeds the wp-env site for the end-to-end tests and the README examples.
 *
 * Run with: npm run seed
 *
 * The script is repeatable: it removes what an earlier run created, then
 * creates the same store again and prints the credentials the tests use as
 * one `STORE_PULSE_E2E=<json>` line.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Tests\E2E;

use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as Order_Stats_Data_Store;
use Automattic\WooCommerce\Admin\API\Reports\Products\DataStore as Products_Data_Store;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Application_Passwords;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

const MARKER        = '_store_pulse_e2e';
const APP_NAME      = 'store-pulse-e2e';
const CUSTOMER_USER = 'storepulse-customer';

/**
 * Deletes the orders, products and Analytics rows created by an earlier run.
 */
function reset_store(): void {
	global $wpdb;

	$orders = wc_get_orders(
		array(
			'limit'    => -1,
			'type'     => array( 'shop_order', 'shop_order_refund' ),
			'status'   => 'any',
			'meta_key' => MARKER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		)
	);
	foreach ( $orders as $order ) {
		$order_id = $order->get_id();
		$order->delete( true );
		$wpdb->delete( $wpdb->prefix . 'wc_order_stats', array( 'order_id' => $order_id ) );
		$wpdb->delete( $wpdb->prefix . 'wc_order_product_lookup', array( 'order_id' => $order_id ) );
	}

	$products = wc_get_products(
		array(
			'limit'    => -1,
			'status'   => 'any',
			'meta_key' => MARKER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		)
	);
	foreach ( $products as $product ) {
		$product->delete( true );
	}
}

/**
 * Creates an order that was last modified a number of hours ago.
 *
 * @param string $status    Order status without the `wc-` prefix.
 * @param float  $hours_ago Hours since the last modification.
 * @param string $total     Order total.
 */
function seed_order( string $status, float $hours_ago, string $total ): WC_Order {
	global $wpdb;

	$order = wc_create_order( array( 'status' => $status ) );
	$order->set_currency( 'USD' );
	$order->set_total( $total );
	$order->set_payment_method( 'bacs' );
	$order->set_payment_method_title( 'Direct bank transfer' );
	$order->update_meta_data( MARKER, '1' );
	$order->save();

	// Saving stamps the current time, so the modification time is written directly.
	$modified = time() - (int) round( $hours_ago * HOUR_IN_SECONDS );
	if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
		$wpdb->update(
			$wpdb->prefix . 'wc_orders',
			array( 'date_updated_gmt' => gmdate( 'Y-m-d H:i:s', $modified ) ),
			array( 'id' => $order->get_id() )
		);
	} else {
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $modified ) ),
				'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $modified ),
			),
			array( 'ID' => $order->get_id() )
		);
	}

	return $order;
}

/**
 * Creates a simple product that manages its own stock.
 *
 * @param string $name  Product name.
 * @param string $sku   Product SKU.
 * @param float  $stock Units in stock.
 */
function seed_product( string $name, string $sku, float $stock ): WC_Product_Simple {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_sku( $sku );
	$product->set_regular_price( '12' );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( $stock );
	$product->update_meta_data( MARKER, '1' );
	$product->save();

	return $product;
}

/**
 * Creates a variable product with one stock-managed variation.
 *
 * @param float $stock Units of the variation in stock.
 */
function seed_variation( float $stock ): WC_Product_Variation {
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Size' );
	$attribute->set_options( array( 'Large' ) );
	$attribute->set_visible( true );
	$attribute->set_variation( true );

	$parent = new WC_Product_Variable();
	$parent->set_name( 'Store Pulse hoodie' );
	$parent->set_attributes( array( $attribute ) );
	$parent->update_meta_data( MARKER, '1' );
	$parent->save();

	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $parent->get_id() );
	$variation->set_attributes( array( 'size' => 'Large' ) );
	$variation->set_sku( 'SP-HOODIE-L' );
	$variation->set_regular_price( '45' );
	$variation->set_manage_stock( true );
	$variation->set_stock_quantity( $stock );
	$variation->save();

	return $variation;
}

/**
 * Records a completed sale and imports it into WooCommerce Analytics.
 *
 * @param WC_Product $product  Product or variation sold.
 * @param int        $quantity Units sold.
 * @param float      $days_ago Days since the order was created.
 */
function seed_sale( WC_Product $product, int $quantity, float $days_ago ): void {
	$order = wc_create_order();
	$order->add_product( $product, $quantity );
	$order->set_date_created( time() - (int) round( $days_ago * DAY_IN_SECONDS ) );
	$order->calculate_totals();
	$order->update_meta_data( MARKER, '1' );
	$order->set_status( 'completed' );
	$order->save();

	Order_Stats_Data_Store::sync_order( $order->get_id() );
	Products_Data_Store::sync_order_products( $order->get_id() );
}

/**
 * Replaces the end-to-end application password of a user and returns the new one.
 *
 * @param int $user_id User ID.
 */
function fresh_application_password( int $user_id ): string {
	foreach ( WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
		if ( APP_NAME === $item['name'] ) {
			WP_Application_Passwords::delete_application_password( $user_id, $item['uuid'] );
		}
	}

	$created = WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => APP_NAME ) );
	if ( is_wp_error( $created ) ) {
		WP_CLI::error( $created->get_error_message() );
	}

	return $created[0];
}

// WP-CLI with WooCommerce loaded sits close to the default 128M limit.
wp_raise_memory_limit( 'admin' );

$store_pulse_admin = get_user_by( 'login', 'admin' );
if ( ! $store_pulse_admin ) {
	WP_CLI::error( 'The wp-env "admin" user does not exist.' );
}
wp_set_current_user( $store_pulse_admin->ID );

$store_pulse_customer_id = username_exists( CUSTOMER_USER );
if ( ! $store_pulse_customer_id ) {
	$store_pulse_customer_id = wp_insert_user(
		array(
			'user_login' => CUSTOMER_USER,
			'user_email' => 'storepulse-customer@example.test',
			'user_pass'  => wp_generate_password( 24 ),
			'role'       => 'customer',
		)
	);
}

// Fixture orders must not send email or eat into the stock levels set below.
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'woocommerce_can_reduce_order_stock', '__return_false' );

reset_store();

seed_order( 'on-hold', 50, '129.00' );
seed_order( 'pending', 30, '49.50' );
seed_order( 'pending', 2, '15.00' );
seed_order( 'processing', 72, '80.00' );

$store_pulse_espresso = seed_product( 'Espresso blend 1kg', 'SP-ESPRESSO', 20 );
seed_sale( $store_pulse_espresso, 25, 2 );
seed_sale( $store_pulse_espresso, 35, 12 );

$store_pulse_filters = seed_product( 'Paper filters (100 pack)', 'SP-FILTERS', 0 );
seed_sale( $store_pulse_filters, 15, 5 );

$store_pulse_grinder = seed_product( 'Hand grinder', 'SP-GRINDER', 400 );
seed_sale( $store_pulse_grinder, 30, 3 );

seed_sale( seed_variation( 6 ), 45, 4 );

wp_cache_flush();

WP_CLI::line(
	'STORE_PULSE_E2E=' . wp_json_encode(
		array(
			'admin'    => array(
				'username' => $store_pulse_admin->user_login,
				'password' => fresh_application_password( $store_pulse_admin->ID ),
			),
			'customer' => array(
				'username' => CUSTOMER_USER,
				'password' => fresh_application_password( (int) $store_pulse_customer_id ),
			),
		)
	)
);
