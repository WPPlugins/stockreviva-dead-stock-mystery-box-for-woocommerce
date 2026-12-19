<?php
/**
 * Uninstall cleanup for StockReviva for WooCommerce.
 *
 * @package StockReviva
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'stockreviva_settings' );
delete_option( 'stockreviva_last_scan' );
