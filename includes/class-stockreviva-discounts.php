<?php
/**
 * Automatic Cart & Checkout Clearance Discounts for WooCommerce.
 * Applies tiered clearance discounts automatically at cart/checkout
 * without modifying product regular or sale prices on catalog pages.
 *
 * @package StockReviva
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StockReviva_Discounts {

	/**
	 * Hook into WooCommerce cart fee calculation.
	 */
	public static function init() {
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'apply_clearance_discounts' ), 20, 1 );
	}

	/**
	 * Apply tiered negative fee discounts for cart items flagged as AUTO_DISCOUNT.
	 *
	 * @param WC_Cart $cart WooCommerce cart object.
	 */
	public static function apply_clearance_discounts( $cart ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( ! $cart || $cart->is_empty() ) {
			return;
		}

		$settings = StockReviva_Settings::get_all();
		if ( empty( $settings['auto_discount_enabled'] ) ) {
			return;
		}

		$tier_totals = array(); // pct => total discount amount.

		foreach ( $cart->get_cart() as $cart_item ) {
			$vid = ! empty( $cart_item['variation_id'] ) ? absint( $cart_item['variation_id'] ) : 0;
			$pid = $vid > 0 ? $vid : ( ! empty( $cart_item['product_id'] ) ? absint( $cart_item['product_id'] ) : 0 );
			if ( $pid <= 0 ) {
				continue;
			}

			$strategy = (string) get_post_meta( $pid, StockReviva_Scanner::META_STRATEGY, true );
			if ( 'AUTO_DISCOUNT' !== $strategy ) {
				continue;
			}

			$expiry     = (string) get_post_meta( $pid, StockReviva_Scanner::META_EXPIRY_DATE, true );
			$pct        = StockReviva_Scanner::discount_percent_for( $expiry, $settings );
			$line_total = isset( $cart_item['line_subtotal'] ) ? (float) $cart_item['line_subtotal'] : 0.0;

			if ( $pct > 0 && $line_total > 0 ) {
				$discount = round( $line_total * ( $pct / 100 ), wc_get_price_decimals() );
				if ( ! isset( $tier_totals[ $pct ] ) ) {
					$tier_totals[ $pct ] = 0.0;
				}
				$tier_totals[ $pct ] += $discount;
			}
		}

		foreach ( $tier_totals as $pct => $amount ) {
			if ( $amount > 0 ) {
				$label = sprintf(
					/* translators: %d: discount percentage */
					__( 'StockReviva Clearance (%d%% off)', 'stockreviva-dead-stock-mystery-box-for-woocommerce' ),
					(int) $pct
				);
				$cart->add_fee( $label, -$amount, false );
			}
		}
	}
}
