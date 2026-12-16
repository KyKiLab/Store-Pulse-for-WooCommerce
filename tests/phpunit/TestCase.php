<?php
/**
 * Base test case with store fixtures.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Tests;

use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as Order_Stats_Data_Store;
use Automattic\WooCommerce\Admin\API\Reports\Products\DataStore as Products_Data_Store;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Ability;
use WP_UnitTestCase;

/**
 * Shared helpers for tests that need WooCommerce orders and products.
 */
abstract class TestCase extends WP_UnitTestCase {

	/**
	 * Prepares a quiet store for every test.
	 */
	public function set_up(): void {
		parent::set_up();

		// Fixture sales must not eat into the stock levels the tests set up.
		add_filter( 'woocommerce_can_reduce_order_stock', '__return_false' );
	}

	/**
	 * Returns a registered Store Pulse ability.
	 *
	 * @param string $name Ability name.
	 */
	protected function get_ability( string $name ): WP_Ability {
		$ability = wp_get_ability( $name );
		$this->assertInstanceOf( WP_Ability::class, $ability, "Ability {$name} is not registered." );

		return $ability;
	}

	/**
	 * Makes a user with the given role the current user.
	 *
	 * @param string $role Role slug.
	 * @return int User ID.
	 */
	protected function act_as( string $role ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Creates an order that was last modified a number of hours ago.
	 *
	 * @param string $status    Order status without the `wc-` prefix.
	 * @param float  $hours_ago Hours since the last modification.
	 */
	protected function create_order( string $status, float $hours_ago ): WC_Order {
		$order = wc_create_order( array( 'status' => $status ) );
		$this->assertInstanceOf( WC_Order::class, $order );

		$order->set_currency( 'USD' );
		$order->set_total( '49.5' );
		$order->set_payment_method( 'bacs' );
		$order->set_payment_method_title( 'Direct bank transfer' );
		$order->save();

		$this->set_order_modified( $order->get_id(), time() - (int) round( $hours_ago * HOUR_IN_SECONDS ) );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Rewrites the stored modification time of an order in the active order storage.
	 *
	 * Saving an order always stamps the current time, so the fixture writes the column directly.
	 *
	 * @param int $order_id  Order ID.
	 * @param int $timestamp Unix timestamp of the modification.
	 */
	protected function set_order_modified( int $order_id, int $timestamp ): void {
		global $wpdb;

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update(
				$wpdb->prefix . 'wc_orders',
				array( 'date_updated_gmt' => gmdate( 'Y-m-d H:i:s', $timestamp ) ),
				array( 'id' => $order_id )
			);
		} else {
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_modified'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $timestamp ) ),
					'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $timestamp ),
				),
				array( 'ID' => $order_id )
			);
		}

		wp_cache_flush();
	}

	/**
	 * Creates a simple product that manages its own stock.
	 *
	 * @param float  $stock Units in stock.
	 * @param string $name  Product name.
	 * @param string $sku   Product SKU.
	 */
	protected function create_product( float $stock, string $name = 'Coffee beans', string $sku = '' ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_sku( $sku );
		$product->set_regular_price( '10' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		$product->save();

		return $product;
	}

	/**
	 * Creates a variable product with one variation per given stock level.
	 *
	 * @param array<string, float|null> $variation_stock Stock per size option; null leaves stock to the parent.
	 * @param float|null                $parent_stock    Stock managed by the parent, or null when the parent does not manage stock.
	 * @return array{parent: WC_Product_Variable, variations: array<string, WC_Product_Variation>}
	 */
	protected function create_variable_product( array $variation_stock, ?float $parent_stock = null ): array {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array_keys( $variation_stock ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$parent = new WC_Product_Variable();
		$parent->set_name( 'Hoodie' );
		$parent->set_attributes( array( $attribute ) );
		if ( null !== $parent_stock ) {
			$parent->set_manage_stock( true );
			$parent->set_stock_quantity( $parent_stock );
		}
		$parent->save();

		$variations = array();
		foreach ( $variation_stock as $size => $stock ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_attributes( array( 'size' => $size ) );
			$variation->set_sku( 'HOODIE-' . strtoupper( $size ) );
			$variation->set_regular_price( '30' );
			if ( null !== $stock ) {
				$variation->set_manage_stock( true );
				$variation->set_stock_quantity( $stock );
			}
			$variation->save();

			$variations[ $size ] = wc_get_product( $variation->get_id() );
		}

		return array(
			'parent'     => wc_get_product( $parent->get_id() ),
			'variations' => $variations,
		);
	}

	/**
	 * Records a sale of a product and imports it into WooCommerce Analytics.
	 *
	 * @param WC_Product $product  Product or variation sold.
	 * @param int        $quantity Units sold.
	 * @param float      $days_ago Days since the order was created.
	 * @param string     $status   Order status without the `wc-` prefix.
	 */
	protected function create_sale( WC_Product $product, int $quantity, float $days_ago = 1, string $status = 'completed' ): WC_Order {
		$order = wc_create_order();
		$this->assertInstanceOf( WC_Order::class, $order );

		$order->add_product( $product, $quantity );
		$order->set_date_created( time() - (int) round( $days_ago * DAY_IN_SECONDS ) );
		$order->calculate_totals();
		$order->set_status( $status );
		$order->save();

		$this->sync_analytics( $order->get_id() );

		return $order;
	}

	/**
	 * Imports an order into the WooCommerce Analytics lookup tables, as the Analytics import does.
	 *
	 * @param int $order_id Order or refund ID.
	 */
	protected function sync_analytics( int $order_id ): void {
		Order_Stats_Data_Store::sync_order( $order_id );
		Products_Data_Store::sync_order_products( $order_id );
	}
}
