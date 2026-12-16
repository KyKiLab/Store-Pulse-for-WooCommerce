<?php
/**
 * Plugin Name:          Store Pulse for WooCommerce
 * Description:          Read-only store health insights for AI agents: stuck orders and stock forecasts through the Abilities API and MCP.
 * Version:              0.1.0
 * Requires at least:    7.0
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 10.9
 * Author:               KyKiLab
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          store-pulse
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse;

defined( 'ABSPATH' ) || exit;

const PLUGIN_FILE = __FILE__;

require_once __DIR__ . '/includes/abilities/class-abstract-ability.php';
require_once __DIR__ . '/includes/abilities/class-stuck-orders.php';
require_once __DIR__ . '/includes/abilities/class-stock-forecast.php';
require_once __DIR__ . '/includes/class-plugin.php';

add_action( 'before_woocommerce_init', array( Plugin::class, 'declare_hpos_compatibility' ) );
add_action( 'plugins_loaded', array( Plugin::class, 'init' ) );
