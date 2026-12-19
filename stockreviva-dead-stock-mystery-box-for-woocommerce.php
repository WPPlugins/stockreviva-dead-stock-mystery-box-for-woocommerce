<?php
/**
 * Plugin Name:       StockReviva — Dead Stock & Mystery Box for WooCommerce
 * Description:       Detect trapped cash in slow-moving and expiring WooCommerce stock, then clear inventory with Mystery Boxes, packing notes, and cart discounts.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Sunny Thakur
 * Author URI:        https://www.sunnythakur.in/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       stockreviva-dead-stock-mystery-box-for-woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   11.3
 *
 * @package StockReviva
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'STOCKREVIVA_VERSION', '1.0.0' );
define( 'STOCKREVIVA_FILE', __FILE__ );
define( 'STOCKREVIVA_DIR', plugin_dir_path( __FILE__ ) );
define( 'STOCKREVIVA_URL', plugin_dir_url( __FILE__ ) );

// Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

require_once STOCKREVIVA_DIR . 'includes/class-stockreviva-settings.php';
require_once STOCKREVIVA_DIR . 'includes/class-stockreviva-scanner.php';
require_once STOCKREVIVA_DIR . 'includes/class-stockreviva-mystery-box.php';
require_once STOCKREVIVA_DIR . 'includes/class-stockreviva-discounts.php';
require_once STOCKREVIVA_DIR . 'includes/class-stockreviva-admin.php';

/**
 * Activation hook: seed default settings.
 */
function stockreviva_activate() {
	StockReviva_Settings::ensure_defaults();
}
register_activation_hook( __FILE__, 'stockreviva_activate' );

/**
 * Add direct settings link on the Plugins list screen.
 *
 * @param string[] $links Existing plugin action links.
 * @return string[]
 */
function stockreviva_plugin_action_links( $links ) {
	if ( class_exists( 'WooCommerce' ) ) {
		$url = admin_url( 'admin.php?page=' . StockReviva_Admin::PAGE_SLUG );
		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open Dashboard', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ) . '</a>'
		);
	}
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'stockreviva_plugin_action_links' );

/**
 * Bootstrap plugin after all plugins are loaded.
 */
function stockreviva_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action(
			'admin_notices',
			function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error"><p>';
				echo esc_html__( 'StockReviva for WooCommerce requires WooCommerce to be installed and active.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' );
				echo '</p></div>';
			}
		);
		return;
	}

	StockReviva_Mystery_Box::init();
	StockReviva_Discounts::init();

	if ( is_admin() ) {
		StockReviva_Admin::init();
	}
}
add_action( 'plugins_loaded', 'stockreviva_init' );
