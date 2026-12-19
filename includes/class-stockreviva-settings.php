<?php
/**
 * Settings & defaults management for StockReviva.
 *
 * @package StockReviva
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StockReviva_Settings {

	const OPTION_KEY = 'stockreviva_settings';

	/**
	 * Default configuration values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'dead_stock_days'        => 60,
			'min_stock_threshold'    => 5,
			'expiring_soon_days'     => 60,
			'mystery_box_days'       => 15,
			'discount_60_days'       => 20,
			'discount_30_days'       => 40,
			'mystery_box_product_id' => 0,
			'mystery_box_title'      => 'Curated Mystery Box',
			'mystery_box_price'      => 25.00,
			'items_per_box'          => 3,
			'auto_discount_enabled'  => 1,
		);
	}

	/**
	 * Ensure default options exist in wp_options.
	 */
	public static function ensure_defaults() {
		$existing = get_option( self::OPTION_KEY, null );
		if ( ! is_array( $existing ) ) {
			update_option( self::OPTION_KEY, self::defaults(), false );
		}
	}

	/**
	 * Return merged settings array.
	 *
	 * @return array
	 */
	public static function get_all() {
		$saved = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * Update partial or full settings with strict sanitization & bounds.
	 *
	 * @param array $input Raw input values.
	 * @return array|WP_Error Updated settings or validation error.
	 */
	public static function update( $input ) {
		$current = self::get_all();
		$next    = $current;

		if ( isset( $input['dead_stock_days'] ) ) {
			$next['dead_stock_days'] = max( 1, min( 730, absint( $input['dead_stock_days'] ) ) );
		}
		if ( isset( $input['min_stock_threshold'] ) ) {
			$next['min_stock_threshold'] = max( 0, min( 100000, absint( $input['min_stock_threshold'] ) ) );
		}
		if ( isset( $input['expiring_soon_days'] ) ) {
			$next['expiring_soon_days'] = max( 1, min( 365, absint( $input['expiring_soon_days'] ) ) );
		}
		if ( isset( $input['mystery_box_days'] ) ) {
			$next['mystery_box_days'] = max( 1, min( 365, absint( $input['mystery_box_days'] ) ) );
		}
		if ( isset( $input['discount_60_days'] ) ) {
			$next['discount_60_days'] = max( 1, min( 90, absint( $input['discount_60_days'] ) ) );
		}
		if ( isset( $input['discount_30_days'] ) ) {
			$next['discount_30_days'] = max( 1, min( 90, absint( $input['discount_30_days'] ) ) );
		}
		if ( isset( $input['mystery_box_product_id'] ) ) {
			$next['mystery_box_product_id'] = absint( $input['mystery_box_product_id'] );
		}
		if ( isset( $input['mystery_box_title'] ) ) {
			$title = sanitize_text_field( (string) $input['mystery_box_title'] );
			if ( '' !== $title ) {
				$next['mystery_box_title'] = function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 120 ) : substr( $title, 0, 120 );
			}
		}
		if ( isset( $input['mystery_box_price'] ) ) {
			$price = (float) $input['mystery_box_price'];
			if ( $price > 0 ) {
				$next['mystery_box_price'] = round( min( 100000, $price ), 2 );
			}
		}
		if ( isset( $input['items_per_box'] ) ) {
			$next['items_per_box'] = max( 1, min( 25, absint( $input['items_per_box'] ) ) );
		}
		if ( isset( $input['auto_discount_enabled'] ) ) {
			$next['auto_discount_enabled'] = ! empty( $input['auto_discount_enabled'] ) ? 1 : 0;
		}

		if ( $next['discount_30_days'] < $next['discount_60_days'] ) {
			return new WP_Error(
				'invalid_discount_ladder',
				__( 'The <= 30-day discount must be greater than or equal to the <= 60-day discount.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' )
			);
		}
		if ( $next['mystery_box_days'] > $next['expiring_soon_days'] ) {
			return new WP_Error(
				'invalid_expiry_window',
				__( 'Mystery Box days cannot exceed the Expiring Soon window.', 'stockreviva-dead-stock-mystery-box-for-woocommerce' )
			);
		}

		update_option( self::OPTION_KEY, $next, false );
		return $next;
	}
}
